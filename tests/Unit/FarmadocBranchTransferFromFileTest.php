<?php

declare(strict_types=1);

use App\Console\Commands\FarmadocBranchTransferFromFileCommand;
use App\Models\FarmadocBranchTransfer;
use App\Models\User;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(Tests\TestCase::class);

/*
 * Traslados entre sucursales TDG desde un archivo (18/12/2026). Farmadoc se simula; el comando
 * guarda traslados en la base: transacción revertida.
 */
beforeEach(function (): void {
    DB::beginTransaction();
    Cache::setDefaultDriver('array');
    Cache::store('array')->flush();
    Http::swap(new HttpFactory(app('events')));
    config([
        'services.farmadoc.base_url' => 'https://farmadoc.example.test',
        'services.farmadoc.mene_grande_token' => 'token-de-prueba',
    ]);

    $this->user = User::query()->where('email', 'like', '%@tudrencasa.com')->where('status', 'ACTIVO')->firstOrFail();
    $this->farmadoc = (object) ['rows' => [], 'posts' => [], 'reject' => false];
    $farmadoc = $this->farmadoc;

    Http::fake(function (Request $request) use ($farmadoc) {
        $url = $request->url();

        if (str_contains($url, '/api/external/visible-branches')) {
            return Http::response(['origin' => ['name' => 'Prueba'], 'data' => [
                ['id' => 990, 'name' => 'ORIGEN QA', 'inventory' => true, 'transfers' => true],
                ['id' => 991, 'name' => 'DESTINO QA', 'inventory' => true, 'transfers' => true],
                ['id' => 992, 'name' => 'SIN TRASLADOS', 'inventory' => true, 'transfers' => false],
            ]]);
        }

        if (str_contains($url, '/api/external/inventory/mene-grande')) {
            return Http::response(['branch' => ['id' => 990, 'name' => 'ORIGEN QA'], 'data' => array_values($farmadoc->rows)]);
        }

        if (str_contains($url, '/api/external/branch-transfers') && $request->method() === 'POST') {
            $data = $request->data();
            $farmadoc->posts[] = $data;

            if ($farmadoc->reject) {
                return Http::response(['message' => 'Existencia insuficiente.'], 422);
            }

            return Http::response(['data' => [
                'transfer_number' => $data['transfer_number'],
                'code' => 'TR-'.count($farmadoc->posts),
                'from_branch_id' => $data['from_branch_id'],
                'to_branch_id' => $data['to_branch_id'],
                'status' => 'pending',
                'items' => $data['items'],
            ]]);
        }

        return Http::response(null, 404);
    });

    $this->stock = function (int $count, int $available = 10) use ($farmadoc): void {
        $farmadoc->rows = [];

        for ($i = 1; $i <= $count; $i++) {
            $farmadoc->rows[] = ['inventory_id' => $i, 'product_id' => 5000 + $i, 'code' => 'QA'.$i, 'name' => 'PRODUCTO QA '.$i,
                'quantity' => $available, 'available_quantity' => $available, 'reserved_quantity' => 0, 'allow_negative_stock' => false];
        }
    };

    $this->file = function (array $lines): string {
        $path = sys_get_temp_dir().'/traslado-qa-'.bin2hex(random_bytes(6)).'.csv';
        file_put_contents($path, "codigo;cantidad;descripcion\n".implode("\n", $lines)."\n");

        return $path;
    };

    $this->run = fn (string $file, array $options = []) => $this->artisan('farmadoc:branch-transfer-from-file', [
        'file' => $file, '--from' => 990, '--to' => 991, '--notes' => 'Reposición de prueba', ...$options,
    ]);
});

afterEach(fn () => DB::rollBack());

it('separa lo que falta, lo que no alcanza y lo que sí se puede trasladar', function (): void {
    $rows = [
        ['product_id' => 1, 'code' => 'A1', 'name' => 'UNO', 'available_quantity' => 5],
        ['product_id' => 2, 'code' => 'B2', 'name' => 'DOS', 'available_quantity' => 1],
        ['product_id' => 3, 'code' => 'C3', 'name' => 'NEGATIVO', 'available_quantity' => 0, 'allow_negative_stock' => true],
    ];
    $lines = [
        ['line' => 2, 'code' => 'a1', 'quantity' => 5, 'description' => '', 'unit_cost' => null],
        ['line' => 3, 'code' => 'B2', 'quantity' => 2, 'description' => '', 'unit_cost' => null],
        ['line' => 4, 'code' => 'C3', 'quantity' => 4, 'description' => '', 'unit_cost' => null],
        ['line' => 5, 'code' => 'ZZ', 'quantity' => 1, 'description' => 'NO EXISTE', 'unit_cost' => null],
    ];

    $plan = FarmadocBranchTransferFromFileCommand::plan($lines, $rows, false);

    expect(array_column($plan['items'], 'product_id'))->toBe([1, 3])
        ->and($plan['missing'])->toHaveCount(1)
        ->and($plan['insufficient'][0])->toContain('DOS', 'pide 2', 'hay 1')
        ->and(implode(' | ', FarmadocBranchTransferFromFileCommand::blockingIssues($plan, false)))->toContain('no está', 'disponible suficiente')
        ->and(FarmadocBranchTransferFromFileCommand::blockingIssues($plan, true))->toBe([]);
});

