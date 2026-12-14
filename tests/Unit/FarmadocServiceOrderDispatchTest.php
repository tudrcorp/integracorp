<?php

declare(strict_types=1);

use App\Jobs\ApplyFarmadocBranchDispatchJob;
use App\Jobs\RefreshFarmadocInventorySnapshotJob;
use App\Models\FarmadocBranchDispatch;
use App\Models\OperationCoordinationService;
use App\Models\OperationServiceOrder;
use App\Models\OperationServiceOrderItem;
use App\Models\TelemedicineInventoryShortage;
use App\Models\TelemedicinePatientMedications;
use App\Support\Farmadoc\FarmadocDeliveryTrace;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocServiceOrderDispatch;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

uses(Tests\TestCase::class);

/**
 * Descuento en el Inventario TDG (Farmadoc) al finalizar la orden con el comprobante de entrega.
 * Escribe dentro de una transacción que siempre se revierte; Farmadoc se simula con Http::fake.
 */
beforeEach(function (): void {
    if (! Schema::hasTable('farmadoc_branch_dispatches') || ! Schema::hasColumn('telemedicine_patient_medications', 'farmadoc_inventory_id')) {
        $this->markTestSkipped('Faltan las migraciones del Inventario TDG.');
    }

    config(['services.farmadoc.base_url' => 'https://farmadoc.test', 'services.farmadoc.mene_grande_token' => 'token-de-prueba']);
    // El refresco del inventario que pide un descuento aplicado iría a la cola real (fuera de la transacción).
    Queue::fake([RefreshFarmadocInventorySnapshotJob::class]);
    DB::beginTransaction();

    $this->coordination = OperationCoordinationService::query()->whereNotNull('telemedicine_case_id')->latest('id')->first();

    if (! $this->coordination instanceof OperationCoordinationService || FarmadocDeliveryTrace::ownSupplierId() === null) {
        $this->markTestSkipped('No hay un servicio médico con caso o falta el proveedor TU DOCTOR EN CASA, C.A.');
    }

    $this->medication = TelemedicinePatientMedications::query()->create([
        'telemedicine_patient_id' => $this->coordination->telemedicine_patient_id,
        'telemedicine_case_id' => $this->coordination->telemedicine_case_id,
        'operation_coordination_service_id' => $this->coordination->getKey(),
        'medicine' => 'QA LOSARTAN 50MG',
        'indications' => 'QA',
        'quantity' => 5,
        'status' => 'EN GESTION',
        'is_covered' => false,
        'farmadoc_branch_id' => 990001,
        'farmadoc_branch_name' => 'SUCURSAL QA',
        'farmadoc_inventory_id' => 501,
        'farmadoc_product_id' => 9001,
    ]);

    $this->order = OperationServiceOrder::query()->create([
        'operation_coordination_service_id' => $this->coordination->getKey(),
        'order_number' => 'ORD-QA-FD',
        'service_type' => 'MEDICAMENTOS',
        'status' => 'EN GESTION',
        // Solo las órdenes de TU DOCTOR EN CASA salen del Inventario TDG.
        'supplier_id' => FarmadocDeliveryTrace::ownSupplierId(),
        'total_amount_usd' => 0,
        'created_by' => 'QA',
    ]);

    OperationServiceOrderItem::query()->create([
        'operation_service_order_id' => $this->order->getKey(),
        'telemedicine_patient_medication_id' => $this->medication->getKey(),
        'item_name' => 'QA LOSARTAN 50MG',
        'category' => 'MEDICAMENTOS',
        'quantity' => 1,
        'created_by' => 'QA',
    ]);
});

afterEach(function (): void {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
});

it('al finalizar crea un solo descuento por orden y sucursal, con la cantidad del medicamento', function (): void {
    expect(FarmadocServiceOrderDispatch::pendingSummary($this->order))->toBe('QA LOSARTAN 50MG × 5 (SUCURSAL QA)');

    $lines = FarmadocServiceOrderDispatch::queue($this->order, 'QA ANALISTA');
    $dispatch = FarmadocBranchDispatch::query()->where('operation_service_order_id', $this->order->getKey())->sole();

    expect($lines)->toHaveCount(1)
        ->and($dispatch->reference)->toBe('IC-OS'.$this->order->getKey().'-B990001')
        ->and($dispatch->status)->toBe(FarmadocBranchDispatch::STATUS_PENDING)
        ->and($dispatch->lines)->toBe([['medication_id' => $this->medication->getKey(), 'inventory_id' => 501, 'product_id' => 9001, 'name' => 'QA LOSARTAN 50MG', 'quantity' => 5]])
        ->and(FarmadocServiceOrderDispatch::pendingLines($this->order))->toBeEmpty()
        ->and(FarmadocServiceOrderDispatch::queue($this->order, 'QA'))->toBe([]);
});

