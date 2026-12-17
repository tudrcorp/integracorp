<?php

declare(strict_types=1);

use App\Console\Commands\FarmadocZeroBranchInventoryCommand;
use App\Models\FarmadocInventoryAdjustment;
use App\Models\User;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(Tests\TestCase::class);

/*
 * Puesta en cero de una sucursal TDG (17/12/2026). Farmadoc se simula con estado: el inventario baja
 * de verdad con cada ajuste aplicado. Escribe ajustes en la base: transacción revertida.
 */
beforeEach(function (): void {
    DB::beginTransaction();
    Cache::setDefaultDriver('array');
    Cache::store('array')->flush();
    Storage::fake('local');
    Http::swap(new HttpFactory(app('events')));
    config([
        'services.farmadoc.base_url' => 'https://farmadoc.example.test',
        'services.farmadoc.mene_grande_token' => 'token-de-prueba',
    ]);

    $this->user = User::query()->where('email', 'like', '%@tudrencasa.com')->where('status', 'ACTIVO')->firstOrFail();
    $this->branch = 990;
    $this->farmadoc = (object) ['rows' => [], 'posts' => [], 'reject' => null];

    $farmadoc = $this->farmadoc;
    $branch = $this->branch;

    Http::fake(function (Request $request) use ($farmadoc, $branch) {
        $url = $request->url();

        if (str_contains($url, '/api/external/visible-branches')) {
            return Http::response(['origin' => ['name' => 'Prueba'], 'data' => [
                ['id' => $branch, 'name' => 'SUCURSAL QA', 'inventory' => true, 'adjustments' => true],
            ]]);
        }

        if (str_contains($url, '/api/external/inventory/mene-grande')) {
            return Http::response(['branch' => ['id' => $branch, 'name' => 'SUCURSAL QA'], 'data' => array_values($farmadoc->rows)]);
        }

        if (str_contains($url, '/api/external/inventory-adjustments') && $request->method() === 'POST') {
            $data = $request->data();
            $farmadoc->posts[] = $data;

            if ($farmadoc->reject !== null && count($farmadoc->posts) === $farmadoc->reject) {
                return Http::response(['message' => 'Existencia insuficiente.'], 422);
            }

            $sign = str_ends_with((string) $data['reason'], '_minus') ? -1 : 1;
            $lines = [];

            foreach ($data['items'] as $item) {
                $before = $farmadoc->rows[$item['product_id']]['quantity'];
                $farmadoc->rows[$item['product_id']]['quantity'] = $before + $sign * $item['quantity'];
                $farmadoc->rows[$item['product_id']]['available_quantity'] = $farmadoc->rows[$item['product_id']]['quantity'];
                $lines[] = ['product_id' => $item['product_id'], 'quantity_delta' => $sign * $item['quantity'], 'quantity_before' => $before, 'quantity_after' => $before + $sign * $item['quantity']];
            }

            return Http::response(['data' => ['reference' => $data['reference'], 'branch_id' => $branch, 'lines' => $lines]]);
        }

        return Http::response(null, 404);
    });

    $this->stock = function (int $positives, array $extra = []) use ($farmadoc): void {
        $farmadoc->rows = [];

        for ($i = 1; $i <= $positives; $i++) {
            $farmadoc->rows[1000 + $i] = ['inventory_id' => $i, 'product_id' => 1000 + $i, 'code' => '759'.str_pad((string) $i, 10, '0', STR_PAD_LEFT), 'name' => 'PRODUCTO QA '.$i,
                'quantity' => ($i % 7) + 1, 'available_quantity' => ($i % 7) + 1, 'reserved_quantity' => 0, 'cost_price' => 1.25, 'allow_negative_stock' => false];
        }

        foreach ($extra as $row) {
            $farmadoc->rows[$row['product_id']] = [...['inventory_id' => $row['product_id'], 'code' => 'X'.$row['product_id'], 'reserved_quantity' => 0, 'cost_price' => 1, 'allow_negative_stock' => false], ...$row];
        }
    };
});

afterEach(fn () => DB::rollBack());

