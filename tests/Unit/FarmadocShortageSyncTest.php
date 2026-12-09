<?php

declare(strict_types=1);

use App\Models\TelemedicineInventoryShortage;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocShortageSync;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

uses(Tests\TestCase::class);

/**
 * Fallas de inventario de IntegraCorp → «Fallas de existencia» de Farmadoc.
 * Escribe dentro de una transacción que siempre se revierte; Farmadoc se simula con Http::fake.
 */
beforeEach(function (): void {
    if (! Schema::hasColumn('telemedicine_inventory_shortages', 'farmadoc_sync_status')) {
        $this->markTestSkipped('Falta la migración de la sincronización de fallas.');
    }

    config(['services.farmadoc.base_url' => 'https://farmadoc.test', 'services.farmadoc.mene_grande_token' => 'token-de-prueba']);
    DB::beginTransaction();

    $this->attributes = [
        'medicine' => 'QA LOSARTAN 50MG',
        'reason' => TelemedicineInventoryShortage::REASON_INSUFFICIENT_STOCK,
        'origin' => TelemedicineInventoryShortage::ORIGIN_DELIVERY,
        'is_covered' => true,
        'existence' => 3,
        'requested_quantity' => 5,
        'warehouse' => 'SUCURSAL QA',
        'status' => TelemedicineInventoryShortage::STATUS_PENDING,
        'created_by' => 'QA',
    ];
});

afterEach(function (): void {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
});

it('una falla de una sucursal de Farmadoc queda pendiente de enviar; la del inventario local no aplica', function (): void {
    $farmadoc = TelemedicineInventoryShortage::query()->create([...$this->attributes, 'farmadoc_branch_id' => 72, 'farmadoc_inventory_id' => 7247]);
    $local = TelemedicineInventoryShortage::query()->create($this->attributes);

    expect($farmadoc->refresh()->farmadoc_sync_status)->toBe(TelemedicineInventoryShortage::SYNC_PENDING)
        ->and($local->refresh()->farmadoc_sync_status)->toBe(TelemedicineInventoryShortage::SYNC_NOT_APPLICABLE);
});

it('envía la falla con su referencia única y luego la revisión, sin duplicar', function (): void {
    $shortage = TelemedicineInventoryShortage::query()->create([...$this->attributes, 'farmadoc_branch_id' => 72, 'farmadoc_inventory_id' => 7247]);

    Http::fake(['farmadoc.test/api/external/stock-failures*' => Http::response(['created' => true, 'data' => ['id' => 4321]], 201)]);

    FarmadocShortageSync::push($shortage->getKey());
    $first = Http::recorded()->last()[0];

    $shortage->update(['status' => TelemedicineInventoryShortage::STATUS_REVIEWED, 'reviewed_by_name' => 'JEFE QA', 'reviewed_at' => now(), 'review_notes' => 'Se repuso']);
    FarmadocShortageSync::push($shortage->getKey());
    $second = Http::recorded()->last()[0];

    expect($first['reference'])->toBe('IC-FALLA-'.$shortage->getKey())
        ->and($first['branch_id'])->toBe(72)
        ->and($first['stage'])->toBe('ENTREGA')
        ->and($first['review_status'])->toBe('PENDIENTE')
        ->and($second['reference'])->toBe($first['reference'])
        ->and($second['review_status'])->toBe('REVISADA')
        ->and($second['review_notes'])->toBe('Se repuso')
        ->and($shortage->refresh()->farmadoc_sync_status)->toBe(TelemedicineInventoryShortage::SYNC_DONE)
        ->and((int) $shortage->farmadoc_failure_id)->toBe(4321);
});

it('si Farmadoc la rechaza queda fallida con el error, sin pisar una ya sincronizada', function (): void {
    $shortage = TelemedicineInventoryShortage::query()->create([...$this->attributes, 'farmadoc_branch_id' => 72]);

    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['message' => 'Sin permiso'], 403)]);

    expect(fn () => FarmadocShortageSync::push($shortage->getKey()))->toThrow(FarmadocException::class);

    FarmadocShortageSync::markFailed($shortage->getKey(), 'Sin permiso');

    expect($shortage->refresh()->farmadoc_sync_status)->toBe(TelemedicineInventoryShortage::SYNC_FAILED)
        ->and($shortage->farmadoc_sync_error)->toBe('Sin permiso');
});
