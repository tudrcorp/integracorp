<?php

declare(strict_types=1);

use App\Filament\Operations\Pages\PedidoMeneGrande;
use App\Models\FarmadocTransferOrder;
use App\Models\User;
use App\Services\Farmadoc\FarmadocBranchesClient;
use App\Services\Farmadoc\FarmadocMeneGrandeOrdersClient;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocManualOrderItems;
use App\Support\Farmadoc\FarmadocTransferOrderSubmitter;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(Tests\TestCase::class);

/*
 * Medicamentos no catalogados en el Pedido de Medicamentos (16/12/2026): el analista los escribe a mano
 * (nombre, principio activo y/o código) y viajan a Farmadoc como informativos, fuera del traslado.
 * Farmadoc se simula con Http::fake en una sucursal ficticia; las cachés se respaldan y se restauran.
 * Escribe pedidos: transacción revertida (CLAUDE.md §0.2).
 */
const FMI_BRANCH = 990301;

function fmiForgetCaches(): void
{
    FarmadocBranchesClient::forget();
    Cache::forget(FarmadocBranchesClient::STALE_CACHE_KEY);
    Cache::forget(FarmadocMeneGrandeOrdersClient::CATALOG_CACHE_KEY.'.'.FMI_BRANCH);
    Cache::forget(FarmadocMeneGrandeOrdersClient::CATALOG_CACHE_KEY.'.stale.'.FMI_BRANCH);
}

/**
 * Monta «Agregar medicamento manual», llena los campos y confirma (callAction con datos no llena la
 * modal en el runner de esta VPS).
 *
 * @param  array<string, mixed>  $data
 */
function fmiAddManual(mixed $page, array $data): mixed
{
    $page->mountAction('addManual');

    foreach ($data as $field => $value) {
        $page->set('mountedActions.0.data.'.$field, $value);
    }

    return $page->callMountedAction();
}

beforeEach(function (): void {
    DB::beginTransaction();
    Filament::setCurrentPanel('operations');
    config(['services.farmadoc.base_url' => 'https://farmadoc.test', 'services.farmadoc.mene_grande_token' => 'token-de-prueba', 'services.farmadoc.partner_company' => 'ALDO-QA', 'services.farmadoc.client_id' => 5036]);
    $this->cacheBackup = [
        FarmadocBranchesClient::CACHE_KEY => Cache::get(FarmadocBranchesClient::CACHE_KEY),
        FarmadocBranchesClient::STALE_CACHE_KEY => Cache::get(FarmadocBranchesClient::STALE_CACHE_KEY),
    ];
    fmiForgetCaches();
    session()->forget(['farmadoc.mene-grande.cart.'.FMI_BRANCH, 'farmadoc.mene-grande.manual.'.FMI_BRANCH, 'farmadoc.mene-grande.notes.'.FMI_BRANCH]);
    $this->sent = [];

    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake(function (Request $request) {
        $url = $request->url();

        if (str_contains($url, '/visible-branches')) {
            return Http::response(['origin' => ['id' => 69, 'name' => 'Farmadoc Las Delicias'], 'data' => [
                ['id' => FMI_BRANCH, 'name' => 'SUCURSAL QA MANUAL', 'inventory' => true, 'orders' => true],
            ]]);
        }

        if (str_contains($url, '/mene-grande/catalog')) {
            return Http::response(['origin' => ['name' => 'Farmadoc Las Delicias'], 'destination' => ['id' => FMI_BRANCH, 'name' => 'SUCURSAL QA MANUAL'], 'data' => [
                ['product_id' => 9001, 'name' => 'ACETAMINOFEN 500MG', 'code' => '759001', 'category' => 'Medicamentos', 'origin_available' => 10, 'destination_quantity' => 0],
            ]]);
        }

        if (str_contains($url, '/mene-grande/orders') && $request->method() === 'POST') {
            $this->sent[] = $request->data();

            return Http::response(['data' => [
                'order_number' => $request->data()['order_number'],
                'destination_branch_id' => FMI_BRANCH,
                'status' => FarmadocTransferOrder::STATUS_PENDING,
                'lines' => [],
            ]], 201);
        }

        return Http::response(['message' => 'no simulado'], 500);
    });

    $this->actingAs(User::factory()->make([
        'id' => (int) User::query()->orderBy('id')->value('id'),
        'name' => 'Analista Pedidos Pest',
        'email' => 'analista.pedidos.pest@tudrencasa.com',
        'status' => 'ACTIVO',
        'departament' => ['SUPERADMIN', 'OPERACIONES'],
    ]));
});