it('clasifica: baja los positivos, sube los negativos y frena decimales, reservas y negativos sin costo', function (): void {
    $plan = FarmadocZeroBranchInventoryCommand::plan([
        ['product_id' => 1, 'name' => 'A', 'quantity' => 5],
        ['product_id' => 2, 'name' => 'B', 'quantity' => -3, 'cost_price' => 2],
        ['product_id' => 3, 'name' => 'C', 'quantity' => 0],
    ]);

    expect($plan['decrease'])->toBe([['product_id' => 1, 'quantity' => 5]])
        ->and($plan['increase'])->toBe([['product_id' => 2, 'quantity' => 3]])
        ->and($plan['zero'])->toBe(1)
        ->and($plan['issues'])->toBe([]);

    $blocked = FarmadocZeroBranchInventoryCommand::plan([
        ['product_id' => 4, 'name' => 'DECIMAL', 'quantity' => 2.5],
        ['product_id' => 5, 'name' => 'RESERVADO', 'quantity' => 4, 'reserved_quantity' => 1],
        ['product_id' => 6, 'name' => 'NEGATIVO SIN COSTO', 'quantity' => -1, 'cost_price' => 0],
        ['product_id' => 4, 'name' => 'DECIMAL', 'quantity' => 2.5],
    ]);

    expect($blocked['decrease'])->toBe([])
        ->and(implode(' | ', $blocked['issues']))->toContain('decimales', 'reservadas', 'sin costo', 'dos veces');
});

it('sin --apply solo simula y deja el respaldo, sin enviar nada', function (): void {
    ($this->stock)(3);

    $this->artisan('farmadoc:zero-branch-inventory', ['--branch' => $this->branch])
        ->expectsOutputToContain('Simulación')
        ->assertSuccessful();

    $files = Storage::disk('local')->files('farmadoc/respaldos-inventario');

    expect($this->farmadoc->posts)->toBe([])
        ->and(FarmadocInventoryAdjustment::query()->where('branch_id', $this->branch)->exists())->toBeFalse()
        ->and($files)->toHaveCount(1)
        ->and(Storage::disk('local')->get($files[0]))->toContain('codigo;cantidad;descripcion;costo_unitario', 'PRODUCTO QA 1');
});

it('con --apply pone todo en cero en lotes de 200, sube los negativos y lo verifica', function (): void {
    ($this->stock)(205, [['product_id' => 9001, 'name' => 'NEGATIVO QA', 'quantity' => -2, 'available_quantity' => -2]]);
    $units = collect($this->farmadoc->rows)->where('quantity', '>', 0)->sum('quantity');

    $this->artisan('farmadoc:zero-branch-inventory', ['--branch' => $this->branch, '--apply' => true, '--user' => $this->user->email, '--notes' => 'Puesta en cero para reconteo QA'])
        ->expectsConfirmation('¿Poner en cero 206 productos ('.$units.' unidades a bajar) de SUCURSAL QA? Farmadoc lo aplica de inmediato.', 'yes')
        ->expectsOutputToContain('Verificado: todo el inventario de SUCURSAL QA está en cero.')
        ->assertSuccessful();

    $adjustments = FarmadocInventoryAdjustment::query()->where('branch_id', $this->branch)->orderBy('id')->get();

    expect(collect($this->farmadoc->rows)->every(fn (array $row): bool => $row['quantity'] === 0))->toBeTrue()
        ->and($adjustments)->toHaveCount(3)
        ->and($adjustments->pluck('items_count')->all())->toBe([200, 5, 1])
        ->and($adjustments->pluck('reason')->all())->toBe(['error_en_carga_minus', 'error_en_carga_minus', 'error_en_carga_plus'])
        ->and($adjustments->pluck('status')->unique()->all())->toBe([FarmadocInventoryAdjustment::STATUS_APPLIED])
        ->and((int) $adjustments->take(2)->sum('units_count'))->toBe((int) $units)
        ->and($adjustments->first()->notes)->toContain('Puesta en cero para reconteo QA', 'lote 1')
        ->and($adjustments->first()->created_by_user_id)->toBe($this->user->id);

    // Repetirlo no hace nada más.
    $this->artisan('farmadoc:zero-branch-inventory', ['--branch' => $this->branch])
        ->expectsOutputToContain('ya está en cero')
        ->assertSuccessful();
});