it('descuenta lo disponible y registra lo que faltó como falla al entregar; repetirlo no duplica', function (): void {
    FarmadocServiceOrderDispatch::queue($this->order, 'QA ANALISTA');
    $dispatch = FarmadocBranchDispatch::query()->where('operation_service_order_id', $this->order->getKey())->sole();

    Http::fake(['farmadoc.test/api/external/branch-dispatches*' => Http::response([
        'duplicate' => false,
        'data' => ['lines' => [['inventory_id' => 501, 'requested' => 5, 'dispatched' => 3, 'shortfall' => 2, 'available_before' => 3, 'status' => 'parcial', 'line_reference' => (string) $this->medication->getKey()]]],
    ], 201)]);

    FarmadocServiceOrderDispatch::apply($dispatch->getKey());
    FarmadocServiceOrderDispatch::apply($dispatch->getKey());

    $shortages = TelemedicineInventoryShortage::query()->where('operation_service_order_id', $this->order->getKey())->get();

    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request['reference'] === $dispatch->reference
        && $request['branch_id'] === 990001
        && $request['lines'] === [['inventory_id' => 501, 'product_id' => 9001, 'quantity' => 5, 'line_reference' => (string) $this->medication->getKey()]]);

    // Inventario TDG muestra la existencia nueva sin esperar a que venza la copia de la sucursal.
    Queue::assertPushed(RefreshFarmadocInventorySnapshotJob::class, 1);

    expect($dispatch->refresh()->status)->toBe(FarmadocBranchDispatch::STATUS_APPLIED)
        ->and($this->medication->refresh()->inventory_dispatched_at)->not->toBeNull()
        ->and($this->medication->inventory_dispatch_source)->toBe(FarmadocServiceOrderDispatch::DISPATCH_SOURCE)
        ->and($shortages)->toHaveCount(1)
        ->and($shortages->first()->toArray())->toMatchArray([
            'medicine' => 'QA LOSARTAN 50MG',
            'reason' => TelemedicineInventoryShortage::REASON_INSUFFICIENT_STOCK,
            'origin' => TelemedicineInventoryShortage::ORIGIN_DELIVERY,
            'existence' => 3,
            'requested_quantity' => 5,
            'warehouse' => 'SUCURSAL QA',
        ]);
});

it('si Farmadoc no responde el descuento queda pendiente con el error y la orden no se ve afectada', function (): void {
    FarmadocServiceOrderDispatch::queue($this->order, 'QA ANALISTA');
    $dispatch = FarmadocBranchDispatch::query()->where('operation_service_order_id', $this->order->getKey())->sole();

    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['message' => 'Mantenimiento'], 503)]);

    expect(fn () => FarmadocServiceOrderDispatch::apply($dispatch->getKey()))->toThrow(FarmadocException::class);

    $dispatch->refresh();

    expect($dispatch->status)->toBe(FarmadocBranchDispatch::STATUS_PENDING)
        ->and($dispatch->attempts)->toBe(1)
        ->and($dispatch->last_error)->not->toBeEmpty()
        ->and($this->medication->refresh()->inventory_dispatched_at)->toBeNull();

    FarmadocServiceOrderDispatch::markFailed($dispatch->getKey(), 'Agotados los reintentos');

    expect($dispatch->refresh()->status)->toBe(FarmadocBranchDispatch::STATUS_FAILED);
});

it('el cierre de la orden envía el descuento en cola sin bloquearse y el job reintenta', function (): void {
    $root = dirname(__DIR__, 2);
    $documents = (string) file_get_contents($root.'/app/Support/Operations/OperationServiceOrderDocuments.php');

    expect($documents)->toContain('FarmadocServiceOrderDispatch::queue($locked, $userName)')
        ->and((new ApplyFarmadocBranchDispatchJob(1))->tries)->toBe(8)
        ->and((new ApplyFarmadocBranchDispatchJob(1))->backoff())->toHaveCount(7);
});

it('una orden de otro proveedor no descuenta del Inventario TDG', function (): void {
    $this->order->forceFill(['supplier_id' => null])->save();

    expect(FarmadocServiceOrderDispatch::pendingLines($this->order->refresh()))->toBeEmpty();
});
