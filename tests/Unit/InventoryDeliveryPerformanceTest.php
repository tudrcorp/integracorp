<?php

declare(strict_types=1);

use App\Jobs\RefreshFarmadocInventorySnapshotJob;
use App\Models\ObservationCase;
use App\Models\OperationCoordinationService;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\Operations\OperationServiceStatisticSync;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(Tests\TestCase::class);

/**
 * Entregas del Inventario TDG con alto volumen: ninguna pantalla espera a Farmadoc y los recálculos de
 * estadísticas no se repiten por cada guardado. Escribe dentro de una transacción que siempre se revierte.
 */
beforeEach(function (): void {
    $this->branch = 990002;
    DB::beginTransaction();
});

afterEach(function (): void {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    Cache::forget(FarmadocMeneGrandeInventoryClient::CACHE_KEY.'.'.$this->branch);
    Cache::forget(FarmadocMeneGrandeInventoryClient::STALE_CACHE_KEY.'.'.$this->branch);
    Cache::forget('farmadoc.mene-grande.inventory.refresh-queued.'.$this->branch);
});

it('con la copia vencida la pantalla responde con la última copia y refresca en segundo plano una sola vez', function (): void {
    Queue::fake();
    Cache::put(FarmadocMeneGrandeInventoryClient::STALE_CACHE_KEY.'.'.$this->branch, [
        'branch_id' => $this->branch, 'branch_name' => 'QA', 'generated_at' => now()->toIso8601String(),
        'fetched_at' => now()->subMinutes(3)->toIso8601String(), 'stale' => false, 'error' => null,
        'rows' => [['inventory_id' => 1, 'name' => 'QA', 'category' => 'MEDICAMENTOS', 'available_quantity' => 2]],
    ], 600);

    $client = app(FarmadocMeneGrandeInventoryClient::class);
    $first = $client->snapshotForDisplay($this->branch);
    $client->snapshotForDisplay($this->branch);

    expect($first['rows'])->toHaveCount(1);
    Queue::assertPushed(RefreshFarmadocInventorySnapshotJob::class, 1);
});

it('al guardar usa la copia reciente sin consultar a Farmadoc', function (): void {
    Cache::put(FarmadocMeneGrandeInventoryClient::CACHE_KEY.'.'.$this->branch, [
        'branch_id' => $this->branch, 'branch_name' => 'QA', 'generated_at' => now()->toIso8601String(),
        'fetched_at' => now()->subSeconds(10)->toIso8601String(), 'stale' => false, 'error' => null,
        'rows' => [['inventory_id' => 1, 'name' => 'QA', 'category' => 'MEDICAMENTOS', 'available_quantity' => 2]],
    ], 120);

    expect(app(FarmadocMeneGrandeInventoryClient::class)->recent($this->branch, 60, 5)['rows'])->toHaveCount(1);
});

it('varios guardados del mismo servicio en una transacción agendan un solo recálculo por objetivo', function (): void {
    $coordination = OperationCoordinationService::query()->whereNotNull('telemedicine_case_id')->latest('id')->first();

    if (! $coordination instanceof OperationCoordinationService || ! OperationServiceStatisticSync::tableReady()) {
        $this->markTestSkipped('No hay un servicio con caso o falta la tabla de estadísticas.');
    }

    foreach (range(1, 4) as $i) {
        $coordination->forceFill(['updated_by' => 'QA '.$i])->save();
        ObservationCase::query()->create(['telemedicine_case_id' => $coordination->telemedicine_case_id, 'description' => 'QA '.$i, 'created_by' => 'QA']);
    }

    $marks = (new ReflectionClass(OperationServiceStatisticSync::class))->getStaticPropertyValue('deferredTargets');

    expect(array_keys($marks))->toBe(['coordination::'.$coordination->getKey(), 'case::'.$coordination->telemedicine_case_id]);
});
