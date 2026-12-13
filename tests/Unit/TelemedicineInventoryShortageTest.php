<?php

declare(strict_types=1);

use App\Models\TelemedicineCase;
use App\Models\TelemedicineDoctor;
use App\Models\TelemedicineInventoryShortage;
use App\Support\Telemedicine\TelemedicineInventoryShortageRecorder;
use App\Support\Telemedicine\TelemedicineMedicationCoverage;
use App\Support\Telemedicine\TelemedicineMedicationInventoryOptions;
use App\Support\Telemedicine\TelemedicineMedicationPicker;
use App\Support\Telemedicine\TelemedicineMedicationsPdfRows;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(Tests\TestCase::class);

/**
 * Lee el inventario real de medicamentos; lo que escribe va en una transacción que se revierte.
 */
beforeEach(function (): void {
    DB::beginTransaction();
});

afterEach(function (): void {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
});

/**
 * @return array{zero: array{id: int, name: string}, stocked: array{id: int, name: string, existence: int}}|null
 */
function inventoryShortageSamples(): ?array
{
    $zero = null;
    $stocked = null;

    foreach (TelemedicineMedicationPicker::items(TelemedicineMedicationInventoryOptions::WAREHOUSE_DIAGNOMOVIL) as $id => $item) {
        if ($zero === null && $item['existence'] <= 0) {
            $zero = ['id' => (int) $id, 'name' => $item['name']];
        }

        if ($stocked === null && $item['existence'] >= 2) {
            $stocked = ['id' => (int) $id, 'name' => $item['name'], 'existence' => (int) $item['existence']];
        }
    }

    return $zero !== null && $stocked !== null ? ['zero' => $zero, 'stocked' => $stocked] : null;
}

it('convierte el «agregado a mano» del selector de inventario en cubierto sin inventario', function (): void {
    $value = TelemedicineMedicationCoverage::manualOptionValue('  amoxicilina   875mg ');
    $row = ['operation_inventory_id' => $value, 'covered_medicines' => null, 'medicines' => null, 'indications' => 'X'];

    expect($value)->toBe('manual:AMOXICILINA 875MG')
        ->and(TelemedicineMedicationCoverage::manualNameFromOption($value))->toBe('AMOXICILINA 875MG')
        ->and(TelemedicineMedicationCoverage::manualNameFromOption('15'))->toBeNull()
        ->and(TelemedicineMedicationCoverage::manualNameFromOption('manual:   '))->toBeNull()
        ->and(TelemedicineMedicationCoverage::rowHasInventory($row))->toBeFalse()
        ->and(TelemedicineMedicationCoverage::rowHasCoveredWithoutInventory($row))->toBeTrue()
        ->and(TelemedicineMedicationCoverage::rowIsCovered($row))->toBeTrue()
        ->and(TelemedicineMedicationCoverage::exclusiveSourceError($row, 1))->toBeNull()
        ->and(TelemedicineMedicationCoverage::medicineNameFromRow($row))->toBe('AMOXICILINA 875MG')
        ->and(TelemedicineMedicationCoverage::canonicalRow($row))->toMatchArray([
            'operation_inventory_id' => null,
            'covered_medicines' => 'AMOXICILINA 875MG',
        ])
        ->and(TelemedicineMedicationCoverage::persistPayloadFromRow($row))->toBe([
            'operation_inventory_id' => null,
            'medicine' => 'AMOXICILINA 875MG',
            'is_covered' => true,
            'should_deduct_inventory' => false,
        ]);
});

it('solo acepta ids numéricos como inventario y no mezcla fuentes', function (): void {
    expect(TelemedicineMedicationCoverage::rowHasInventory(['operation_inventory_id' => '12']))->toBeTrue()
        ->and(TelemedicineMedicationCoverage::rowHasInventory(['operation_inventory_id' => 12]))->toBeTrue()
        ->and(TelemedicineMedicationCoverage::rowHasInventory(['operation_inventory_id' => '0']))->toBeFalse()
        ->and(TelemedicineMedicationCoverage::rowHasInventory(['operation_inventory_id' => 'abc']))->toBeFalse()
        ->and(TelemedicineMedicationCoverage::exclusiveSourceError([
            'operation_inventory_id' => 'manual:X',
            'medicines' => 'IBUPROFENO',
        ], 3))->toContain('fila 3');
});

