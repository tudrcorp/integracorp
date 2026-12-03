<?php

declare(strict_types=1);

use App\Models\FarmadocTransferOrder as Order;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocMeneGrandeCatalog as Catalog;

/**
 * Pedidos MENE GRANDE (reposición por traslado desde Las Delicias). No arranca la aplicación ni toca la base.
 */
function meneGrandeCatalogRows(): array
{
    return Catalog::normalize(['origin' => ['name' => 'Farmadoc Las Delicias'], 'destination' => ['name' => 'MENE GRANDE - MAPFRE TDG'], 'data' => [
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
        ->and($resource)->toContain("\$navigationGroup = 'INVENTARIO DIAGNOMOVIL'")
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
