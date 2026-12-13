<?php

declare(strict_types=1);

use App\Models\FarmadocTransferOrder as Order;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocMeneGrandeCatalog as Catalog;
use App\Support\Farmadoc\FarmadocVisibleBranches as Branches;

/**
 * Pedido de Medicamentos (reposición por traslado desde Las Delicias a la sucursal elegida). No arranca la aplicación ni toca la base.
 */
function meneGrandeCatalogRows(): array
{
    return Catalog::normalize(['origin' => ['name' => 'Farmadoc Las Delicias'], 'destination' => ['id' => 72, 'name' => 'MENE GRANDE - MAPFRE TDG'], 'data' => [
        ['product_id' => 1, 'name' => 'Acetaminofén 500 mg', 'code' => '759', 'category' => 'Medicamentos', 'origin_available' => 10, 'destination_quantity' => 2, 'cost_price' => 3],
        ['product_id' => 2, 'name' => 'Ibuprofeno 400 mg', 'code' => '760', 'category' => 'Medicamentos', 'origin_available' => 0, 'destination_quantity' => 0, 'active_ingredients' => ['Ibuprofeno']],
        ['product_id' => 3, 'name' => "Gasas\u{0007}", 'category' => 'Insumos', 'origin_available' => '4.5', 'destination_quantity' => -3],
        ['product_id' => 3, 'name' => 'duplicado'],
        ['product_id' => '4', 'name' => 'id como texto'],
        'basura',
    ]]);
}

it('normaliza el catálogo: sin precios, sin duplicados ni ids inválidos, existencias nunca negativas', function (): void {
    $catalog = meneGrandeCatalogRows();
    $keys = array_unique(array_merge(...array_map(array_keys(...), $catalog['rows'])));

    expect($catalog['origin_name'])->toBe('Farmadoc Las Delicias')
        ->and($catalog['destination_id'])->toBe(72)
        ->and($catalog['rows'])->toHaveCount(3)
        ->and(array_filter($keys, fn (string $key): bool => (bool) preg_match('/cost|price/', $key)))->toBe([])
        ->and($catalog['rows'][2]['name'])->toBe('Gasas')
        ->and($catalog['rows'][2]['destination_quantity'])->toBe(0.0)
        ->and($catalog['rows'][2]['code'])->toBe('0003');
});

it('rechaza un catálogo con forma inesperada', function (mixed $payload): void {
    expect(fn () => Catalog::normalize($payload))->toThrow(FarmadocException::class);
})->with([
    'texto' => ['x'],
    'sin data' => [['origin' => []]],
    'data no es lista' => [['data' => ['a' => []]]],
]);

it('filtra por existencia, por pedido y por categoría, y busca por varias palabras', function (): void {
    $rows = meneGrandeCatalogRows()['rows'];

    expect(Catalog::paginate($rows, ['with_stock' => ['isActive' => true]], [], null, 1, 25, null, null)->total())->toBe(2)
        ->and(Catalog::paginate($rows, ['in_cart' => ['isActive' => true]], [2 => 5], null, 1, 25, null, null)->total())->toBe(1)
        ->and(Catalog::paginate($rows, ['category' => ['value' => 'Insumos']], [], null, 1, 25, null, null)->total())->toBe(1)
        ->and(Catalog::paginate($rows, null, [], 'ibuprofeno 400', 1, 25, null, null)->total())->toBe(1)
        ->and(Catalog::paginate($rows, null, [], 'ibuprofeno 500', 1, 25, null, null)->total())->toBe(0)
        ->and(Catalog::paginate($rows, null, [], null, 1, 25, 'origin_available', 'desc')->items()[0]['product_id'])->toBe(1)
        ->and(Catalog::paginate($rows, null, [], null, 50, 9999, null, null)->currentPage())->toBe(1);
});

it('solo acepta cantidades enteras dentro del rango', function (mixed $value, ?int $expected): void {
    expect(Catalog::quantity($value))->toBe($expected);
})->with([
    'entero' => [3, 3],
    'texto entero' => ['12', 12],
    'con espacios' => [' 7 ', 7],
    'cero' => [0, null],
    'negativo' => [-1, null],
    'decimal' => ['1.5', null],
    'sobre el máximo' => [Catalog::MAX_QUANTITY + 1, null],
    'texto' => ['abc', null],
    'nulo' => [null, null],
]);