it('la receta y la revisión muestran el agregado a mano como cubierto', function (): void {
    $rows = TelemedicineMedicationsPdfRows::normalize([
        ['operation_inventory_id' => 'manual:LOSARTAN 50MG', 'medicines' => null, 'indications' => '1 DIARIA', 'quantity' => 2],
        ['operation_inventory_id' => null, 'medicines' => 'IBUPROFENO 400MG', 'indications' => 'C/8H', 'quantity' => null],
    ]);

    expect($rows[0])->toMatchArray([
        'medicines' => 'LOSARTAN 50MG',
        'operation_inventory_id' => null,
        'covered_medicines' => 'LOSARTAN 50MG',
        'coverage' => 'Cubierto',
        'quantity' => 2,
    ])->and($rows[1])->toMatchArray([
        'medicines' => 'IBUPROFENO 400MG',
        'coverage' => 'No cubierto',
    ]);
});

it('etiqueta las opciones con la existencia y ofrece agregar a mano lo que no está', function (): void {
    expect(TelemedicineMedicationPicker::label('ACETAMINOFEN', 12))->toBe('ACETAMINOFEN · Existencia: 12')
        ->and(TelemedicineMedicationPicker::label('ACETAMINOFEN', 0))->toBe('ACETAMINOFEN · Sin existencia (queda como falla)')
        ->and(TelemedicineMedicationPicker::label('ACETAMINOFEN', null))->toBe('ACETAMINOFEN')
        ->and(TelemedicineMedicationPicker::manualOptionLabel('X'))->toContain('➕ Agregar «X»');

    $samples = inventoryShortageSamples();

    if ($samples === null) {
        test()->markTestSkipped('El almacén Diagnomóvil no tiene medicamentos en cero y con existencia para probar.');
    }

    $warehouse = TelemedicineMedicationInventoryOptions::WAREHOUSE_DIAGNOMOVIL;
    $options = TelemedicineMedicationPicker::coveredOptions($warehouse);

    expect($options)->toHaveKey($samples['zero']['id'])
        ->and($options[$samples['zero']['id']])->toContain('Sin existencia')
        ->and(TelemedicineMedicationPicker::uncoveredOptions($warehouse))->toHaveKey($samples['zero']['name'])
        ->and(TelemedicineMedicationPicker::coveredSearch($warehouse, $samples['stocked']['name']))->toHaveKey($samples['stocked']['id'])
        ->and(TelemedicineMedicationPicker::coveredSearch($warehouse, $samples['stocked']['name']))->not->toHaveKey(TelemedicineMedicationCoverage::manualOptionValue($samples['stocked']['name']))
        ->and(TelemedicineMedicationPicker::coveredSearch($warehouse, 'ZZQX MEDICAMENTO INEXISTENTE'))->toBe([
            'manual:ZZQX MEDICAMENTO INEXISTENTE' => '➕ Agregar «ZZQX MEDICAMENTO INEXISTENTE» (no está en el inventario)',
        ])
        ->and(TelemedicineMedicationPicker::uncoveredSearch($warehouse, 'zzqx inexistente'))->toHaveKey('ZZQX INEXISTENTE')
        ->and(TelemedicineMedicationPicker::coveredSearch($warehouse, 'ab'))->not->toHaveKey('manual:AB')
        ->and(TelemedicineMedicationPicker::coveredLabel($warehouse, 'manual:ZZQX'))->toBe('ZZQX · Agregado a mano (queda como falla)')
        ->and(TelemedicineMedicationPicker::uncoveredLabel($warehouse, 'zzqx'))->toBe('ZZQX · Agregado a mano (queda como falla)');
});

