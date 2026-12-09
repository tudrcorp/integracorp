<?php

declare(strict_types=1);

use App\Models\ObservationCase;
use App\Models\OperationServiceFlowEvent;
use App\Models\OperationServiceOrder;
use App\Models\Permission;
use App\Models\User;
use App\Support\Operations\OperationServiceOrderCoordinationSync;
use App\Support\Operations\OperationServiceOrderValidity;
use App\Support\Operations\ServiceOrderAnnulment;
use App\Support\Operations\ServiceOrderFlowTrace;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

uses(Tests\TestCase::class);

/**
 * Anulación reversible de órdenes de servicio: permiso, nota obligatoria, foto del estado
 * anterior, reverso que solo restaura si nada cambió, traza y bitácora del caso.
 * Escribe dentro de una transacción que siempre se revierte.
 */
beforeEach(function (): void {
    if (! Schema::hasColumn('operation_service_orders', 'annulled_at')) {
        $this->markTestSkipped('Falta la migración de la anulación de órdenes.');
    }

    DB::beginTransaction();
    Filament::setCurrentPanel('operations');

    $this->analyst = User::query()
        ->whereJsonContains('departament', 'OPERACIONES')
        ->whereJsonDoesntContain('departament', 'SUPERADMIN')
        ->whereNull('supplier_id')
        ->where('status', 'ACTIVO')
        ->first();

    $this->order = OperationServiceOrder::query()
        ->where('status', 'EN GESTION')
        ->whereHas('operationCoordinationService', fn ($query) => $query->whereNotNull('telemedicine_case_id'))
        ->latest('id')
        ->limit(50)
        ->get()
        ->first(fn (OperationServiceOrder $order): bool => OperationServiceOrderCoordinationSync::clinicalItemsForOrder($order) !== []
            && ServiceOrderAnnulment::annulBlockReason($order) === null);

    if (! $this->analyst instanceof User || ! $this->order instanceof OperationServiceOrder) {
        $this->markTestSkipped('No hay un analista de Operaciones o una orden anulable con ítems y caso.');
    }

    $this->actingAs($this->analyst);
});

afterEach(function (): void {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
});

