<?php

declare(strict_types=1);

use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocMeneGrandeInventory as Inventory;

/**
 * Inventario MENE GRANDE (Farmadoc → Operaciones). No arranca la aplicación ni toca la base.
 */
function meneGrandePayload(array $rows): array
{
    return ['branch' => ['id' => 72, 'name' => 'MENE GRANDE - MAPFRE TDG'], 'generated_at' => '2026-12-03T10:00:00-04:00', 'data' => $rows];
}

it('normaliza la respuesta y solo deja pasar los montos conocidos', function (): void {
    $result = Inventory::normalize(meneGrandePayload([
        ['inventory_id' => 1, 'name' => "Acetaminofén\u{0000}", 'code' => '759', 'quantity' => 10, 'cost_price' => 3.5, 'final_price_with_vat' => 9, 'vat_cost_amount' => 1, 'discount_percent' => 5, 'category' => 'Medicamentos'],
        ['inventory_id' => 1, 'name' => 'duplicado'],
        ['inventory_id' => 0, 'name' => 'id inválido'],
        'basura',
        ['inventory_id' => '2', 'name' => 'Ibuprofeno', 'quantity' => '2', 'reorder_point' => 5],
        ['inventory_id' => 3, 'name' => 'Agotado', 'quantity' => 0],
    ]));

    $keys = array_unique(array_merge(...array_map(array_keys(...), $result['rows'])));

    expect($result['branch_name'])->toBe('MENE GRANDE - MAPFRE TDG')
        ->and($result['branch_id'])->toBe(72)
        ->and($result['rows'])->toHaveCount(3)
        ->and(array_values(array_filter($keys, fn (string $key): bool => (bool) preg_match('/cost|price|vat|discount/', $key))))
        ->toBe(['sale_price', 'sale_price_with_vat', 'applies_vat', 'price_source', 'cost_price', 'cost_with_vat'])
        ->and($result['rows'][0]['cost_price'])->toBe(3.5)
        ->and($result['rows'][0]['sale_price_with_vat'])->toBeNull()
        ->and($result['rows'][0]['name'])->toBe('Acetaminofén')
        ->and($result['rows'][0]['stock_status'])->toBe(Inventory::STATUS_STABLE)
        ->and($result['rows'][1]['stock_status'])->toBe(Inventory::STATUS_LOW)
        ->and($result['rows'][2]['stock_status'])->toBe(Inventory::STATUS_OUT);
});

it('valida costo, precio y origen del precio', function (): void {
    $rows = Inventory::normalize(meneGrandePayload([
        ['inventory_id' => 1, 'name' => 'Normal', 'cost_price' => '4.8', 'cost_with_vat' => 5.568, 'sale_price' => 6.96, 'sale_price_with_vat' => 8.07, 'applies_vat' => true, 'price_source' => 'special'],
        ['inventory_id' => 2, 'name' => 'Roto', 'cost_price' => -1, 'sale_price' => 'abc', 'sale_price_with_vat' => 1e15, 'applies_vat' => 'si', 'price_source' => 'inventado'],
        ['inventory_id' => 3, 'name' => 'Directo', 'sale_price' => 2, 'price_source' => 'direct'],
        ['inventory_id' => 4, 'name' => 'Calculado', 'sale_price' => 0, 'applies_vat' => false, 'price_source' => 'calculated'],
    ]))['rows'];

    expect($rows[0])->toMatchArray(['cost_price' => 4.8, 'cost_with_vat' => 5.568, 'sale_price' => 6.96, 'sale_price_with_vat' => 8.07, 'applies_vat' => true, 'price_source' => 'special'])
        ->and($rows[1])->toMatchArray(['cost_price' => null, 'sale_price' => null, 'sale_price_with_vat' => null, 'applies_vat' => null, 'price_source' => null])
        ->and($rows[3]['sale_price'])->toBe(0.0)
        ->and(Inventory::priceSourceNote($rows[0]))->toBe('Precio especial de la sucursal')
        ->and(Inventory::priceSourceNote($rows[2]))->toBe('Precio directo del producto')
        ->and(Inventory::priceSourceNote($rows[3]))->toBeNull()
        ->and(Inventory::money(1234.5))->toBe('$ 1.234,50')
        ->and(Inventory::money(null))->toBe('—')
        ->and(Inventory::paginate($rows, null, null, 1, 25, 'sale_price', 'desc')->items()[0]['name'])->toBe('Normal')
        ->and(Inventory::paginate($rows, null, null, 1, 25, 'cost_price', 'desc', canSeeCosts: true)->items()[0]['name'])->toBe('Normal');
});

it('sin permiso de costos no se puede ordenar por costo (no se filtra el orden)', function (): void {
    $rows = Inventory::normalize(meneGrandePayload([
        ['inventory_id' => 1, 'name' => 'B barato', 'cost_price' => 1],
        ['inventory_id' => 2, 'name' => 'A caro', 'cost_price' => 99],
    ]))['rows'];

    expect(array_column(Inventory::paginate($rows, null, null, 1, 25, 'cost_price', 'asc')->items(), 'name'))->toBe(['A caro', 'B barato'])
        ->and(array_column(Inventory::paginate($rows, null, null, 1, 25, 'cost_with_vat', 'desc')->items(), 'name'))->toBe(['A caro', 'B barato'])
        ->and(array_column(Inventory::paginate($rows, null, null, 1, 25, 'cost_price', 'asc', canSeeCosts: true)->items(), 'name'))->toBe(['B barato', 'A caro']);
});

