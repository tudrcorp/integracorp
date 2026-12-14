<?php

use App\Models\FarmadocInventoryAdjustment;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentProducts;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentReason;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentSubmitter;
use App\Support\Farmadoc\FarmadocVisibleBranches;

it('separa los motivos de Farmadoc por aumento y disminución, sin la anulación de compra', function (): void {
    $increase = FarmadocInventoryAdjustmentReason::options(FarmadocInventoryAdjustment::DIRECTION_INCREASE);
    $decrease = FarmadocInventoryAdjustmentReason::options(FarmadocInventoryAdjustment::DIRECTION_DECREASE);

    expect(array_keys($increase))->toBe(['sobrante_plus', 'bonificaciones_plus', 'cargo_inventario_plus', 'error_en_carga_plus'])
        ->and(array_keys($decrease))->toBe(['faltante_minus', 'vencido_minus', 'uso_interno_minus', 'uso_corporativo_minus', 'error_en_carga_minus'])
        ->and(FarmadocInventoryAdjustmentReason::direction('purchase_annulment'))->toBeNull()
        ->and(FarmadocInventoryAdjustmentReason::direction(null))->toBeNull()
        ->and(FarmadocInventoryAdjustmentReason::label('vencido_minus'))->toBe('Vencido (−)')
        ->and(FarmadocInventoryAdjustmentReason::label('sobrante_plus'))->toBe('Sobrante (+)');
});

it('lee de Farmadoc qué sucursales aceptan ajustes', function (): void {
    $branches = FarmadocVisibleBranches::normalize(['data' => [
        ['id' => 72, 'name' => 'A', 'inventory' => true, 'adjustments' => true],
        ['id' => 73, 'name' => 'B', 'inventory' => true, 'adjustments' => false],
        ['id' => 74, 'name' => 'C', 'inventory' => true],
    ]])['branches'];

    expect(FarmadocVisibleBranches::options($branches, FarmadocVisibleBranches::PURPOSE_ADJUSTMENTS))->toBe([72 => 'A'])
        ->and(FarmadocVisibleBranches::find($branches, 73, FarmadocVisibleBranches::PURPOSE_ADJUSTMENTS))->toBeNull();
});

it('busca entre todos los productos de la sucursal, también los que están en cero', function (): void {
    $index = FarmadocInventoryAdjustmentProducts::index([
        ['product_id' => 1, 'name' => 'Acetaminofen 500', 'code' => '759', 'quantity' => 0.0],
        ['product_id' => 2, 'name' => 'Ibuprofeno 400', 'code' => null, 'quantity' => 12.0],
        ['product_id' => 1, 'name' => 'Duplicado', 'quantity' => 5.0],
    ]);

    expect(array_keys($index))->toBe([1, 2])
        ->and(FarmadocInventoryAdjustmentProducts::search($index, 'aceta'))->toBe([1 => 'Acetaminofen 500 · 759 · existencia 0'])
        ->and(FarmadocInventoryAdjustmentProducts::search($index, '759'))->toHaveKey(1);
});

it('pide el costo solo cuando Farmadoc no tiene costo del producto', function (): void {
    expect(FarmadocInventoryAdjustmentSubmitter::needsCost(['cost_price' => 0.0]))->toBeTrue()
        ->and(FarmadocInventoryAdjustmentSubmitter::needsCost(['cost_price' => null]))->toBeTrue()
        ->and(FarmadocInventoryAdjustmentSubmitter::needsCost(['cost_price' => 0.86]))->toBeFalse()
        ->and(FarmadocInventoryAdjustmentSubmitter::needsCost(null))->toBeFalse();
});

it('registra Ajustes de Inventario en INVENTARIO TDG con permiso propio, sin editar ni borrar', function (): void {
    $root = dirname(__DIR__, 2);
    $registry = file_get_contents($root.'/app/Support/Filament/DepartmentNavigationPermissionRegistry.php');
    $resource = file_get_contents($root.'/app/Filament/Operations/Resources/FarmadocInventoryAdjustments/FarmadocInventoryAdjustmentResource.php');
    $list = file_get_contents($root.'/app/Filament/Operations/Resources/FarmadocInventoryAdjustments/Pages/ListFarmadocInventoryAdjustments.php');
    $submitter = file_get_contents($root.'/app/Support/Farmadoc/FarmadocInventoryAdjustmentSubmitter.php');
    $migration = file_get_contents($root.'/database/migrations/2026_12_13_120000_create_farmadoc_inventory_adjustments_table.php');

    expect($registry)->toContain("FarmadocInventoryAdjustmentResource::class => ['ajustes-inventario-tdg']")
        ->and($resource)->toContain('$navigationGroup = OperationsPanelNavigationGroups::TDG_INVENTORY')
        ->and($resource)->toContain("\$navigationLabel = 'Ajustes de Inventario'")
        ->and($resource)->toContain('public static function canEdit(Model $record): bool')
        ->and($list)->toContain('abort_unless(FarmadocInventoryAdjustmentResource::canAccess(), 403);')
        ->and($list)->toContain('FarmadocVisibleBranches::PURPOSE_ADJUSTMENTS')
        ->and($list)->toContain("->label('Explicación del ajuste')")
        ->and($submitter)->toContain("Cache::lock('farmadoc-inventory-adjustment-send:'")
        ->and($submitter)->toContain('in_array($exception->getCode(), [403, 409, 422], true)')
        ->and($migration)->toContain("private const PERMISSION_SLUG = 'ajustes-inventario-tdg';")
        ->and($migration)->toContain("->unique('fia_adjustment_number_unique')");
});

it('la modal de ajuste responde sin esperar a Farmadoc y busca sin el segundo de espera', function (): void {
    $page = file_get_contents(__DIR__.'/../../app/Filament/Operations/Resources/FarmadocInventoryAdjustments/Pages/ListFarmadocInventoryAdjustments.php');

    expect($page)
        ->toContain('->searchDebounce(250)')
        // Al llenar: copia guardada y lista de sucursales sin esperar la red.
        ->toContain('$fresh ? $client->snapshot($branch[\'id\']) : $client->snapshotForDisplay($branch[\'id\'])')
        ->toContain("->listForDisplay()['branches']")
        // Al aplicar: la existencia y las sucursales vigentes.
        ->toContain('$inventory = $this->inventory($branch[\'id\'], fresh: true);')
        ->toContain('FarmadocVisibleBranches::find($this->branches(fresh: true),');
});