it('sin --apply solo muestra la vista previa y no guarda ni envía nada', function (): void {
    ($this->stock)(3);

    ($this->run)(($this->file)(['QA1;2;x', 'QA2;3;y']))
        ->expectsOutputToContain('Vista previa')
        ->assertSuccessful();

    expect($this->farmadoc->posts)->toBe([])
        ->and(FarmadocBranchTransfer::query()->where('destination_branch_id', 991)->exists())->toBeFalse();
});

it('se detiene si falta un código o no alcanza el disponible, y --skip-missing los omite', function (): void {
    ($this->stock)(2, 3);
    $file = ($this->file)(['QA1;2;x', 'QA2;9;mucho', 'NOEXISTE;1;z']);

    ($this->run)($file, ['--apply' => true, '--user' => $this->user->email])
        ->expectsOutputToContain('No se puede aplicar todavía')
        ->assertFailed();

    expect($this->farmadoc->posts)->toBe([]);

    ($this->run)($file, ['--apply' => true, '--user' => $this->user->email, '--skip-missing' => true])
        ->expectsConfirmation('¿Solicitar 1 traslado de ORIGEN QA a DESTINO QA con 1 productos y 2 unidades?', 'yes')
        ->assertSuccessful();

    expect($this->farmadoc->posts)->toHaveCount(1)
        ->and($this->farmadoc->posts[0]['items'])->toBe([['product_id' => 5001, 'quantity' => 2]]);
});

it('frena filas repetidas salvo con --merge-duplicates', function (): void {
    ($this->stock)(1);
    $file = ($this->file)(['QA1;2;x', 'QA1;3;x']);

    ($this->run)($file)->expectsOutputToContain('mismo producto')->assertFailed();

    ($this->run)($file, ['--merge-duplicates' => true, '--apply' => true, '--user' => $this->user->email])
        ->expectsConfirmation('¿Solicitar 1 traslado de ORIGEN QA a DESTINO QA con 1 productos y 5 unidades?', 'yes')
        ->assertSuccessful();

    expect($this->farmadoc->posts[0]['items'])->toBe([['product_id' => 5001, 'quantity' => 5]]);
});

it('con más de 200 productos crea varios traslados de 200 como máximo y no repite el mismo archivo', function (): void {
    ($this->stock)(450);
    $file = ($this->file)(array_map(fn (int $i): string => 'QA'.$i.';1;p', range(1, 450)));

    ($this->run)($file, ['--apply' => true, '--user' => $this->user->email])
        ->expectsConfirmation('¿Solicitar 3 traslados de ORIGEN QA a DESTINO QA con 450 productos y 450 unidades?', 'yes')
        ->assertSuccessful();

    $transfers = FarmadocBranchTransfer::query()->where('destination_branch_id', 991)->orderBy('id')->get();

    expect($transfers->pluck('items_count')->all())->toBe([200, 200, 50])
        ->and($transfers->pluck('status')->unique()->all())->toBe([FarmadocBranchTransfer::STATUS_PENDING])
        ->and($transfers[0]->notes)->toContain('Reposición de prueba', 'parte 1 de 3', '[archivo ')
        ->and($this->farmadoc->posts)->toHaveCount(3);

    ($this->run)($file, ['--apply' => true, '--user' => $this->user->email])
        ->expectsOutputToContain('ya se usó en 3 traslados')
        ->assertFailed();

    expect($this->farmadoc->posts)->toHaveCount(3);
});

it('rechaza origen igual a destino, una sucursal sin traslados y el motivo corto', function (): void {
    ($this->stock)(1);
    $file = ($this->file)(['QA1;1;x']);

    ($this->run)($file, ['--to' => 990])->expectsOutputToContain('distinta a la de origen')->assertFailed();
    ($this->run)($file, ['--to' => 992])->expectsOutputToContain('no la tiene habilitada para traslados')->assertFailed();
    ($this->run)($file, ['--notes' => 'ok'])->expectsOutputToContain('mínimo 5')->assertFailed();

    expect($this->farmadoc->posts)->toBe([]);
});

it('si Farmadoc rechaza, el traslado queda «Rechazado» y el comando termina en error', function (): void {
    ($this->stock)(1);
    $this->farmadoc->reject = true;

    ($this->run)(($this->file)(['QA1;1;x']), ['--apply' => true, '--user' => $this->user->email])
        ->expectsConfirmation('¿Solicitar 1 traslado de ORIGEN QA a DESTINO QA con 1 productos y 1 unidades?', 'yes')
        ->expectsOutputToContain('Farmadoc rechazó')
        ->assertFailed();

    expect(FarmadocBranchTransfer::query()->where('destination_branch_id', 991)->value('status'))->toBe(FarmadocBranchTransfer::STATUS_REJECTED);
});