it('si Farmadoc rechaza un lote se detiene; al repetirlo termina sin duplicar', function (): void {
    ($this->stock)(250);
    $this->farmadoc->reject = 2;

    $this->artisan('farmadoc:zero-branch-inventory', ['--branch' => $this->branch, '--apply' => true, '--user' => $this->user->email, '--notes' => 'Puesta en cero QA'])
        ->expectsConfirmation('¿Poner en cero 250 productos ('.collect($this->farmadoc->rows)->sum('quantity').' unidades a bajar) de SUCURSAL QA? Farmadoc lo aplica de inmediato.', 'yes')
        ->expectsOutputToContain('rechazó el ajuste')
        ->assertFailed();

    expect(collect($this->farmadoc->rows)->filter(fn (array $row): bool => $row['quantity'] > 0))->toHaveCount(50);

    $this->farmadoc->reject = null;

    $this->artisan('farmadoc:zero-branch-inventory', ['--branch' => $this->branch, '--apply' => true, '--user' => $this->user->email, '--notes' => 'Puesta en cero QA'])
        ->expectsConfirmation('¿Poner en cero 50 productos ('.collect($this->farmadoc->rows)->sum('quantity').' unidades a bajar) de SUCURSAL QA? Farmadoc lo aplica de inmediato.', 'yes')
        ->assertSuccessful();

    expect(collect($this->farmadoc->rows)->every(fn (array $row): bool => $row['quantity'] === 0))->toBeTrue()
        ->and(FarmadocInventoryAdjustment::query()->where('branch_id', $this->branch)->where('status', FarmadocInventoryAdjustment::STATUS_APPLIED)->count())->toBe(2);
});

it('se niega sin usuario o explicación, con pedidos abiertos o con ajustes sin confirmar', function (): void {
    ($this->stock)(3);

    $this->artisan('farmadoc:zero-branch-inventory', ['--branch' => $this->branch, '--apply' => true, '--notes' => 'Puesta en cero QA'])->assertFailed();
    $this->artisan('farmadoc:zero-branch-inventory', ['--branch' => $this->branch, '--apply' => true, '--user' => $this->user->email])->assertFailed();
    $this->artisan('farmadoc:zero-branch-inventory', ['--branch' => $this->branch, '--reason' => 'sobrante_plus'])->assertFailed();

    DB::table('farmadoc_transfer_orders')->insert(['order_number' => 'MG-QA-'.uniqid(), 'status' => 'pendiente', 'items' => '[]', 'destination_branch_id' => $this->branch, 'created_at' => now(), 'updated_at' => now()]);

    $this->artisan('farmadoc:zero-branch-inventory', ['--branch' => $this->branch])
        ->expectsOutputToContain('pedidos o traslados abiertos')
        ->assertFailed();

    $this->artisan('farmadoc:zero-branch-inventory', ['--branch' => $this->branch, '--ignore-open-orders' => true])
        ->expectsOutputToContain('Simulación')
        ->assertSuccessful();

    FarmadocInventoryAdjustment::query()->create(['adjustment_number' => 'AJ-QA-'.uniqid(), 'status' => FarmadocInventoryAdjustment::STATUS_SENDING, 'branch_id' => $this->branch, 'branch_name' => 'SUCURSAL QA',
        'direction' => FarmadocInventoryAdjustment::DIRECTION_DECREASE, 'reason' => 'faltante_minus', 'reason_label' => 'Faltante', 'notes' => 'QA', 'items' => [], 'items_count' => 0, 'units_count' => 0]);

    $this->artisan('farmadoc:zero-branch-inventory', ['--branch' => $this->branch, '--ignore-open-orders' => true])
        ->expectsOutputToContain('no confirmó')
        ->assertFailed();

    expect($this->farmadoc->posts)->toBe([]);
});
