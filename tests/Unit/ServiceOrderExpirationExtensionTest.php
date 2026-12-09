<?php

declare(strict_types=1);

use App\Models\ObservationCase;
use App\Models\OperationServiceFlowEvent;
use App\Models\OperationServiceOrder;
use App\Models\User;
use App\Support\Operations\OperationServiceOrderValidity;
use App\Support\Operations\ServiceOrderExpirationExtension;
use App\Support\Operations\ServiceOrderFlowTrace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

uses(Tests\TestCase::class);

/**
 * Extender la vigencia de una orden caducada: vuelve al estado previo, vence hoy + días,
 * queda en la traza y en la bitácora del caso. Escribe dentro de una transacción revertida.
 */
beforeEach(function (): void {
    if (! Schema::hasColumn('operation_service_orders', 'validity_days')) {
        $this->markTestSkipped('Falta la migración de la vigencia por tipo de servicio.');
    }

    DB::beginTransaction();
    OperationServiceOrderValidity::overrideSettings(true, 10, 8);

    $this->analyst = User::query()->whereJsonContains('departament', 'OPERACIONES')->whereNull('supplier_id')->first();
    $this->order = OperationServiceOrder::query()
        ->where('status', 'EN GESTION')
        ->whereHas('operationCoordinationService', fn ($query) => $query->whereNotNull('telemedicine_case_id'))
        ->where('approved_at', '<', now()->subDays(20))
        ->latest('id')
        ->first();

    if (! $this->analyst instanceof User || ! $this->order instanceof OperationServiceOrder) {
        $this->markTestSkipped('No hay un analista de Operaciones o una orden abierta vencida con caso.');
    }

    $this->actingAs($this->analyst);
    OperationServiceOrderValidity::expireIfNeeded($this->order, 'system');
});

afterEach(function (): void {
    OperationServiceOrderValidity::overrideSettings(null);
    Carbon::setTestNow();

    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
});

it('solo ofrece 2, 4, 6 u 8 días y exige un motivo', function (): void {
    expect(array_keys(ServiceOrderExpirationExtension::dayOptions()))->toBe([2, 4, 6, 8])
        ->and(fn () => ServiceOrderExpirationExtension::extend($this->order, 3, 'Motivo suficientemente largo', $this->analyst))->toThrow(ValidationException::class)
        ->and(fn () => ServiceOrderExpirationExtension::extend($this->order, 4, 'corto', $this->analyst))->toThrow(ValidationException::class);
});

it('vuelve al estado previo, vence hoy + días y deja traza y bitácora del caso', function (): void {
    expect($this->order->refresh()->status)->toBe(OperationServiceOrderValidity::STATUS_EXPIRED)
        ->and(ServiceOrderExpirationExtension::canExtend($this->order))->toBeTrue();

    $result = ServiceOrderExpirationExtension::extend($this->order, 4, 'El proveedor confirmó la entrega esta semana', $this->analyst);
    $order = $this->order->refresh();
    $event = OperationServiceFlowEvent::query()->where('operation_service_order_id', $order->getKey())->latest('id')->first();
    $log = ObservationCase::query()->where('telemedicine_case_id', $order->operationCoordinationService->telemedicine_case_id)->latest('id')->first();

    expect($result['status'])->toBe('EN GESTION')
        ->and($order->status)->toBe('EN GESTION')
        ->and(OperationServiceOrderValidity::expiresAt($order)?->format('Y-m-d'))->toBe(now()->addDays(4)->format('Y-m-d'))
        ->and(OperationServiceOrderValidity::isExpired($order))->toBeFalse()
        ->and(OperationServiceOrderValidity::overdueQuery(10)->pluck('id'))->not->toContain($order->getKey())
        ->and($event?->event)->toBe(ServiceOrderFlowTrace::ORDER_EXPIRATION_EXTENDED)
        ->and($event?->reason)->toContain('El proveedor confirmó la entrega esta semana')
        ->and($log?->description)->toContain('Se extendió la vigencia')->toContain('4 días')
        ->and(ServiceOrderExpirationExtension::canExtend($order))->toBeFalse();
});

it('si vuelve a vencer caduca de nuevo y se puede extender otra vez', function (): void {
    ServiceOrderExpirationExtension::extend($this->order, 2, 'Primera extensión por demora del proveedor', $this->analyst);
    Carbon::setTestNow(now()->addDays(4));

    expect(OperationServiceOrderValidity::expireIfNeeded($this->order->refresh(), 'system'))->toBeTrue();

    ServiceOrderExpirationExtension::extend($this->order->refresh(), 6, 'Segunda extensión por demora del laboratorio', $this->analyst);

    expect($this->order->refresh()->status)->toBe('EN GESTION')
        ->and(OperationServiceOrderValidity::expiresAt($this->order)?->format('Y-m-d'))->toBe(now()->addDays(6)->format('Y-m-d'));
});

it('no requiere permiso, pero un usuario de proveedor no puede extender', function (): void {
    $supplierUser = User::factory()->make(['supplier_id' => 1, 'departament' => ['OPERACIONES']]);

    $this->actingAs($supplierUser);

    expect(ServiceOrderExpirationExtension::userCanExtend($supplierUser))->toBeFalse()
        ->and((string) file_get_contents(dirname(__DIR__, 2).'/app/Support/Operations/ServiceOrderExpirationExtension.php'))
        ->not->toContain('BusinessFilamentActionPermissionRegistry');
});