afterEach(function (): void {
    fmiForgetCaches();

    foreach ($this->cacheBackup as $key => $value) {
        $value !== null ? Cache::put($key, $value, now()->addMinutes(10)) : Cache::forget($key);
    }

    DB::rollBack();
});

it('una línea manual vale con cualquiera de los tres datos y limpia espacios', function (): void {
    expect(FarmadocManualOrderItems::line(['name' => '  Amoxicilina   500 ', 'quantity' => '3']))->toBe(['name' => 'Amoxicilina 500', 'active_ingredient' => null, 'code' => null, 'quantity' => 3])
        ->and(FarmadocManualOrderItems::line(['code' => 7591234, 'quantity' => 1]))->toBe(['name' => null, 'active_ingredient' => null, 'code' => '7591234', 'quantity' => 1])
        ->and(FarmadocManualOrderItems::line(['active_ingredient' => 'Losartán', 'quantity' => 10])['active_ingredient'])->toBe('Losartán')
        ->and(FarmadocManualOrderItems::line(['name' => ' ', 'code' => '', 'quantity' => 1]))->toBeNull()
        ->and(FarmadocManualOrderItems::line(['name' => 'X', 'quantity' => 0]))->toBeNull()
        ->and(FarmadocManualOrderItems::line(['name' => 'X', 'quantity' => '1.5']))->toBeNull()
        ->and(mb_strlen((string) FarmadocManualOrderItems::line(['name' => str_repeat('a', 400), 'quantity' => 1])['name']))->toBe(255)
        ->and(FarmadocManualOrderItems::label(['name' => 'Amoxicilina', 'active_ingredient' => 'Amoxicilina', 'code' => 'A1']))->toBe('Amoxicilina · P.A.: Amoxicilina · Cód.: A1')
        ->and(FarmadocManualOrderItems::title(['code' => 'A1']))->toBe('A1')
        ->and(FarmadocManualOrderItems::identity(['name' => 'AMOXICILINA ']))->toBe(FarmadocManualOrderItems::identity(['name' => 'amoxicilina']));
});

it('el pedido guarda las líneas manuales aparte y las envía a Farmadoc; vacío no se crea', function (): void {
    $user = auth()->user();
    $branch = ['id' => FMI_BRANCH, 'name' => 'SUCURSAL QA MANUAL'];
    $catalog = [9001 => ['product_id' => 9001, 'name' => 'ACETAMINOFEN 500MG', 'code' => '759001', 'origin_available' => 10.0, 'destination_quantity' => 0.0]];

    expect(fn () => FarmadocTransferOrderSubmitter::create([], $catalog, null, $user, $branch, []))
        ->toThrow(FarmadocException::class, 'al menos un producto')
        ->and(fn () => FarmadocTransferOrderSubmitter::create([9001 => 2], $catalog, null, $user, $branch, [['name' => ' ', 'quantity' => 1]]))
        ->toThrow(FarmadocException::class, 'no catalogados');

    $order = FarmadocTransferOrderSubmitter::create([9001 => 2], $catalog, 'Urgente', $user, $branch, [
        ['name' => 'Amoxicilina 500', 'quantity' => 3],
        ['code' => '7591234', 'quantity' => 1],
    ]);

    expect($order->items)->toHaveCount(1)
        ->and($order->items_count)->toBe(1)
        ->and((int) $order->units_count)->toBe(2)
        ->and($order->manual_items)->toBe([
            ['name' => 'Amoxicilina 500', 'active_ingredient' => null, 'code' => null, 'quantity' => 3],
            ['name' => null, 'active_ingredient' => null, 'code' => '7591234', 'quantity' => 1],
        ]);

    expect(FarmadocTransferOrderSubmitter::send($order, app(FarmadocMeneGrandeOrdersClient::class)))->toBeNull()
        ->and($this->sent[0]['items'])->toBe([['product_id' => 9001, 'quantity' => 2]])
        ->and($this->sent[0]['manual_items'])->toBe($order->manual_items)
        ->and($order->refresh()->status)->toBe(FarmadocTransferOrder::STATUS_PENDING);

    // La ficha del pedido muestra los no catalogados.
    $html = view('filament.operations.farmadoc-transfer-orders.manual-items', ['getRecord' => fn () => $order])->render();

    expect($html)->toContain('Amoxicilina 500', '7591234');

    // Un pedido sin manuales no manda la clave: igual que antes.
    $plain = FarmadocTransferOrderSubmitter::create([9001 => 1], $catalog, null, $user, $branch);
    FarmadocTransferOrderSubmitter::send($plain, app(FarmadocMeneGrandeOrdersClient::class));

    expect($plain->manual_items)->toBeNull()
        ->and($this->sent[1])->not->toHaveKey('manual_items');
});

