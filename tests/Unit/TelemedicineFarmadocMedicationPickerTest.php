<?php

declare(strict_types=1);

use App\Models\TelemedicineInventoryShortage;
use App\Services\Farmadoc\FarmadocBranchesClient;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\ClinicalEntitlements\ClinicalConsultationConsumption;
use App\Support\Telemedicine\ConsultationClinicalSelections;
use App\Support\Telemedicine\TelemedicineFarmadocMedicationPicker;
use App\Support\Telemedicine\TelemedicineInventoryShortageRecorder;
use App\Support\Telemedicine\TelemedicineMedicationCoverage;
use App\Support\Telemedicine\TelemedicineMedicationsPdfRows;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Once;

uses(Tests\TestCase::class);

/**
 * Sucursal y medicamentos del Inventario TDG (Farmadoc) en la consulta de telemedicina.
 * Farmadoc se simula con Http::fake; se usa una sucursal ficticia y se limpian sus cachés.
 */
const FAKE_BRANCH = 990001;

/**
 * Las sucursales se guardan en una sola clave: se respaldan y se restauran para no dejar las
 * sucursales simuladas en la caché real.
 *
 * @return array<string, mixed>
 */
function backupFarmadocBranchCaches(): array
{
    return [
        FarmadocBranchesClient::CACHE_KEY => Cache::get(FarmadocBranchesClient::CACHE_KEY),
        FarmadocBranchesClient::STALE_CACHE_KEY => Cache::get(FarmadocBranchesClient::STALE_CACHE_KEY),
    ];
}

/**
 * @param  array<string, mixed>  $backup
 */
function restoreFarmadocBranchCaches(array $backup): void
{
    foreach ($backup as $key => $value) {
        $value === null ? Cache::forget($key) : Cache::put($key, $value, now()->addHours(24));
    }
}

function forgetFakeFarmadocCaches(): void
{
    FarmadocBranchesClient::forget();
    Cache::forget(FarmadocBranchesClient::STALE_CACHE_KEY);
    Cache::forget(FarmadocMeneGrandeInventoryClient::CACHE_KEY.'.'.FAKE_BRANCH);
    Cache::forget(FarmadocMeneGrandeInventoryClient::STALE_CACHE_KEY.'.'.FAKE_BRANCH);
    Once::flush();
}

beforeEach(function (): void {
    config(['services.farmadoc.base_url' => 'https://farmadoc.test', 'services.farmadoc.mene_grande_token' => 'token-de-prueba']);
    $this->branchCacheBackup = backupFarmadocBranchCaches();
    forgetFakeFarmadocCaches();

    Http::fake([
        'farmadoc.test/api/external/visible-branches*' => Http::response([
            'origin' => ['name' => 'LAS DELICIAS'],
            'data' => [
                ['id' => FAKE_BRANCH, 'name' => 'SUCURSAL QA TDG', 'city' => 'MARACAIBO', 'inventory' => true, 'orders' => true],
                ['id' => FAKE_BRANCH + 1, 'name' => 'SOLO PEDIDOS', 'inventory' => false, 'orders' => true],
            ],
        ]),
        'farmadoc.test/api/external/inventory/mene-grande*' => Http::response([
            'branch' => ['id' => FAKE_BRANCH, 'name' => 'SUCURSAL QA TDG'],
            'data' => [
                ['inventory_id' => 501, 'product_id' => 9001, 'name' => 'Losartan 50mg', 'category' => 'Medicamentos', 'quantity' => 4, 'available_quantity' => 4],
                ['inventory_id' => 502, 'product_id' => 9002, 'name' => 'Amoxicilina 500mg', 'category' => 'Medicamentos', 'quantity' => 0, 'available_quantity' => 0],
                ['inventory_id' => 503, 'product_id' => 9003, 'name' => 'Aceite 1L', 'category' => 'Alimentos', 'quantity' => 9, 'available_quantity' => 9],
            ],
        ]),
    ]);
});

afterEach(function (): void {
    forgetFakeFarmadocCaches();
    restoreFarmadocBranchCaches($this->branchCacheBackup ?? []);
});

