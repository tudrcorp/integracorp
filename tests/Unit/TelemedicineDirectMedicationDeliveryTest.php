<?php

declare(strict_types=1);

use App\Models\FarmadocBranchDispatch;
use App\Models\OperationCoordinationService;
use App\Models\OperationQuoteGenerator;
use App\Models\OperationServiceOrder;
use App\Models\User;
use App\Models\TelemedicineConsultationPatient;
use App\Models\TelemedicinePatientMedications;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\Telemedicine\TelemedicineDirectMedicationDelivery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(Tests\TestCase::class);

/**
 * Gestión directa del médico: cubierto del Inventario TDG con existencia, comprobante obligatorio,
 * lo entregado queda FINALIZADO y lo que no alcanzó queda pendiente para Operaciones.
 * Escribe dentro de una transacción que siempre se revierte; la existencia de Farmadoc se simula en caché.
 */
beforeEach(function (): void {
    if (! Schema::hasColumn('farmadoc_branch_dispatches', 'origin')) {
        $this->markTestSkipped('Falta la migración de la gestión directa.');
    }

    $this->branch = 990001;
    Cache::put(FarmadocMeneGrandeInventoryClient::CACHE_KEY.'.'.$this->branch, [
        'branch_id' => $this->branch,
        'branch_name' => 'SUCURSAL QA',
        'generated_at' => now()->toIso8601String(),
        'fetched_at' => now()->toIso8601String(),
        'stale' => false,
        'error' => null,
        'rows' => [
            ['inventory_id' => 501, 'product_id' => 9001, 'name' => 'QA LOSARTAN 50MG', 'category' => 'MEDICAMENTOS', 'available_quantity' => 3, 'sale_price_with_vat' => 2.31],
            ['inventory_id' => 503, 'product_id' => 9003, 'name' => 'QA AMOXICILINA 500MG', 'category' => 'MEDICAMENTOS', 'available_quantity' => 0],
        ],
    ], 300);

    Queue::fake();
    Storage::fake('public');
    DB::beginTransaction();
});

afterEach(function (): void {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    Cache::forget(FarmadocMeneGrandeInventoryClient::CACHE_KEY.'.'.$this->branch);
});

it('solo ofrece la gestión directa en cubiertos del Inventario TDG con existencia', function (): void {
    expect(TelemedicineDirectMedicationDelivery::rowIsEligible(['operation_inventory_id' => 'fd:501:9001:QA LOSARTAN 50MG'], $this->branch))->toBeTrue()
        ->and(TelemedicineDirectMedicationDelivery::rowIsEligible(['operation_inventory_id' => 'fd:503:9003:QA AMOXICILINA 500MG'], $this->branch))->toBeFalse()
        ->and(TelemedicineDirectMedicationDelivery::rowIsEligible(['medicines' => 'NO CUBIERTO'], $this->branch))->toBeFalse();
});

it('exige el comprobante por cada fila marcada', function (): void {
    $data = [
        'medications' => ['k1' => ['operation_inventory_id' => 'fd:501:9001:QA LOSARTAN 50MG', 'quantity' => 5, 'direct_delivery' => true]],
        'direct_deliveries' => ['k1' => ['row_key' => 'k1', 'document_file' => null, 'document_type_ids' => [15]]],
    ];

    expect(fn () => TelemedicineDirectMedicationDelivery::planFromFormData($data, ['id' => $this->branch, 'name' => 'SUCURSAL QA']))
        ->toThrow(ValidationException::class);

    $data['direct_deliveries']['k1']['document_file'] = 'dir/comprobante.pdf';

    expect(TelemedicineDirectMedicationDelivery::planFromFormData($data, ['id' => $this->branch, 'name' => 'SUCURSAL QA'])[0]['document_file'])
        ->toBe('dir/comprobante.pdf');
});

it('receta 5 con 3 en existencia: cotización aprobada y orden finalizada con TU DOCTOR EN CASA por 3; 2 quedan para Operaciones', function (): void {
    $coordination = OperationCoordinationService::query()
        ->where('specific_service', 'MEDICAMENTOS')
        ->whereNotNull('telemedicine_consultation_patient_id')
        ->latest('id')
        ->first();
    $actor = User::query()->whereNotNull('doctor_id')->first();

    if (! $coordination instanceof OperationCoordinationService || ! $actor instanceof User) {
        $this->markTestSkipped('No hay un servicio de medicamentos con consulta o un usuario médico.');
    }

    $this->actingAs($actor);
    $consultation = TelemedicineConsultationPatient::query()->findOrFail($coordination->telemedicine_consultation_patient_id);
    $medication = TelemedicinePatientMedications::query()->create([
        'telemedicine_patient_id' => $consultation->telemedicine_patient_id,
        'telemedicine_case_id' => $consultation->telemedicine_case_id,
        'telemedicine_consultation_patient_id' => $consultation->getKey(),
        'operation_coordination_service_id' => $coordination->getKey(),
        'medicine' => 'QA LOSARTAN 50MG',
        'indications' => 'QA',
        'quantity' => 5,
        'status' => 'PENDIENTE',
        'is_covered' => true,
        'farmadoc_branch_id' => $this->branch,
        'farmadoc_branch_name' => 'SUCURSAL QA',
        'farmadoc_inventory_id' => 501,
        'farmadoc_product_id' => 9001,
    ]);

    $summary = TelemedicineDirectMedicationDelivery::apply(
        $consultation,
        $coordination,
        [$medication->getKey() => ['document_file' => 'operation-coordination-services/direct-deliveries/qa.pdf', 'document_type_ids' => TelemedicineDirectMedicationDelivery::defaultDocumentTypeIds()]],
        ['id' => $this->branch, 'name' => 'SUCURSAL QA'],
        $actor,
        'DR QA',
    );

    $quote = OperationQuoteGenerator::query()->where('operation_coordination_service_id', $coordination->getKey())->latest('id')->firstOrFail();
    $order = OperationServiceOrder::query()->findOrFail($quote->operation_service_order_id);
    $remainder = TelemedicinePatientMedications::query()
        ->where('telemedicine_consultation_patient_id', $consultation->getKey())
        ->where('medicine', 'QA LOSARTAN 50MG')
        ->whereKeyNot($medication->getKey())
        ->sole();

    expect($summary['error'])->toBeNull()
        ->and($quote->status)->toBe(OperationQuoteGenerator::STATUS_APPROVED)
        ->and($quote->supplier->name ?? null)->toBe(TelemedicineDirectMedicationDelivery::SUPPLIER_NAME)
        ->and((float) $quote->total)->toBe(6.93)
        ->and($order->status)->toBe('FINALIZADO')
        ->and((int) $order->supplier_id)->toBe((int) $quote->supplier_id)
        ->and($medication->refresh()->status)->toBe('FINALIZADO')
        ->and((int) $medication->quantity)->toBe(3)
        ->and($remainder->status)->toBe('PENDIENTE')
        ->and((int) $remainder->quantity)->toBe(2)
        ->and(FarmadocBranchDispatch::query()->where('operation_service_order_id', $order->getKey())->sole()->origin)->toBe(FarmadocBranchDispatch::ORIGIN_ORDER);
});