function grantAnnulmentPermissions(User $user): void
{
    DB::table('user_permissions')->where('user_id', $user->id)
        ->whereIn('permission_id', Permission::query()->whereIn('slug', ['anular-ordenes-servicio', 'revertir-anulacion-ordenes-servicio'])->pluck('id'))
        ->delete();

    foreach (['anular-ordenes-servicio', 'revertir-anulacion-ordenes-servicio'] as $slug) {
        DB::table('user_permissions')->insert([
            'user_id' => $user->id,
            'permission_id' => Permission::query()->where('slug', $slug)->value('id'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

it('anular y revertir exigen su permiso', function (): void {
    DB::table('user_permissions')->where('user_id', $this->analyst->id)
        ->whereIn('permission_id', Permission::query()->whereIn('slug', ['anular-ordenes-servicio', 'revertir-anulacion-ordenes-servicio'])->pluck('id'))
        ->delete();

    expect(ServiceOrderAnnulment::userCanAnnul())->toBeFalse()
        ->and(ServiceOrderAnnulment::userCanReverse())->toBeFalse();

    grantAnnulmentPermissions($this->analyst);
    $this->actingAs($this->analyst->fresh());

    expect(ServiceOrderAnnulment::userCanAnnul())->toBeTrue()
        ->and(ServiceOrderAnnulment::userCanReverse())->toBeTrue();
});

it('anula con nota, guarda la foto y deja traza y bitácora del caso', function (): void {
    $items = OperationServiceOrderCoordinationSync::clinicalItemsForOrder($this->order);

    expect(fn () => ServiceOrderAnnulment::annul($this->order, 'corto', $this->analyst))->toThrow(ValidationException::class);

    ServiceOrderAnnulment::annul($this->order, 'Orden duplicada por error en la carga', $this->analyst);
    $order = $this->order->refresh();
    $item = $items[0]::query()->find($items[0]->getKey());
    $event = OperationServiceFlowEvent::query()->where('operation_service_order_id', $order->getKey())->latest('id')->first();
    $log = ObservationCase::query()->where('telemedicine_case_id', $order->operationCoordinationService->telemedicine_case_id)->latest('id')->first();

    expect($order->status)->toBe(ServiceOrderAnnulment::STATUS_ANNULLED)
        ->and($order->annulment_snapshot['order_status'])->toBe('EN GESTION')
        ->and($item->status)->toBe(ServiceOrderAnnulment::ITEM_STATUS)
        ->and($event?->event)->toBe(ServiceOrderFlowTrace::ORDER_ANNULLED)
        ->and($event?->reason)->toContain('duplicada')
        ->and($log?->description)->toStartWith('ORDEN DE SERVICIO ANULADA')
        ->and(ServiceOrderFlowTrace::closingNoticeForOrder($order)['stamp'] ?? null)->toBe('ANULADA')
        ->and(OperationServiceOrderValidity::isSubjectToExpiration($order))->toBeFalse()
        ->and(fn () => ServiceOrderAnnulment::annul($order, 'Intento de anular dos veces', $this->analyst))->toThrow(ValidationException::class);
});

it('el reverso restaura la orden y sus ítems tal como estaban', function (): void {
    $items = OperationServiceOrderCoordinationSync::clinicalItemsForOrder($this->order);

    ServiceOrderAnnulment::annul($this->order, 'Orden anulada para probar el reverso', $this->analyst);
    $result = ServiceOrderAnnulment::reverse($this->order->refresh(), 'Se anuló por error, el servicio sí va', $this->analyst);
    $order = $this->order->refresh();

    expect($result['status'])->toBe('EN GESTION')
        ->and($order->status)->toBe('EN GESTION')
        ->and($order->annulment_snapshot)->toBeNull()
        ->and($items[0]::query()->find($items[0]->getKey())->status)->toBe('EN GESTION')
        ->and(OperationServiceFlowEvent::query()->where('operation_service_order_id', $order->getKey())->latest('id')->value('event'))
        ->toBe(ServiceOrderFlowTrace::ORDER_ANNULMENT_REVERSED);
});

it('no revierte si un ítem cambió después de la anulación', function (): void {
    $items = OperationServiceOrderCoordinationSync::clinicalItemsForOrder($this->order);

    ServiceOrderAnnulment::annul($this->order, 'Orden anulada para probar el bloqueo', $this->analyst);
    $items[0]::query()->whereKey($items[0]->getKey())->update(['status' => 'PENDIENTE']);

    expect(fn () => ServiceOrderAnnulment::reverse($this->order->refresh(), 'Intento de reverso con ítem cambiado', $this->analyst))
        ->toThrow(ValidationException::class)
        ->and($this->order->refresh()->status)->toBe(ServiceOrderAnnulment::STATUS_ANNULLED);
});

it('las finalizadas no se anulan y la tabla ya no ofrece eliminar órdenes', function (): void {
    $finalized = OperationServiceOrder::query()->where('status', 'FINALIZADO')->first();
    $table = (string) file_get_contents(dirname(__DIR__, 2).'/app/Filament/Operations/Resources/OperationServiceOrders/Tables/OperationServiceOrdersTable.php');

    expect($finalized === null || ServiceOrderAnnulment::annulBlockReason($finalized) !== null)->toBeTrue()
        ->and($table)->not->toContain('DeleteBulkAction')
        ->toContain('ServiceOrderAnnulmentActions::annulBulk()')
        ->toContain('ServiceOrderAnnulmentActions::reverseBulk()')
        ->toContain('ServiceOrderAnnulmentActions::annul()')
        ->toContain('ServiceOrderAnnulmentActions::reverse()');
});