it('los estados del pedido dicen qué falta y cuándo se puede validar', function (): void {
    $inProgress = (new Order)->forceFill(['status' => Order::STATUS_IN_PROGRESS, 'transfer_fingerprint' => str_repeat('a', 64)]);
    $noFingerprint = (new Order)->forceFill(['status' => Order::STATUS_IN_PROGRESS]);
    $pending = (new Order)->forceFill(['status' => Order::STATUS_PENDING]);
    $done = (new Order)->forceFill(['status' => Order::STATUS_COMPLETED]);

    expect($inProgress->canBeReviewed())->toBeTrue()
        ->and($noFingerprint->canBeReviewed())->toBeFalse()
        ->and($pending->canBeReviewed())->toBeFalse()
        ->and($pending->nextStep())->toContain('crear el traslado')
        ->and($done->isClosed())->toBeTrue()
        ->and(Order::statusLabel(Order::STATUS_DIFFERENCE))->toBe('Diferencia reportada')
        ->and(Order::remoteStatuses())->not->toContain(Order::STATUS_SENDING);
});

it('las piezas quedan conectadas: permiso, menú, botón en el inventario y tarea programada', function (): void {
    $root = dirname(__DIR__, 2);
    $registry = file_get_contents($root.'/app/Support/Filament/DepartmentNavigationPermissionRegistry.php');
    $resource = file_get_contents($root.'/app/Filament/Operations/Resources/FarmadocTransferOrders/FarmadocTransferOrderResource.php');
    $inventory = file_get_contents($root.'/app/Filament/Operations/Pages/InventarioMeneGrande.php');
    $orderPage = file_get_contents($root.'/app/Filament/Operations/Pages/PedidoMeneGrande.php');
    $view = file_get_contents($root.'/app/Filament/Operations/Resources/FarmadocTransferOrders/Pages/ViewFarmadocTransferOrder.php');
    $console = file_get_contents($root.'/routes/console.php');

    expect($registry)->toContain("FarmadocTransferOrderResource::class => ['pedidos-mene-grande']")
        ->and($resource)->toContain('$navigationGroup = OperationsPanelNavigationGroups::TDG_INVENTORY')
        ->and($resource)->toContain('use AuthorizesDepartmentNavigation;')
        ->and($inventory)->toContain('PedidoMeneGrande::getUrl()')
        ->and($orderPage)->toContain('#[Locked]')
        ->and($orderPage)->toContain('abort_unless(static::canAccess(), 403);')
        ->and($view)->toContain('$this->reviewedFingerprint')
        ->and($view)->toContain('#[Locked]')
        ->and($console)->toContain('new RefreshFarmadocTransferOrderStatuses');
});

it('las notas de entrega y de recibido: la vigente por tipo, búsqueda por número y pedidos viejos sin notas', function (): void {
    $order = (new Order)->forceFill(['status' => Order::STATUS_COMPLETED, 'documents' => [
        ['type' => 'entrega', 'number' => 'NE-000001', 'status' => 'anulado'],
        ['type' => 'entrega', 'number' => 'NE-000002', 'status' => 'vigente'],
        ['type' => 'recibido', 'number' => 'NR-000001', 'status' => 'vigente'],
    ]]);
    $old = (new Order)->forceFill(['status' => Order::STATUS_COMPLETED]);
    $inProgress = (new Order)->forceFill(['status' => Order::STATUS_IN_PROGRESS]);

    expect($order->activeDocument(Order::DOCUMENT_DELIVERY)['number'])->toBe('NE-000002')
        ->and($order->activeDocument(Order::DOCUMENT_RECEIPT)['number'])->toBe('NR-000001')
        ->and($order->documentByNumber('NE-000001')['status'])->toBe('anulado')
        ->and($order->documentByNumber('NR-999999'))->toBeNull()
        ->and($order->isMissingDocuments())->toBeFalse()
        ->and($old->isMissingDocuments())->toBeTrue()
        ->and($inProgress->isMissingDocuments())->toBeFalse();
});

function farmadocVisibleBranches(): array
{
    return Branches::normalize(['origin' => ['id' => 69, 'name' => 'Farmadoc Las Delicias'], 'data' => [
        ['id' => 72, 'name' => 'MENE GRANDE - MAPFRE TDG', 'city' => 'Mene Grande', 'inventory' => true, 'orders' => true],
        ['id' => 69, 'name' => 'Farmadoc Las Delicias', 'inventory' => true, 'orders' => false],
        ['id' => '70', 'name' => "San Bernardino\u{0007}", 'inventory' => true, 'orders' => 'true'],
        ['id' => 72, 'name' => 'duplicada', 'inventory' => true, 'orders' => true],
        ['id' => 0, 'name' => 'id inválido', 'inventory' => true, 'orders' => true],
        ['id' => 'x', 'name' => 'id texto', 'inventory' => true, 'orders' => true],
        ['id' => 71, 'name' => '   ', 'inventory' => true, 'orders' => true],
        'basura',
    ]]);
}