it('codifica el producto de Farmadoc y lo convierte en una fila guardable', function (): void {
    $value = TelemedicineMedicationCoverage::farmadocOptionValue(501, 9001, 'losartan 50mg');
    $covered = ['operation_inventory_id' => $value, 'medicines' => null, 'indications' => 'DIARIA', 'quantity' => 2];
    $uncovered = ['operation_inventory_id' => null, 'medicines' => $value, 'indications' => 'DIARIA'];

    expect($value)->toBe('fd:501:9001:LOSARTAN 50MG')
        ->and(TelemedicineMedicationCoverage::farmadocPickFromValue($value))->toBe(['inventory_id' => 501, 'product_id' => 9001, 'name' => 'LOSARTAN 50MG'])
        ->and(TelemedicineMedicationCoverage::farmadocPickFromValue('fd:abc:1:X'))->toBeNull()
        ->and(TelemedicineMedicationCoverage::farmadocPickFromValue('fd:5:1:'))->toBeNull()
        ->and(TelemedicineMedicationCoverage::rowIsCovered($covered))->toBeTrue()
        ->and(TelemedicineMedicationCoverage::rowHasInventory($covered))->toBeFalse()
        ->and(TelemedicineMedicationCoverage::exclusiveSourceError($covered, 1))->toBeNull()
        ->and(TelemedicineMedicationCoverage::persistPayloadFromRow($covered))->toMatchArray(['operation_inventory_id' => null, 'medicine' => 'LOSARTAN 50MG', 'is_covered' => true])
        ->and(TelemedicineMedicationCoverage::persistPayloadFromRow($uncovered))->toMatchArray(['medicine' => 'LOSARTAN 50MG', 'is_covered' => false])
        ->and(TelemedicineMedicationCoverage::farmadocIdsFromRow($uncovered))->toBe(['farmadoc_inventory_id' => 501, 'farmadoc_product_id' => 9001])
        ->and(ClinicalConsultationConsumption::requestedChannels(['complements' => [1], 'medications' => [$covered]]))->toHaveKey('MEDICATION')
        ->and(ClinicalConsultationConsumption::requestedChannels(['complements' => [1], 'medications' => [$uncovered]]))->not->toHaveKey('MEDICATION');

    $rows = TelemedicineMedicationsPdfRows::normalize([$covered, $uncovered]);

    expect($rows[0])->toMatchArray(['medicines' => 'LOSARTAN 50MG', 'coverage' => 'Cubierto', 'farmadoc_inventory_id' => 501, 'farmadoc_product_id' => 9001])
        ->and($rows[1])->toMatchArray(['medicines' => 'LOSARTAN 50MG', 'coverage' => 'No cubierto', 'farmadoc_inventory_id' => 501])
        ->and(ConsultationClinicalSelections::fromFormData(['medications' => [$covered]])->medications[0])->toMatchArray(['covered_medicines' => 'LOSARTAN 50MG', 'farmadoc_inventory_id' => 501]);
});

it('lista solo las sucursales de inventario y solo los medicamentos de la sucursal, también los que están en cero', function (): void {
    expect(TelemedicineFarmadocMedicationPicker::branchOptions())->toBe([FAKE_BRANCH => 'SUCURSAL QA TDG · MARACAIBO'])
        ->and(TelemedicineFarmadocMedicationPicker::branch(FAKE_BRANCH + 1))->toBeNull()
        ->and(TelemedicineFarmadocMedicationPicker::branch((string) FAKE_BRANCH))->toBe(['id' => FAKE_BRANCH, 'name' => 'SUCURSAL QA TDG'])
        ->and(TelemedicineFarmadocMedicationPicker::coveredOptions(null))->toBe([])
        ->and(TelemedicineFarmadocMedicationPicker::coveredOptions(FAKE_BRANCH))->toBe([
            'fd:502:9002:AMOXICILINA 500MG' => 'AMOXICILINA 500MG · Sin existencia (queda como falla)',
            'fd:501:9001:LOSARTAN 50MG' => 'LOSARTAN 50MG · Disponible: 4',
        ])
        ->and(TelemedicineFarmadocMedicationPicker::coveredSearch(FAKE_BRANCH, 'losar'))->toHaveKey('fd:501:9001:LOSARTAN 50MG')
        ->and(TelemedicineFarmadocMedicationPicker::coveredSearch(FAKE_BRANCH, 'losartan 50mg'))->not->toHaveKey('manual:LOSARTAN 50MG')
        ->and(TelemedicineFarmadocMedicationPicker::coveredSearch(FAKE_BRANCH, 'ibuprofeno 400'))->toBe(['manual:IBUPROFENO 400' => '➕ Agregar «IBUPROFENO 400» (no está en el inventario)'])
        ->and(TelemedicineFarmadocMedicationPicker::uncoveredSearch(FAKE_BRANCH, 'ibuprofeno 400'))->toHaveKey('IBUPROFENO 400')
        ->and(TelemedicineFarmadocMedicationPicker::label(FAKE_BRANCH, 'manual:IBUPROFENO 400'))->toBe('IBUPROFENO 400 · Agregado a mano (queda como falla)')
        ->and(TelemedicineFarmadocMedicationPicker::rowBranchError(['operation_inventory_id' => 'fd:777:1:OTRO'], FAKE_BRANCH, 3))->toContain('fila 3')
        ->and(TelemedicineFarmadocMedicationPicker::rowBranchError(['medicines' => 'fd:501:9001:LOSARTAN 50MG'], FAKE_BRANCH, 1))->toBeNull();
});

