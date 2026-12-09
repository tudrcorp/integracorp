<?php

declare(strict_types=1);

use App\Models\OperationCoordinationService;
use App\Models\OperationServiceOrder;
use App\Models\OperationServiceOrderSetting;
use App\Support\Operations\OperationServiceOrderValidity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(Tests\TestCase::class);

/**
 * Vigencia por tipo de servicio: medicamentos 8 días; laboratorios, estudios y especialistas 10.
 * Cada orden fija su plazo al crearse; las anteriores (sin plazo propio) siguen con el general.
 * Lo que escribe corre dentro de una transacción que siempre se revierte.
 */
beforeEach(function (): void {
    if (! Schema::hasColumn('operation_service_orders', 'validity_days')) {
        $this->markTestSkipped('Falta la migración de la vigencia por tipo de servicio.');
    }

    DB::beginTransaction();
    OperationServiceOrderValidity::overrideSettings(true, 10, 8);
});

afterEach(function (): void {
    OperationServiceOrderValidity::overrideSettings(null);
    Carbon::setTestNow();
    DB::rollBack();
});

function validityTestOrder(string $serviceType, string $approvedAt, ?int $validityDays = null): OperationServiceOrder
{
    $coordination = OperationCoordinationService::query()->latest('id')->first();

    if (! $coordination instanceof OperationCoordinationService) {
        test()->markTestSkipped('No hay un servicio de coordinación para colgar la orden.');
    }

    $order = OperationServiceOrder::query()->create([
        'operation_coordination_service_id' => $coordination->getKey(),
        'order_number' => 'QA-VIG-'.Str::upper(Str::random(8)),
        'service_type' => $serviceType,
        'status' => 'EN GESTION',
        'approved_at' => $approvedAt,
        'created_by' => 'QA',
    ]);

    if ($validityDays === null && func_num_args() === 3) {
        $order->forceFill(['validity_days' => null])->saveQuietly();
    }

    return $order->refresh();
}

it('los parámetros traen 8 días para medicamentos y 10 para el resto', function (): void {
    OperationServiceOrderValidity::overrideSettings(null);
    $settings = OperationServiceOrderSetting::current();

    expect($settings->medicationValidityDays())->toBeGreaterThan(0)
        ->and(OperationServiceOrderValidity::DEFAULT_MEDICATION_VALIDITY_DAYS)->toBe(8)
        ->and(OperationServiceOrderValidity::DEFAULT_VALIDITY_DAYS)->toBe(10);
});

it('cada orden nueva fija el plazo de su tipo de servicio', function (string $serviceType, int $expected): void {
    $order = validityTestOrder($serviceType, now()->toDateTimeString());

    expect($order->validity_days)->toBe($expected)
        ->and(OperationServiceOrderValidity::orderValidityDays($order))->toBe($expected);
})->with([
    'medicamentos' => ['MEDICAMENTOS', 8],
    'laboratorios' => ['LABORATORIOS', 10],
    'estudios' => ['IMAGENOLOGIA', 10],
    'especialista' => ['ESPECIALISTA', 10],
]);

it('la orden de medicamentos caduca al día 9 y la de laboratorio sigue vigente', function (): void {
    Carbon::setTestNow('2026-12-20 08:00:00');
    $medication = validityTestOrder('MEDICAMENTOS', '2026-12-11 10:00:00');
    $laboratory = validityTestOrder('LABORATORIOS', '2026-12-11 10:00:00');

    expect(OperationServiceOrderValidity::expiresAt($medication)?->format('Y-m-d'))->toBe('2026-12-19')
        ->and(OperationServiceOrderValidity::isExpired($medication))->toBeTrue()
        ->and(OperationServiceOrderValidity::isExpired($laboratory))->toBeFalse()
        ->and(OperationServiceOrderValidity::remainingDays($laboratory))->toBe(1);

    $overdue = OperationServiceOrderValidity::overdueQuery(OperationServiceOrderValidity::validityDays())->pluck('id');

    expect($overdue)->toContain($medication->getKey())
        ->not->toContain($laboratory->getKey());
});

it('una orden anterior al plazo por tipo sigue con el plazo general aunque sea de medicamentos', function (): void {
    Carbon::setTestNow('2026-12-20 08:00:00');
    $legacy = validityTestOrder('MEDICAMENTOS', '2026-12-11 10:00:00', null);

    expect($legacy->validity_days)->toBeNull()
        ->and(OperationServiceOrderValidity::orderValidityDays($legacy))->toBe(10)
        ->and(OperationServiceOrderValidity::isExpired($legacy))->toBeFalse()
        ->and(OperationServiceOrderValidity::overdueQuery(10)->pluck('id'))->not->toContain($legacy->getKey());
});

it('cambiar los parámetros no mueve el plazo de una orden ya creada', function (): void {
    $order = validityTestOrder('MEDICAMENTOS', now()->toDateTimeString());

    OperationServiceOrderValidity::overrideSettings(true, 10, 3);

    expect(OperationServiceOrderValidity::orderValidityDays($order->refresh()))->toBe(8)
        ->and(OperationServiceOrderValidity::validityDaysForServiceType('MEDICAMENTOS'))->toBe(3);
});

it('una orden finalizada nunca caduca', function (): void {
    Carbon::setTestNow('2026-12-30 08:00:00');
    $order = validityTestOrder('MEDICAMENTOS', '2026-12-01 10:00:00');
    $order->forceFill(['status' => 'FINALIZADO'])->saveQuietly();

    expect(OperationServiceOrderValidity::isExpired($order->refresh()))->toBeFalse()
        ->and(OperationServiceOrderValidity::overdueQuery(10)->pluck('id'))->not->toContain($order->getKey());
});