it('una copia guardada antes del cambio (sin montos) se sigue ordenando sin errores', function (): void {
    $old = [['inventory_id' => 1, 'name' => 'Viejo', 'quantity' => 1.0, 'search_text' => 'viejo', 'stock_status' => 'stable', 'category' => null, 'product_is_active' => true]];

    expect(Inventory::paginate($old, null, null, 1, 25, 'sale_price', 'desc')->total())->toBe(1);
});

it('rechaza respuestas con forma inesperada', function (mixed $payload): void {
    expect(fn () => Inventory::normalize($payload))->toThrow(FarmadocException::class);
})->with([
    'no es arreglo' => ['texto'],
    'sin data' => [['branch' => []]],
    'data no es lista' => [['data' => ['a' => ['inventory_id' => 1]]]],
]);

it('filtra, busca, ordena y pagina sin salirse de los límites', function (): void {
    $rows = Inventory::normalize(meneGrandePayload([
        ['inventory_id' => 1, 'name' => 'Bajo', 'quantity' => 1, 'reorder_point' => 3, 'category' => 'Medicamentos'],
        ['inventory_id' => 2, 'name' => 'Alto', 'quantity' => 50, 'category' => 'Insumos', 'product_is_active' => false],
        ['inventory_id' => 3, 'name' => 'Cero', 'quantity' => 0, 'category' => 'Medicamentos', 'storage_location' => 'Estante A'],
    ]))['rows'];

    expect(Inventory::paginate($rows, ['stock_status' => ['value' => 'low']], null, 1, 25)->total())->toBe(1)
        ->and(Inventory::paginate($rows, ['stock_status' => ['value' => 'inventado']], null, 1, 25)->total())->toBe(3)
        ->and(Inventory::paginate($rows, ['category' => ['value' => 'Medicamentos']], null, 1, 25)->total())->toBe(2)
        ->and(Inventory::paginate($rows, ['only_active' => ['isActive' => true]], null, 1, 25)->total())->toBe(2)
        ->and(Inventory::paginate($rows, null, 'estante a', 1, 25)->total())->toBe(1)
        ->and(Inventory::paginate($rows, null, null, 1, 25, 'quantity', 'desc')->items()[0]['name'])->toBe('Alto')
        ->and(Inventory::paginate($rows, null, null, 99, 10)->currentPage())->toBe(1)
        ->and(Inventory::paginate($rows, null, null, 1, 9999)->perPage())->toBe(25)
        ->and(Inventory::categoryOptions($rows))->toBe(['Insumos' => 'Insumos', 'Medicamentos' => 'Medicamentos'])
        ->and(Inventory::summary($rows))->toBe(['products' => 3, 'low' => 1, 'out' => 1, 'units' => 51.0]);
});

it('la página está en INVENTARIO TDG con permiso propio y el cliente protege el token', function (): void {
    $page = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Operations/Pages/InventarioMeneGrande.php');
    $client = file_get_contents(dirname(__DIR__, 2).'/app/Services/Farmadoc/FarmadocMeneGrandeInventoryClient.php');
    $registry = file_get_contents(dirname(__DIR__, 2).'/app/Support/Filament/DepartmentNavigationPermissionRegistry.php');
    $http = file_get_contents(dirname(__DIR__, 2).'/app/Services/Farmadoc/FarmadocMeneGrandeHttp.php');

    expect($page)->toContain('$navigationGroup = OperationsPanelNavigationGroups::TDG_INVENTORY')
        ->and($page)->toContain("\$navigationLabel = 'Inventario TDG'")
        ->and($page)->toContain('use SelectsFarmadocBranch;')
        ->and($client)->toContain("['branch_id' => \$branchId]")
        ->and($client)->toContain("(\$value['branch_id'] ?? null) !== \$branchId")
        ->and($page)->toContain('use AuthorizesDepartmentNavigation;')
        ->and($page)->toContain('abort_unless(static::canAccess(), 403);')
        ->and($page)->toContain('BusinessFilamentActionPermissionRegistry::VIEW_MENE_GRANDE_COSTS')
        ->and(substr_count($page, "->visible(fn (): bool => \$this->canSeeCosts())"))->toBe(2)
        ->and($page)->toContain('$this->canSeeCosts(),')
        ->and(file_get_contents(dirname(__DIR__, 2).'/app/Support/Filament/BusinessFilamentActionPermissionRegistry.php'))->toContain("VIEW_MENE_GRANDE_COSTS = 'ver-costos-mene-grande'")
        ->and($registry)->toContain("InventarioMeneGrande::class => ['inventario-mene-grande']")
        ->and($client)->toContain("FarmadocMeneGrandeHttp")
        ->and($http)->toContain("config('services.farmadoc.mene_grande_token')")
        ->and($http)->toContain('->withoutRedirecting()')
        ->and($http)->toContain('isSafeBaseUrl');
});