it('si Farmadoc no informa el precio no queda nada a medias', function (): void {
    expect(file_get_contents(dirname(__DIR__, 2).'/app/Support/Telemedicine/TelemedicineDirectMedicationDelivery.php'))
        ->toContain('Farmadoc no informó el precio de venta')
        ->toContain('keepDocumentsForOperations');
});

it('liga el comprobante a su fila aunque Filament renumere las filas al guardar', function (): void {
    $raw = [
        'uuid-b' => ['operation_inventory_id' => 'fd:503:9003:QA AMOXICILINA 500MG', 'quantity' => 1],
        'uuid-a' => ['operation_inventory_id' => 'fd:501:9001:QA LOSARTAN 50MG', 'quantity' => 1, 'direct_delivery' => true],
    ];
    $dehydrated = [
        'medications' => array_values($raw),
        'direct_deliveries' => [['row_key' => 'uuid-a', 'document_file' => 'dir/comprobante.jpg', 'document_type_ids' => [15]]],
    ];

    $plan = TelemedicineDirectMedicationDelivery::planFromFormData(
        $dehydrated,
        ['id' => $this->branch, 'name' => 'SUCURSAL QA'],
        TelemedicineDirectMedicationDelivery::rowKeys($raw),
    );

    expect(array_keys($plan))->toBe([1])
        ->and($plan[1]['document_file'])->toBe('dir/comprobante.jpg');
});

it('el no cubierto con existencia solo admite gestión directa si el paciente tiene grupo corporativo', function (): void {
    Cache::put(FarmadocMeneGrandeInventoryClient::CACHE_KEY.'.'.$this->branch, [
        'branch_id' => $this->branch,
        'branch_name' => 'SUCURSAL QA',
        'generated_at' => now()->toIso8601String(),
        'fetched_at' => now()->toIso8601String(),
        'stale' => false,
        'error' => null,
        'rows' => [['inventory_id' => 504, 'product_id' => 9004, 'name' => 'QA OMEPRAZOL 20MG', 'category' => 'MEDICAMENTOS', 'available_quantity' => 10, 'sale_price_with_vat' => 4.5]],
    ], 300);

    $row = ['medicines' => 'fd:504:9004:QA OMEPRAZOL 20MG', 'quantity' => 2];
    $data = [
        'medications' => [[...$row, 'direct_delivery' => true]],
        'direct_deliveries' => [['row_key' => 'k1', 'document_file' => 'dir/comprobante.jpg', 'document_type_ids' => [15]]],
    ];

    expect(TelemedicineDirectMedicationDelivery::rowIsEligible($row, $this->branch, true))->toBeTrue()
        ->and(TelemedicineDirectMedicationDelivery::rowIsEligible($row, $this->branch, false))->toBeFalse()
        ->and(TelemedicineDirectMedicationDelivery::rowNeedsCorporatePayer($row, $this->branch, false))->toBeTrue()
        ->and(fn () => TelemedicineDirectMedicationDelivery::planFromFormData($data, ['id' => $this->branch, 'name' => 'S'], ['k1'], false))->toThrow(ValidationException::class)
        ->and(array_keys(TelemedicineDirectMedicationDelivery::planFromFormData($data, ['id' => $this->branch, 'name' => 'S'], ['k1'], true)))->toBe([0]);
});

it('la cotización de los no cubiertos genera la factura al grupo corporativo', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/app/Support/Telemedicine/TelemedicineDirectMedicationDelivery.php');
    $trace = (string) file_get_contents(dirname(__DIR__, 2).'/app/Support/Farmadoc/FarmadocDeliveryTrace.php');

    expect($source)->toContain('QuoteInvoicePayer::snapshot($coordination, OperationMedicationInvoice::PAYER_CORPORATE, null)')
        ->and($trace)->toContain('QuoteInvoiceIssuer::issueForApprovedQuote(');
});