it('en la página: agrega un medicamento manual, exige un dato, suma repetidos y lo envía con el pedido', function (): void {
    $page = Livewire::test(PedidoMeneGrande::class)
        ->assertSet('branch', (string) FMI_BRANCH)
        ->assertSee('Agregar medicamento manual');

    // Sin ninguno de los tres datos no se agrega.
    fmiAddManual($page, ['name' => '', 'active_ingredient' => '', 'code' => '', 'quantity' => 1])
        ->assertHasActionErrors(['name' => 'required_without_all'])
        ->assertSet('manualItems', []);

    $page->set('mountedActions', []);
    fmiAddManual($page, ['name' => 'Amoxicilina 500', 'active_ingredient' => 'Amoxicilina', 'code' => '', 'quantity' => 2])
        ->assertHasNoActionErrors();
    fmiAddManual($page, ['name' => 'amoxicilina 500 ', 'active_ingredient' => 'AMOXICILINA', 'code' => null, 'quantity' => 3])
        ->assertSee('MANUAL')
        ->assertSee('No catalogado: no va en el traslado')
        // Solo con manuales también se envía: Farmadoc los atiende aparte.
        ->assertSee('Solo no catalogados: Farmadoc no arma traslado');

    expect($page->get('manualItems'))->toHaveCount(1)
        ->and($page->get('manualItems')[0]['quantity'])->toBe(5)
        ->and(session('farmadoc.mene-grande.manual.'.FMI_BRANCH))->toHaveCount(1);

    $key = $page->get('manualItems')[0]['key'];
    $page->call('setManualQuantity', $key, '4')
        ->call('addToCart', 9001, 2)
        ->mountAction('send')
        ->assertMountedActionModalSee('Un producto no catalogado va')
        ->set('mountedActions.0.data.notes', 'Con un no catalogado')
        ->callMountedAction();

    $order = FarmadocTransferOrder::query()->latest('id')->firstOrFail();

    expect($order->manual_items)->toBe([['name' => 'Amoxicilina 500', 'active_ingredient' => 'Amoxicilina', 'code' => null, 'quantity' => 4]])
        ->and($this->sent[0]['manual_items'][0]['quantity'])->toBe(4)
        ->and($page->get('manualItems'))->toBe([])
        ->and(session('farmadoc.mene-grande.manual.'.FMI_BRANCH))->toBe([]);
});

it('quitar una línea manual o vaciar el pedido la saca del carrito', function (): void {
    $page = Livewire::test(PedidoMeneGrande::class);
    fmiAddManual($page, ['name' => null, 'active_ingredient' => null, 'code' => 'COD-1', 'quantity' => 1]);
    fmiAddManual($page, ['name' => 'Otro', 'quantity' => 1]);

    $page->call('removeManual', $page->get('manualItems')[0]['key']);

    expect($page->get('manualItems'))->toHaveCount(1)
        ->and($page->get('manualItems')[0]['name'])->toBe('Otro');

    $page->call('clearCart');

    expect($page->get('manualItems'))->toBe([]);
});

it('un pedido solo con no catalogados también se crea y se envía', function (): void {
    $order = FarmadocTransferOrderSubmitter::create([], [], null, auth()->user(), ['id' => FMI_BRANCH, 'name' => 'SUCURSAL QA MANUAL'], [['name' => 'Budecort gotas', 'quantity' => 2]]);

    expect(FarmadocTransferOrderSubmitter::send($order, app(FarmadocMeneGrandeOrdersClient::class)))->toBeNull()
        ->and($order->items)->toBe([])
        ->and($this->sent[0]['items'])->toBe([])
        ->and($this->sent[0]['manual_items'][0]['name'])->toBe('Budecort gotas');
});
