<?php

declare(strict_types=1);

use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\Telemedicine\TelemedicineFarmadocMedicationPicker;
use App\Support\Telemedicine\TelemedicineMedicationCoverage;
use App\Support\Telemedicine\TelemedicineMedicationPicker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Once;

uses(Tests\TestCase::class);

/**
 * Buscador de medicamentos de la consulta (Inventario TDC cubierto y No cubierto): busca por
 * nombre y por principio activo, sin distinguir mayúsculas ni tildes, y la opción muestra el
 * principio activo. La sucursal de Farmadoc se simula en caché y se limpia al terminar.
 */
const ACTIVE_INGREDIENT_BRANCH = 990077;

beforeEach(function (): void {
    Once::flush();
    Cache::put(FarmadocMeneGrandeInventoryClient::CACHE_KEY.'.'.ACTIVE_INGREDIENT_BRANCH, [
        'branch_id' => ACTIVE_INGREDIENT_BRANCH,
        'branch_name' => 'SUCURSAL QA',
        'generated_at' => now()->toIso8601String(),
        'fetched_at' => now()->toIso8601String(),
        'stale' => false,
        'error' => null,
        'rows' => [
            ['inventory_id' => 701, 'product_id' => 8701, 'name' => 'COZAAR 50MG X 30', 'category' => 'MEDICAMENTOS', 'available_quantity' => 3, 'active_ingredients' => 'Losartán potásico'],
            ['inventory_id' => 702, 'product_id' => 8702, 'name' => 'ACETAMINOFEN 500MG', 'category' => 'MEDICAMENTOS', 'available_quantity' => 0, 'active_ingredients' => 'ACETAMINOFEN'],
            ['inventory_id' => 703, 'product_id' => 8703, 'name' => 'ATAMEL FORTE 650MG', 'category' => 'MEDICAMENTOS', 'available_quantity' => 10, 'active_ingredients' => 'Acetaminofén'],
            ['inventory_id' => 704, 'product_id' => 8704, 'name' => 'IBUPROFENO 400MG', 'category' => 'MEDICAMENTOS', 'available_quantity' => 5, 'active_ingredients' => null],
        ],
    ], 300);
});

afterEach(function (): void {
    Cache::forget(FarmadocMeneGrandeInventoryClient::CACHE_KEY.'.'.ACTIVE_INGREDIENT_BRANCH);
    Once::flush();
});

it('Inventario TDC: la opción y el valor elegido muestran el principio activo', function (): void {
    $cozaar = TelemedicineMedicationCoverage::farmadocOptionValue(701, 8701, 'COZAAR 50MG X 30');
    $options = TelemedicineFarmadocMedicationPicker::coveredOptions(ACTIVE_INGREDIENT_BRANCH);

    expect($options[$cozaar])->toBe('COZAAR 50MG X 30 · LOSARTÁN POTÁSICO · Disponible: 3')
        ->and(TelemedicineFarmadocMedicationPicker::label(ACTIVE_INGREDIENT_BRANCH, $cozaar))->toBe('COZAAR 50MG X 30 · LOSARTÁN POTÁSICO · Disponible: 3')
        ->and($options[TelemedicineMedicationCoverage::farmadocOptionValue(702, 8702, 'ACETAMINOFEN 500MG')])->toBe('ACETAMINOFEN 500MG · Sin existencia (queda como falla)')
        ->and($options[TelemedicineMedicationCoverage::farmadocOptionValue(704, 8704, 'IBUPROFENO 400MG')])->toBe('IBUPROFENO 400MG · Disponible: 5');
});

it('Inventario TDC y No cubierto buscan por principio activo, sin tildes y combinando palabras', function (string $search, int $inventoryId): void {
    $covered = TelemedicineFarmadocMedicationPicker::coveredSearch(ACTIVE_INGREDIENT_BRANCH, $search);
    $uncovered = TelemedicineFarmadocMedicationPicker::uncoveredSearch(ACTIVE_INGREDIENT_BRANCH, $search);
    $prefix = 'fd:'.$inventoryId.':';

    expect(collect(array_keys($covered))->contains(fn (string $key): bool => str_starts_with($key, $prefix)))->toBeTrue()
        ->and(collect(array_keys($uncovered))->contains(fn (string $key): bool => str_starts_with($key, $prefix)))->toBeTrue();
})->with([
    'principio activo sin tilde' => ['losartan', 701],
    'principio activo + concentración del nombre' => ['losartan 50', 701],
    'nombre comercial' => ['cozaar', 701],
    'principio activo con tilde' => ['acetaminofén', 703],
]);

it('«acetaminofén» trae los dos productos: por nombre y por principio activo', function (): void {
    $results = TelemedicineFarmadocMedicationPicker::coveredSearch(ACTIVE_INGREDIENT_BRANCH, 'acetaminofén');

    expect(array_values(array_filter(array_keys($results), fn (string $key): bool => str_starts_with($key, 'fd:'))))->toHaveCount(2);
});

it('sin coincidencia sigue ofreciendo agregarlo a mano', function (): void {
    expect(TelemedicineFarmadocMedicationPicker::coveredSearch(ACTIVE_INGREDIENT_BRANCH, 'metformina'))
        ->toBe(['manual:METFORMINA' => '➕ Agregar «METFORMINA» (no está en el inventario)']);
});

it('inventario local: etiqueta y búsqueda con principio activo, igual que antes sin él', function (): void {
    expect(TelemedicineMedicationPicker::label('COZAAR', 4, 'losartán'))->toBe('COZAAR · LOSARTÁN · Existencia: 4')
        ->and(TelemedicineMedicationPicker::label('ACETAMINOFEN', 12))->toBe('ACETAMINOFEN · Existencia: 12')
        ->and(TelemedicineMedicationPicker::matchesSearch('losartan', 'COZAAR', 'LOSARTÁN'))->toBeTrue()
        ->and(TelemedicineMedicationPicker::matchesSearch('metformina', 'COZAAR', 'LOSARTÁN'))->toBeFalse();
});
