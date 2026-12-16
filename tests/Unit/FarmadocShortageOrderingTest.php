<?php

declare(strict_types=1);

use App\Filament\Operations\Pages\PedidoMeneGrande;
use App\Filament\Operations\Resources\TelemedicineInventoryShortages\Pages\ListTelemedicineInventoryShortages;
use App\Models\FarmadocTransferOrder;
use App\Models\TelemedicineInventoryShortage;
use App\Models\TelemedicineInventoryShortageEvent;
use App\Models\User;
use App\Services\Farmadoc\FarmadocBranchesClient;
use App\Services\Farmadoc\FarmadocMeneGrandeOrdersClient;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocShortageOrdering;
use App\Support\Operations\InventoryShortageLogbook;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(Tests\TestCase::class);

/*
 * Fallas de inventario revisadas → Pedido de Medicamentos (16/12/2026), con bitácora de auditoría.
 * Farmadoc se simula con Http::fake en una sucursal ficticia; las cachés se respaldan y se restauran.
 * Escribe fallas y pedidos: transacción revertida (CLAUDE.md §0.2).
 */
const FSO_BRANCH = 990401;

function fsoForgetCaches(): void
{
    FarmadocBranchesClient::forget();
    Cache::forget(FarmadocBranchesClient::STALE_CACHE_KEY);
    Cache::forget(FarmadocMeneGrandeOrdersClient::CATALOG_CACHE_KEY.'.'.FSO_BRANCH);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function fsoShortage(array $attributes = []): TelemedicineInventoryShortage
{
    return TelemedicineInventoryShortage::query()->forceCreate([
        'medicine' => 'MEDICAMENTO PEST '.strtoupper(substr(md5(uniqid('', true)), 0, 6)),
        'reason' => TelemedicineInventoryShortage::REASON_NOT_IN_INVENTORY,
        'origin' => TelemedicineInventoryShortage::ORIGIN_PRESCRIPTION,
        'is_covered' => false,
        'requested_quantity' => 2,
        'warehouse' => 'SUCURSAL QA FALLAS',
        'farmadoc_branch_id' => FSO_BRANCH,
        'status' => TelemedicineInventoryShortage::STATUS_REVIEWED,
        'farmadoc_sync_status' => TelemedicineInventoryShortage::SYNC_NOT_APPLICABLE,
        'created_by' => 'PEST',
        ...$attributes,
    ]);
}

function fsoPendingOrder(array $attributes = []): FarmadocTransferOrder
{
    return FarmadocTransferOrder::query()->forceCreate([
        'order_number' => 'MG-261216-QA'.strtoupper(substr(md5(uniqid('', true)), 0, 4)),
        'status' => FarmadocTransferOrder::STATUS_PENDING,
        'items' => [['product_id' => 9001, 'name' => 'ACETAMINOFEN 500MG', 'code' => '759001', 'quantity' => 1, 'origin_available' => 10.0, 'destination_quantity' => 0.0, 'without_stock' => false]],
        'items_count' => 1,
        'units_count' => 1,
        'items_without_stock' => 0,
        'destination_branch_id' => FSO_BRANCH,
        'destination_branch_name' => 'SUCURSAL QA FALLAS',
        'created_by_user_id' => auth()->id(),
        'created_by_name' => 'Analista QA',
        ...$attributes,
    ]);
}

beforeEach(function (): void {
    DB::beginTransaction();
    Queue::fake();
    Filament::setCurrentPanel('operations');
    config(['services.farmadoc.base_url' => 'https://farmadoc.test', 'services.farmadoc.mene_grande_token' => 'token-de-prueba', 'services.farmadoc.partner_company' => 'ALDO-QA', 'services.farmadoc.client_id' => 5036]);
    $this->cacheBackup = [
        FarmadocBranchesClient::CACHE_KEY => Cache::get(FarmadocBranchesClient::CACHE_KEY),
        FarmadocBranchesClient::STALE_CACHE_KEY => Cache::get(FarmadocBranchesClient::STALE_CACHE_KEY),
    ];
    fsoForgetCaches();
    session()->forget(['farmadoc.mene-grande.cart.'.FSO_BRANCH, 'farmadoc.mene-grande.manual.'.FSO_BRANCH, FarmadocShortageOrdering::SESSION_KEY.'.'.FSO_BRANCH]);
    $this->sent = [];
    $this->appendStatus = 200;

    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake(function (Request $request) {
        $url = $request->url();

        if (str_contains($url, '/visible-branches')) {
            return Http::response(['origin' => ['id' => 69, 'name' => 'Farmadoc Las Delicias'], 'data' => [
                ['id' => FSO_BRANCH, 'name' => 'SUCURSAL QA FALLAS', 'inventory' => true, 'orders' => true],
            ]]);
        }

        if (str_contains($url, '/mene-grande/catalog')) {
            return Http::response(['origin' => ['name' => 'Farmadoc Las Delicias'], 'destination' => ['id' => FSO_BRANCH, 'name' => 'SUCURSAL QA FALLAS'], 'data' => [
                ['product_id' => 9001, 'name' => 'ACETAMINOFEN 500MG', 'code' => '759001', 'category' => 'Medicamentos', 'origin_available' => 10, 'destination_quantity' => 0],
            ]]);
        }

        if (preg_match('#/mene-grande/orders/(MG-[A-Z0-9-]+)/items$#', $url, $match) === 1) {
            $this->sent[] = ['append' => $match[1], ...$request->data()];
            $data = ['order_number' => $match[1], 'destination_branch_id' => FSO_BRANCH, 'status' => FarmadocTransferOrder::STATUS_PENDING, 'lines' => []];

            return $this->appendStatus === 200
                ? Http::response(['data' => $data])
                : Http::response(['message' => 'Farmadoc ya creó el traslado de este pedido: ya no se le pueden agregar productos. Cree un pedido nuevo.', 'data' => [...$data, 'transfer' => ['code' => 'TR-QA-1', 'status_label' => 'Pendiente']]], $this->appendStatus);
        }

        if (str_ends_with($url, '/mene-grande/orders') && $request->method() === 'POST') {
            $this->sent[] = ['create' => true, ...$request->data()];

            return Http::response(['data' => ['order_number' => $request->data()['order_number'], 'destination_branch_id' => FSO_BRANCH, 'status' => FarmadocTransferOrder::STATUS_PENDING, 'lines' => []]], 201);
        }

        return Http::response(['message' => 'no simulado'], 500);
    });

    $this->actingAs(User::factory()->make([
        'id' => (int) User::query()->orderBy('id')->value('id'),
        'name' => 'Analista Fallas Pest',
        'email' => 'analista.fallas.pest@tudrencasa.com',
        'status' => 'ACTIVO',
        'departament' => ['SUPERADMIN', 'OPERACIONES'],
    ]));
});

afterEach(function (): void {
    fsoForgetCaches();

    foreach ($this->cacheBackup as $key => $value) {
        $value !== null ? Cache::put($key, $value, now()->addMinutes(10)) : Cache::forget($key);
    }

    DB::rollBack();
});

it('marcar como revisada deja el evento en la bitácora de la falla', function (): void {
    $shortage = fsoShortage(['status' => TelemedicineInventoryShortage::STATUS_PENDING]);

    Livewire::test(ListTelemedicineInventoryShortages::class)
        ->mountAction(TestAction::make('mark_inventory_shortage_reviewed')->table($shortage))
        ->set('mountedActions.0.data.notes', 'Se pidió a compras')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $event = TelemedicineInventoryShortageEvent::query()->where('telemedicine_inventory_shortage_id', $shortage->id)->sole();

    expect($shortage->refresh()->status)->toBe(TelemedicineInventoryShortage::STATUS_REVIEWED)
        ->and($event->event)->toBe(InventoryShortageLogbook::EVENT_REVIEWED)
        ->and($event->description)->toContain('Analista Fallas Pest', 'Se pidió a compras')
        ->and($event->user_name)->toBe('Analista Fallas Pest')
        ->and(fn () => $event->update(['description' => 'cambiada']))->toThrow(LogicException::class)
        ->and(fn () => $event->delete())->toThrow(LogicException::class);

    // La ficha muestra la bitácora.
    Livewire::test(ListTelemedicineInventoryShortages::class)
        ->filterTable('status', null)
        ->mountAction(TestAction::make('view')->table($shortage))
        ->assertMountedActionModalSee('Bitácora')
        ->assertMountedActionModalSee('Marcada como revisada')
        ->assertMountedActionModalSee('Se pidió a compras');
});

it('agrega fallas a un pedido pendiente: producto y no catalogado, sin duplicar, con bitácora', function (): void {
    $order = fsoPendingOrder();
    $withProduct = fsoShortage(['farmadoc_product_id' => 9001, 'medicine' => 'ACETAMINOFEN 500MG']);
    $manual = fsoShortage(['medicine' => 'BUDECORT GOTAS']);
    $pending = fsoShortage(['status' => TelemedicineInventoryShortage::STATUS_PENDING]);
    $user = auth()->user();

    $eligible = FarmadocShortageOrdering::eligible([$withProduct, $manual, $pending]);

    expect($eligible->pluck('id')->all())->toBe([$withProduct->id, $manual->id])
        ->and(FarmadocShortageOrdering::pendingOrderOptions(FSO_BRANCH))->toHaveKey($order->id);

    $result = FarmadocShortageOrdering::appendToOrder($order, $eligible, [$withProduct->id => 3, $manual->id => 4], $user, app(FarmadocMeneGrandeOrdersClient::class));
    $order->refresh();

    expect($result['added'])->toBe(2)
        ->and($this->sent[0]['append'])->toBe($order->order_number)
        ->and($this->sent[0]['items'])->toBe([['product_id' => 9001, 'quantity' => 3]])
        ->and($this->sent[0]['manual_items'])->toBe([['name' => 'BUDECORT GOTAS', 'active_ingredient' => null, 'code' => null, 'quantity' => 4]])
        ->and($this->sent[0]['reference'])->toStartWith('SH-')
        // El producto que ya estaba suma; el no catalogado se agrega.
        ->and($order->items[0]['quantity'])->toBe(4)
        ->and($order->manual_items)->toBe([['name' => 'BUDECORT GOTAS', 'active_ingredient' => null, 'code' => null, 'quantity' => 4]])
        ->and((int) $order->units_count)->toBe(8)
        ->and($withProduct->refresh()->farmadoc_transfer_order_id)->toBe($order->id)
        ->and($manual->refresh()->added_to_order_by)->toBe('Analista Fallas Pest')
        ->and(TelemedicineInventoryShortageEvent::query()->where('telemedicine_inventory_shortage_id', $manual->id)->value('description'))
        ->toContain('Agregada al pedido '.$order->order_number, 'BUDECORT GOTAS', '× 4');

    // Ya ligadas: no se vuelven a ofrecer ni a enviar.
    expect(FarmadocShortageOrdering::eligible([$withProduct->refresh(), $manual->refresh()]))->toHaveCount(0)
        ->and(fn () => FarmadocShortageOrdering::appendToOrder($order, collect([$manual]), [], $user, app(FarmadocMeneGrandeOrdersClient::class)))
        ->toThrow(FarmadocException::class, 'ya están en un pedido');
});

it('si Farmadoc ya creó el traslado no liga nada y actualiza el pedido', function (): void {
    $order = fsoPendingOrder();
    $shortage = fsoShortage();
    $this->appendStatus = 409;

    expect(fn () => FarmadocShortageOrdering::appendToOrder($order, collect([$shortage]), [], auth()->user(), app(FarmadocMeneGrandeOrdersClient::class)))
        ->toThrow(FarmadocException::class, 'ya creó el traslado');

    expect($shortage->refresh()->farmadoc_transfer_order_id)->toBeNull()
        ->and(TelemedicineInventoryShortageEvent::query()->where('telemedicine_inventory_shortage_id', $shortage->id)->exists())->toBeFalse()
        ->and($order->refresh()->transfer_code)->toBe('TR-QA-1')
        ->and(FarmadocShortageOrdering::pendingOrderOptions(FSO_BRANCH))->not->toHaveKey($order->id);
});

it('no mezcla sucursales en un pedido', function (): void {
    $a = fsoShortage();
    $b = fsoShortage(['farmadoc_branch_id' => FSO_BRANCH + 1]);
    $noBranch = fsoShortage(['farmadoc_branch_id' => null]);

    expect(fn () => FarmadocShortageOrdering::branchFor(collect([$a, $b])))->toThrow(FarmadocException::class, 'sucursales distintas')
        ->and(FarmadocShortageOrdering::branchFor(collect([$a, $noBranch])))->toBe(FSO_BRANCH)
        ->and(FarmadocShortageOrdering::branchFor(collect([$noBranch]), 72))->toBe(72)
        ->and(FarmadocShortageOrdering::hasMixedBranches(collect([$a, $b])))->toBeTrue();
});

it('carga fallas a un pedido nuevo: quitar una la deja libre y al enviar quedan ligadas las demás', function (): void {
    $withProduct = fsoShortage(['farmadoc_product_id' => 9001, 'medicine' => 'ACETAMINOFEN 500MG']);
    $manualA = fsoShortage(['medicine' => 'BUDECORT GOTAS']);
    $manualB = fsoShortage(['medicine' => 'YONALAT JARABE']);

    expect(FarmadocShortageOrdering::loadIntoCart(FSO_BRANCH, collect([$withProduct, $manualA, $manualB]), [$manualA->id => 5], auth()->user()))->toBe(3);

    $page = Livewire::test(PedidoMeneGrande::class, ['branch' => (string) FSO_BRANCH])
        ->assertSee('3 fallas de inventario están en este pedido');

    expect($page->get('cart'))->toBe([9001 => 2])
        ->and(collect($page->get('manualItems'))->pluck('quantity', 'name')->all())->toBe(['BUDECORT GOTAS' => 5, 'YONALAT JARABE' => 2]);

    // Quita YONALAT: la falla queda libre y lo dice su bitácora.
    $yonalat = collect($page->get('manualItems'))->firstWhere('name', 'YONALAT JARABE');
    $page->call('removeManual', $yonalat['key'])
        ->mountAction('send')
        ->callMountedAction();

    $order = FarmadocTransferOrder::query()->latest('id')->firstOrFail();

    expect($withProduct->refresh()->farmadoc_transfer_order_id)->toBe($order->id)
        ->and($manualA->refresh()->farmadoc_transfer_order_id)->toBe($order->id)
        ->and($manualB->refresh()->farmadoc_transfer_order_id)->toBeNull()
        ->and(TelemedicineInventoryShortageEvent::query()->where('telemedicine_inventory_shortage_id', $manualB->id)->pluck('event')->all())
        ->toBe([InventoryShortageLogbook::EVENT_LOADED_TO_NEW_ORDER, InventoryShortageLogbook::EVENT_REMOVED_FROM_NEW_ORDER])
        ->and(TelemedicineInventoryShortageEvent::query()->where('telemedicine_inventory_shortage_id', $manualA->id)->orderBy('id')->pluck('event')->all())
        ->toBe([InventoryShortageLogbook::EVENT_LOADED_TO_NEW_ORDER, InventoryShortageLogbook::EVENT_SENT_IN_NEW_ORDER])
        ->and(session(FarmadocShortageOrdering::SESSION_KEY.'.'.FSO_BRANCH))->toBeNull();
});

it('acción masiva en la tabla: agrega las revisadas a un pedido pendiente y omite las pendientes', function (): void {
    $order = fsoPendingOrder();
    $a = fsoShortage(['medicine' => 'BUDECORT GOTAS']);
    $b = fsoShortage(['medicine' => 'DICLOFENAC 50MG']);
    $pending = fsoShortage(['status' => TelemedicineInventoryShortage::STATUS_PENDING]);

    $page = Livewire::test(ListTelemedicineInventoryShortages::class)
        ->filterTable('status', null)
        ->selectTableRecords([$a->id, $b->id, $pending->id])
        ->mountAction(TestAction::make('add_inventory_shortages_to_order')->table()->bulk())
        ->assertMountedActionModalSee('Se omiten 1 que no están revisadas o ya están en un pedido.')
        ->assertSet('mountedActions.0.data.destination', 'existing')
        ->assertSet('mountedActions.0.data.order_id', $order->id);

    $lines = $page->get('mountedActions.0.data.lines');
    $budecortKey = collect($lines)->search(fn (array $line): bool => (int) $line['shortage_id'] === $a->id);

    $page->set('mountedActions.0.data.lines.'.$budecortKey.'.quantity', 7)
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified();

    expect($a->refresh()->farmadoc_transfer_order_id)->toBe($order->id)
        ->and($b->refresh()->farmadoc_transfer_order_id)->toBe($order->id)
        ->and($pending->refresh()->farmadoc_transfer_order_id)->toBeNull()
        ->and(collect($this->sent[0]['manual_items'])->pluck('quantity', 'name')->all())->toBe(['BUDECORT GOTAS' => 7, 'DICLOFENAC 50MG' => 2]);
});