it('normaliza las sucursales visibles: sin duplicados ni ids o nombres inválidos, y permisos solo con true estricto', function (): void {
    $result = farmadocVisibleBranches();
    $branches = $result['branches'];

    expect($result['origin_name'])->toBe('Farmadoc Las Delicias')
        ->and(array_column($branches, 'id'))->toBe([72, 69, 70])
        ->and($branches[0]['name'])->toBe('MENE GRANDE - MAPFRE TDG')
        ->and($branches[2]['name'])->toBe('San Bernardino')
        ->and($branches[2]['orders'])->toBeFalse()
        ->and($branches[1]['orders'])->toBeFalse();
});

it('solo ofrece y acepta la sucursal si sirve para ese uso', function (): void {
    $branches = farmadocVisibleBranches()['branches'];

    expect(Branches::options($branches, Branches::PURPOSE_ORDERS))->toBe([72 => 'MENE GRANDE - MAPFRE TDG · Mene Grande'])
        ->and(array_keys(Branches::options($branches, Branches::PURPOSE_INVENTORY)))->toBe([72, 69, 70])
        ->and(Branches::find($branches, '72', Branches::PURPOSE_ORDERS)['id'])->toBe(72)
        ->and(Branches::find($branches, 69, Branches::PURPOSE_ORDERS))->toBeNull()
        ->and(Branches::find($branches, 69, Branches::PURPOSE_INVENTORY)['id'])->toBe(69)
        ->and(Branches::find($branches, 999, Branches::PURPOSE_INVENTORY))->toBeNull()
        ->and(Branches::find($branches, '72 OR 1=1', Branches::PURPOSE_ORDERS))->toBeNull()
        ->and(Branches::find($branches, '', Branches::PURPOSE_ORDERS))->toBeNull()
        ->and(Branches::find($branches, null, Branches::PURPOSE_ORDERS))->toBeNull()
        ->and(Branches::find($branches, -72, Branches::PURPOSE_ORDERS))->toBeNull();
});

it('rechaza una lista de sucursales con forma inesperada', function (mixed $payload): void {
    expect(fn () => Branches::normalize($payload))->toThrow(FarmadocException::class);
})->with([
    'texto' => ['x'],
    'sin data' => [['origin' => []]],
    'data no es lista' => [['data' => ['a' => []]]],
]);

it('la sucursal elegida viaja a Farmadoc, se valida antes de guardar y separa caché y carrito', function (): void {
    $root = dirname(__DIR__, 2);
    $orderPage = file_get_contents($root.'/app/Filament/Operations/Pages/PedidoMeneGrande.php');
    $client = file_get_contents($root.'/app/Services/Farmadoc/FarmadocMeneGrandeOrdersClient.php');
    $submitter = file_get_contents($root.'/app/Support/Farmadoc/FarmadocTransferOrderSubmitter.php');
    $sync = file_get_contents($root.'/app/Support/Farmadoc/FarmadocTransferOrderSync.php');
    $trait = file_get_contents($root.'/app/Filament/Concerns/SelectsFarmadocBranch.php');

    expect($orderPage)->toContain('use SelectsFarmadocBranch;')
        ->and($orderPage)->toContain('->find($this->branch, FarmadocVisibleBranches::PURPOSE_ORDERS, refresh: true)')
        ->and($orderPage)->toContain("\$this->catalog()['destination_id'] !== \$branch['id']")
        ->and($orderPage)->toContain("\$base.'.'.\$branchId")
        ->and($client)->toContain("'branch_id' => \$order->destination_branch_id")
        ->and($client)->toContain("['branch_id' => \$branchId]")
        ->and($client)->toContain("\$normalized['destination_id'] !== \$branchId")
        ->and($submitter)->toContain("'destination_branch_id' => \$branchId")
        ->and($sync)->toContain('Farmadoc reporta otra sucursal destino')
        ->and($trait)->toContain('FarmadocVisibleBranches::find(');
});

it('el pedido muestra su sucursal destino', function (): void {
    expect((new Order)->forceFill(['destination_branch_name' => 'Farmadoc San Bernardino'])->destinationLabel())->toBe('Farmadoc San Bernardino')
        ->and((new Order)->destinationLabel())->toBe('la sucursal destino');
});