it('registra como falla lo que no alcanza, lo que está en cero y lo agregado a mano, con la sucursal', function (): void {
    TelemedicineFarmadocMedicationPicker::items(FAKE_BRANCH);
    Once::flush();

    $rows = TelemedicineMedicationsPdfRows::normalize([
        ['operation_inventory_id' => 'fd:501:9001:LOSARTAN 50MG', 'quantity' => 6],
        ['medicines' => 'fd:502:9002:AMOXICILINA 500MG'],
        ['operation_inventory_id' => 'manual:IBUPROFENO 400', 'quantity' => 1],
        ['operation_inventory_id' => 'fd:501:9001:LOSARTAN 50MG', 'quantity' => 1],
    ]);

    $byName = collect(TelemedicineInventoryShortageRecorder::detect($rows, 'SUCURSAL QA TDG', false, FAKE_BRANCH))->keyBy('medicine');

    expect($byName)->toHaveCount(3)
        ->and($byName['LOSARTAN 50MG'])->toMatchArray(['reason' => TelemedicineInventoryShortage::REASON_INSUFFICIENT_STOCK, 'existence' => 4, 'requested_quantity' => 6, 'is_covered' => true])
        ->and($byName['AMOXICILINA 500MG'])->toMatchArray(['reason' => TelemedicineInventoryShortage::REASON_OUT_OF_STOCK, 'is_covered' => false])
        ->and($byName['IBUPROFENO 400'])->toMatchArray(['reason' => TelemedicineInventoryShortage::REASON_NOT_IN_INVENTORY, 'is_covered' => true])
        ->and(TelemedicineInventoryShortageRecorder::detect(
            TelemedicineMedicationsPdfRows::normalize([['operation_inventory_id' => 'fd:501:9001:LOSARTAN 50MG', 'quantity' => 2]]),
            'SUCURSAL QA TDG',
            false,
            FAKE_BRANCH,
        ))->toBe([]);
});

it('la consulta exige la sucursal primero, bloquea los selectores sin ella y guarda la sucursal en cada medicamento', function (): void {
    $root = dirname(__DIR__, 2);
    $form = (string) file_get_contents($root.'/app/Filament/Telemedicina/Resources/TelemedicineConsultationPatients/Schemas/TelemedicineConsultationPatientForm.php');
    $create = (string) file_get_contents($root.'/app/Filament/Telemedicina/Resources/TelemedicineConsultationPatients/Pages/CreateTelemedicineConsultationPatient.php');

    expect($form)->toContain("Select::make('farmadoc_branch_id')", '¿Desde qué sucursal se entregarán los medicamentos?', '->required($branchRequired)', "'Primero elija la sucursal'", '->disabled($rowLocked)', 'TelemedicineFarmadocMedicationPicker::rowBranchError(')
        ->and(strpos($form, "Select::make('farmadoc_branch_id')"))->toBeLessThan(strpos($form, "Repeater::make('medications')"))
        ->and($create)->toContain("TelemedicineFarmadocMedicationPicker::branch(\$this->data['farmadoc_branch_id'] ?? null)", '$medications->farmadoc_branch_id = ', '$medications->farmadoc_inventory_id = ', 'farmadocBranch: $this->farmadocBranch');
});
