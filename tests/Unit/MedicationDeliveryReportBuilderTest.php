<?php

declare(strict_types=1);

use App\Enums\OperationReportFormat;
use App\Enums\OperationReportType;
use App\Models\OperationCoordinationService;
use App\Models\OperationServiceOrder;
use App\Models\OperationServiceOrderItem;
use App\Models\TelemedicineCase;
use App\Models\TelemedicinePatientMedications;
use App\Support\Operations\OperationServiceOrderDocuments;
use App\Support\Operations\Reports\MedicationDeliveryReportBuilder;
use App\Support\Operations\Reports\OperationReportBuilder;
use App\Support\Operations\Reports\OperationReportFilters;
use App\Support\Operations\Reports\OperationReportGenerator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(Tests\TestCase::class);

/**
 * Escribe dentro de una transacción que siempre se revierte.
 */
beforeEach(function (): void {
    if (! Schema::hasTable('operation_service_orders') || ! Schema::hasTable('operation_service_order_items')) {
        $this->markTestSkipped('Faltan las tablas de órdenes de servicio en esta conexión.');
    }

    DB::beginTransaction();
});

afterEach(function (): void {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    Carbon::setTestNow();
});

it('expresa el tiempo de entrega en minutos, horas o días', function (int $minutes, string $label, float $hours): void {
    expect(MedicationDeliveryReportBuilder::duration($minutes))->toBe($label)
        ->and(MedicationDeliveryReportBuilder::hours($minutes))->toBe($hours);
})->with([
    'minutos' => [35, '35 min', 0.58],
    'horas y minutos' => [320, '5 h 20 min', 5.33],
    'horas exactas' => [120, '2 h', 2.0],
    'un día' => [1440, '1 d', 24.0],
    'días y horas' => [3060, '2 d 3 h', 51.0],
    'negativo' => [-5, '0 min', 0.0],
]);

it('registra el reporte en el grupo de medicamentos con excel, csv y pdf', function (): void {
    $type = OperationReportType::MedicationDeliveries;

    expect($type->group())->toBe(OperationReportType::GROUP_MEDICATIONS)
        ->and($type->isMedicationDeliveries())->toBeTrue()
        ->and($type->isDetail())->toBeTrue()
        ->and($type->hasManyRows())->toBeFalse()
        ->and($type->rowNoun())->toBe(['orden de servicio', 'órdenes de servicio'])
        ->and($type->label())->toBe('Reporte de entrega de medicamentos')
        ->and($type->formats())->toBe([OperationReportFormat::Excel, OperationReportFormat::Csv, OperationReportFormat::Pdf])
        ->and(OperationReportGenerator::shouldQueue($type, OperationReportFormat::Pdf, 1000))->toBeFalse()
        ->and(OperationReportGenerator::shouldQueue($type, OperationReportFormat::Pdf, 1001))->toBeTrue();
});