it('detecta como falla lo agregado a mano, lo que está en cero y lo que no alcanza, una vez por medicamento', function (): void {
    $samples = inventoryShortageSamples();

    if ($samples === null) {
        test()->markTestSkipped('El almacén Diagnomóvil no tiene medicamentos en cero y con existencia para probar.');
    }

    $warehouse = TelemedicineMedicationInventoryOptions::WAREHOUSE_DIAGNOMOVIL;
    $stocked = $samples['stocked'];

    $rows = [
        ['operation_inventory_id' => (string) $samples['zero']['id'], 'quantity' => 1],
        ['operation_inventory_id' => (string) $stocked['id'], 'quantity' => 1],
        ['operation_inventory_id' => (string) $stocked['id'], 'quantity' => $stocked['existence'] + 5],
        ['operation_inventory_id' => 'manual:ZZQX CUBIERTO MANUAL', 'quantity' => 1],
        ['medicines' => 'ZZQX NO CUBIERTO MANUAL'],
        ['medicines' => $samples['zero']['name']],
        ['medicines' => 'zzqx no cubierto manual'],
    ];

    $byName = collect(TelemedicineInventoryShortageRecorder::detect($rows, $warehouse, false))->keyBy('medicine');

    expect($byName)->toHaveCount(4)
        ->and($byName[$samples['zero']['name']])->toMatchArray([
            'row' => 0,
            'reason' => TelemedicineInventoryShortage::REASON_OUT_OF_STOCK,
            'operation_inventory_id' => $samples['zero']['id'],
        ])
        ->and($byName[$stocked['name']])->toMatchArray([
            'row' => 2,
            'reason' => TelemedicineInventoryShortage::REASON_INSUFFICIENT_STOCK,
            'existence' => $stocked['existence'],
            'requested_quantity' => $stocked['existence'] + 5,
        ])
        ->and($byName['ZZQX CUBIERTO MANUAL'])->toMatchArray([
            'reason' => TelemedicineInventoryShortage::REASON_NOT_IN_INVENTORY,
            'is_covered' => true,
        ])
        ->and($byName['ZZQX NO CUBIERTO MANUAL'])->toMatchArray([
            'reason' => TelemedicineInventoryShortage::REASON_NOT_IN_INVENTORY,
            'is_covered' => false,
        ]);
});

it('sin almacén solo registra lo que no existe y respeta el «Cubierto por» del proveedor', function (): void {
    $catalog = TelemedicineMedicationPicker::items(null);

    if ($catalog === []) {
        test()->markTestSkipped('No hay catálogo de medicamentos.');
    }

    $known = reset($catalog)['name'];

    $shortages = TelemedicineInventoryShortageRecorder::detect([
        ['medicines' => $known, 'quantity' => 999],
        ['covered_medicines' => 'ZZQX DEL PROVEEDOR'],
        ['medicines' => 'ZZQX NO EXISTE'],
    ], null, true);

    expect($shortages)->toHaveCount(1)
        ->and($shortages[0])->toMatchArray([
            'medicine' => 'ZZQX NO EXISTE',
            'reason' => TelemedicineInventoryShortage::REASON_NOT_IN_INVENTORY,
            'existence' => null,
        ]);
});

