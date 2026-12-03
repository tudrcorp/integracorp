<?php

declare(strict_types=1);

use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocMeneGrandeInventory as Inventory;

/**
 * Inventario MENE GRANDE (Farmadoc → Operaciones). No arranca la aplicación ni toca la base.
 */
function meneGrandePayload(array $rows): array
{
    return ['branch' => ['name' => 'MENE GRANDE - MAPFRE TDG'], 'generated_at' => '2026-12-03T10:00:00-04:00', 'data' => $rows];
}

it('normaliza la respuesta y nunca deja pasar costos ni precios', function (): void {
    $result = Inventory::normalize(meneGrandePayload([
        ['inventory_id' => 1, 'name' => "Acetaminofén\u{0000}", 'code' => '759', 'quantity' => 10, 'cost_price' => 3.5, 'final_price_with_vat' => 9, 'category' => 'Medicamentos'],
        ['inventory_id' => 1, 'name' => 'duplicado'],
        ['inventory_id' => 0, 'name' => 'id inválido'],
        'basura',
        ['inventory_id' => '2', 'name' => 'Ibuprofeno', 'quantity' => '2', 'reorder_point' => 5],
        ['inventory_id' => 3, 'name' => 'Agotado', 'quantity' => 0],
    ]));

    $keys = array_unique(array_merge(...array_map(array_keys(...), $result['rows'])));

    expect($result['branch_name'])->toBe('MENE GRANDE - MAPFRE TDG')
        ->and($result['rows'])->toHaveCount(3)
        ->and(array_filter($keys, fn (string $key): bool => (bool) preg_match('/cost|price|vat|discount/', $key)))->toBe([])
        ->and($result['rows'][0]['name'])->toBe('Acetaminofén')
        ->and($result['rows'][0]['stock_status'])->toBe(Inventory::STATUS_STABLE)
        ->and($result['rows'][1]['stock_status'])->toBe(Inventory::STATUS_LOW)
        ->and($result['rows'][2]['stock_status'])->toBe(Inventory::STATUS_OUT);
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

it('la página está en INVENTARIO DIAGNOMOVIL con permiso propio y el cliente protege el token', function (): void {
    $page = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Operations/Pages/InventarioMeneGrande.php');
    $client = file_get_contents(dirname(__DIR__, 2).'/app/Services/Farmadoc/FarmadocMeneGrandeInventoryClient.php');
    $registry = file_get_contents(dirname(__DIR__, 2).'/app/Support/Filament/DepartmentNavigationPermissionRegistry.php');
    $http = file_get_contents(dirname(__DIR__, 2).'/app/Services/Farmadoc/FarmadocMeneGrandeHttp.php');

    expect($page)->toContain("\$navigationGroup = 'INVENTARIO DIAGNOMOVIL'")
        ->and($page)->toContain("\$navigationLabel = 'Inventario MENE GRANDE'")
        ->and($page)->toContain('use AuthorizesDepartmentNavigation;')
        ->and($page)->toContain('abort_unless(static::canAccess(), 403);')
        ->and($page)->not->toContain('cost')
        ->and($registry)->toContain("InventarioMeneGrande::class => ['inventario-mene-grande']")
        ->and($client)->toContain("FarmadocMeneGrandeHttp")
        ->and($http)->toContain("config('services.farmadoc.mene_grande_token')")
        ->and($http)->toContain('->withoutRedirecting()')
        ->and($http)->toContain('isSafeBaseUrl');
});