it('calcula la entrega por el comprobante, deja las pendientes y excluye las canceladas', function (): void {
    $case = TelemedicineCase::query()->whereNotNull('telemedicine_patient_id')->orderByDesc('id')->first();

    if (! $case instanceof TelemedicineCase) {
        test()->markTestSkipped('No hay casos de telemedicina para armar el escenario.');
    }

    Carbon::setTestNow(Carbon::parse('2031-03-10 12:00:00', (string) config('app.timezone')));

    $coordination = OperationCoordinationService::query()->create([
        'telemedicine_case_id' => $case->id,
        'telemedicine_patient_id' => $case->telemedicine_patient_id,
        'patient' => 'PACIENTE MDR',
        'ci_patient' => 'V-8888888',
        'contractor' => 'MDR',
        'relationship_patient' => 'TITULAR',
        'symptoms_diagnosis' => 'PRUEBA MDR',
        'status' => 'PENDIENTE',
        'managed_by' => 'TDG',
        'created_by' => 'MDR',
    ]);

    $medication = fn (string $name, bool $covered): TelemedicinePatientMedications => TelemedicinePatientMedications::query()->create([
        'telemedicine_patient_id' => $case->telemedicine_patient_id,
        'telemedicine_case_id' => $case->id,
        'operation_coordination_service_id' => $coordination->id,
        'medicine' => $name,
        'indications' => 'PRUEBA MDR',
        'quantity' => 2,
        'status' => 'PENDIENTE',
        'is_covered' => $covered,
    ]);

    $order = function (string $number, string $status, string $createdAt, array $documents = [], ?TelemedicinePatientMedications $linked = null) use ($coordination): OperationServiceOrder {
        $order = OperationServiceOrder::query()->create([
            'operation_coordination_service_id' => $coordination->id,
            'order_number' => $number,
            'service_type' => 'MEDICAMENTOS',
            'status' => $status,
            'total_amount_usd' => 10,
            'created_by' => 'MDR',
            'uploaded_documents' => $documents,
        ]);
        $order->forceFill(['created_at' => Carbon::parse($createdAt)])->saveQuietly();

        OperationServiceOrderItem::query()->create([
            'operation_service_order_id' => $order->id,
            'telemedicine_patient_medication_id' => $linked?->id,
            'item_name' => 'MDR ACETAMINOFEN 500MG',
            'category' => 'MEDICAMENTOS',
            'quantity' => 2,
            'amount' => 5,
            'currency' => 'USD',
            'created_by' => 'MDR',
        ]);

        return $order;
    };

    $order('ORD-MDR-ENTREGADA', 'FINALIZADO', '2031-03-01 08:00:00', [[
        'document_name' => 'comprobante',
        'file_path' => 'mdr/comprobante.jpg',
        'document_types' => [OperationServiceOrderDocuments::MEDICATION_DELIVERY_RECEIPT],
        'uploaded_at' => '2031-03-01 13:20:00',
    ]], $medication('MDR CUBIERTO', true));
    $order('ORD-MDR-PENDIENTE', 'EN GESTION', '2031-03-08 12:00:00', [], $medication('MDR NO CUBIERTO', false));
    $order('ORD-MDR-CADUCADA', 'CADUCADA', '2031-03-02 09:00:00');
    $order('ORD-MDR-CANCELADA', 'CANCELADA', '2031-03-03 09:00:00');

    $filters = OperationReportFilters::fromArray([
        'period' => OperationReportFilters::PERIOD_CUSTOM,
        'from' => '2031-03-01',
        'to' => '2031-03-10',
    ]);

    $data = OperationReportBuilder::build(OperationReportType::MedicationDeliveries, $filters);
    $rows = collect(iterator_to_array($data->rows, false))->keyBy(1);

    expect(OperationReportBuilder::count(OperationReportType::MedicationDeliveries, $filters))->toBe(3)
        ->and($rows->keys()->all())->not->toContain('ORD-MDR-CANCELADA')
        ->and($rows['ORD-MDR-ENTREGADA'])->toBe([
            $case->code,
            'ORD-MDR-ENTREGADA',
            $rows['ORD-MDR-ENTREGADA'][2],
            $rows['ORD-MDR-ENTREGADA'][3],
            '01/03/2031 08:00',
            'MDR ACETAMINOFEN 500MG ×2',
            'Cubierto',
            '01/03/2031 13:20',
            '5 h 20 min',
            5.33,
        ])
        ->and($rows['ORD-MDR-PENDIENTE'][6])->toBe('No cubierto')
        ->and($rows['ORD-MDR-PENDIENTE'][7])->toBe(MedicationDeliveryReportBuilder::PENDING_LABEL)
        ->and($rows['ORD-MDR-PENDIENTE'][8])->toBe('Lleva 2 d')
        ->and($rows['ORD-MDR-PENDIENTE'][9])->toBeNull()
        ->and($rows['ORD-MDR-CADUCADA'][6])->toBe(MedicationDeliveryReportBuilder::COVERAGE_UNKNOWN)
        ->and($rows['ORD-MDR-CADUCADA'][7])->toBe(MedicationDeliveryReportBuilder::EXPIRED_LABEL)
        ->and($data->totals[7])->toBe('1 entregada')
        ->and($data->totals[8])->toBe('Promedio 5 h 20 min')
        ->and(implode(' | ', $data->criteria))->toContain('Entregadas: 1 · Sin entregar: 1 · Caducadas: 1');

    $numbers = fn (array $extra): array => collect(iterator_to_array(OperationReportBuilder::build(
        OperationReportType::MedicationDeliveries,
        OperationReportFilters::fromArray(['period' => OperationReportFilters::PERIOD_CUSTOM, 'from' => '2031-03-01', 'to' => '2031-03-10', ...$extra]),
    )->rows, false))->pluck(1)->sort()->values()->all();

    expect($numbers(['order_statuses' => ['FINALIZADO']]))->toBe(['ORD-MDR-ENTREGADA'])
        ->and($numbers(['order_statuses' => ['CANCELADA']]))->toBe(['ORD-MDR-CANCELADA'])
        ->and($numbers(['order_statuses' => ['EN GESTION', 'CADUCADA']]))->toBe(['ORD-MDR-CADUCADA', 'ORD-MDR-PENDIENTE'])
        ->and($numbers(['coverages' => ['Cubierto']]))->toBe(['ORD-MDR-ENTREGADA'])
        ->and($numbers(['coverages' => ['No cubierto']]))->toBe(['ORD-MDR-PENDIENTE'])
        ->and($numbers(['coverages' => ['Cubierto', 'No cubierto']]))->toBe(['ORD-MDR-CADUCADA', 'ORD-MDR-ENTREGADA', 'ORD-MDR-PENDIENTE'])
        ->and($numbers(['order_statuses' => ['FINALIZADO'], 'coverages' => ['No cubierto']]))->toBe([]);
});