it('guarda las fallas con médico, paciente y caso', function (): void {
    if (! Schema::hasTable('telemedicine_inventory_shortages')) {
        test()->markTestSkipped('Falta la tabla de fallas de inventario.');
    }

    $case = TelemedicineCase::query()->with('telemedicineDoctor')->where('belongs_to', 'Diagnomovil')->whereNotNull('telemedicine_patient_id')->orderByDesc('id')->first();
    $doctor = TelemedicineDoctor::query()->where('managed_by', 'TDG')->whereNull('supplier_id')->first();

    if (! $case instanceof TelemedicineCase || ! $doctor instanceof TelemedicineDoctor) {
        test()->markTestSkipped('No hay caso de Diagnomóvil o médico TDG para armar el escenario.');
    }

    $before = TelemedicineInventoryShortage::query()->count();

    $saved = TelemedicineInventoryShortageRecorder::recordForConsultation(
        consultationId: 999999,
        case: $case,
        doctor: $doctor,
        patient: null,
        rows: [['operation_inventory_id' => 'manual:ZZQX PRUEBA FALLA', 'quantity' => 1, 'indications' => 'X']],
        medicationIdsByRow: [0 => 888888],
        patientName: 'PACIENTE ZZQX',
        patientIdentification: 'V-1',
    );

    $shortage = TelemedicineInventoryShortage::query()->latest('id')->first();

    expect($saved)->toBe(1)
        ->and(TelemedicineInventoryShortage::query()->count())->toBe($before + 1)
        ->and($shortage?->toArray())->toMatchArray([
            'medicine' => 'ZZQX PRUEBA FALLA',
            'reason' => TelemedicineInventoryShortage::REASON_NOT_IN_INVENTORY,
            'is_covered' => true,
            'warehouse' => TelemedicineMedicationInventoryOptions::WAREHOUSE_DIAGNOMOVIL,
            'telemedicine_case_id' => $case->id,
            'case_code' => $case->code,
            'telemedicine_patient_id' => $case->telemedicine_patient_id,
            'patient_name' => 'PACIENTE ZZQX',
            'patient_identification' => 'V-1',
            'telemedicine_doctor_id' => $doctor->id,
            'doctor_name' => $doctor->full_name,
            'telemedicine_consultation_patient_id' => 999999,
            'telemedicine_patient_medication_id' => 888888,
            'status' => TelemedicineInventoryShortage::STATUS_PENDING,
        ]);
});

it('registra el recurso en Operaciones con permisos de menú y de revisión', function (): void {
    $root = dirname(__DIR__, 2);
    $create = file_get_contents($root.'/app/Filament/Telemedicina/Resources/TelemedicineConsultationPatients/Pages/CreateTelemedicineConsultationPatient.php');
    $navigation = file_get_contents($root.'/app/Support/Filament/DepartmentNavigationPermissionRegistry.php');
    $actions = file_get_contents($root.'/app/Filament/Operations/Resources/TelemedicineInventoryShortages/Actions/InventoryShortageActions.php');

    expect($create)->toContain('TelemedicineInventoryShortageRecorder::recordForConsultation(')
        ->and($navigation)->toContain("TelemedicineInventoryShortageResource::class => ['fallas-inventario']")
        ->and($actions)->toContain('BusinessFilamentActionPermissionRegistry::REVIEW_INVENTORY_SHORTAGES')
        ->and($actions)->toContain("->where('status', TelemedicineInventoryShortage::STATUS_PENDING)");
});

it('sincroniza con Farmadoc por acción masiva, con permiso, en cola y sin reenviar las sincronizadas salvo que se pida', function (): void {
    $root = dirname(__DIR__, 2);
    $actions = file_get_contents($root.'/app/Filament/Operations/Resources/TelemedicineInventoryShortages/Actions/InventoryShortageActions.php');
    $table = file_get_contents($root.'/app/Filament/Operations/Resources/TelemedicineInventoryShortages/Tables/TelemedicineInventoryShortagesTable.php');

    expect($table)->toContain('InventoryShortageActions::syncFarmadocBulk()')
        ->and($actions)->toContain("BulkAction::make('sync_inventory_shortages_farmadoc')")
        ->and($actions)->toContain("->visible(fn (): bool => self::canReview() && FarmadocShortageSync::isAvailable())")
        ->and($actions)->toContain('TelemedicineInventoryShortage::SYNC_DONE && ! $includeSynced')
        ->and($actions)->toContain('FarmadocShortageSync::queue($record);')
        ->and($actions)->toContain('self::SYNC_BULK_MAX');
});
