<?php

declare(strict_types=1);

use App\Models\OperationMedicationInvoice;
use App\Models\OperationMedicationInvoiceEvent;
use App\Models\User;
use App\Services\MedicationInvoicePdfService;
use App\Support\Operations\MedicationInvoiceBatchPrint;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;

uses(Tests\TestCase::class);

/**
 * Impresión en lote de facturas a pacientes: un solo PDF con las seleccionadas (sin anuladas),
 * solo para quien lo armó y por tiempo limitado, con traza en cada factura.
 * Escribe dentro de una transacción revertida; el disco se simula.
 */
beforeEach(function (): void {
    Storage::fake(MedicationInvoicePdfService::DISK);
    DB::beginTransaction();
    Filament::setCurrentPanel('operations');

    $this->user = User::query()->whereJsonContains('departament', 'SUPERADMIN')->where('status', 'ACTIVO')->first();
    $this->ids = OperationMedicationInvoice::query()->where('status', '!=', OperationMedicationInvoice::STATUS_ANNULLED)->latest('id')->limit(3)->pluck('id')->all();

    if (! $this->user instanceof User || count($this->ids) < 3) {
        $this->markTestSkipped('Faltan un SUPERADMIN o tres facturas no anuladas.');
    }

    $this->actingAs($this->user);
});

afterEach(function (): void {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
});

it('une las seleccionadas en un solo PDF, omite las anuladas y deja la traza', function (): void {
    $annulled = OperationMedicationInvoice::query()->whereNotIn('id', $this->ids)->latest('id')->firstOrFail();
    $annulled->forceFill(['status' => OperationMedicationInvoice::STATUS_ANNULLED])->saveQuietly();

    $expectedPages = 0;

    foreach ($this->ids as $id) {
        $single = MedicationInvoicePdfService::document(OperationMedicationInvoice::query()->findOrFail($id))['path'];
        $expectedPages += MedicationInvoiceBatchPrint::COPIES * (new Fpdi)->setSourceFile(Storage::disk(MedicationInvoicePdfService::DISK)->path($single));
    }

    $batch = MedicationInvoiceBatchPrint::build([...$this->ids, $annulled->id], $this->user);
    $path = MedicationInvoiceBatchPrint::pathFor($batch['token'], $this->user);

    expect($batch['count'])->toBe(3)
        ->and($batch['skipped'])->toBe(1)
        ->and($path)->not->toBeNull()
        ->and((new Fpdi)->setSourceFile(Storage::disk(MedicationInvoicePdfService::DISK)->path($path)))->toBe($expectedPages)
        ->and(OperationMedicationInvoiceEvent::query()->whereIn('operation_medication_invoice_id', $this->ids)->where('event', OperationMedicationInvoiceEvent::EVENT_PRINTED)->count())->toBe(3)
        ->and(OperationMedicationInvoiceEvent::query()->where('operation_medication_invoice_id', $annulled->id)->where('event', OperationMedicationInvoiceEvent::EVENT_PRINTED)->count())->toBe(0);
});

it('el lote solo lo abre quien lo armó y vence', function (): void {
    $batch = MedicationInvoiceBatchPrint::build($this->ids, $this->user);
    $other = User::query()->whereKeyNot($this->user->id)->first();

    expect(MedicationInvoiceBatchPrint::pathFor($batch['token'], $other))->toBeNull()
        ->and(MedicationInvoiceBatchPrint::pathFor('token-invalido', $this->user))->toBeNull();

    Cache::forget('medication-invoice-print:'.$batch['token']);

    expect(MedicationInvoiceBatchPrint::pathFor($batch['token'], $this->user))->toBeNull();
});

it('rechaza más de '.MedicationInvoiceBatchPrint::MAX_PER_BATCH.' facturas por lote o una selección solo de anuladas', function (): void {
    expect(fn () => MedicationInvoiceBatchPrint::build(range(1, MedicationInvoiceBatchPrint::MAX_PER_BATCH + 1), $this->user))->toThrow(RuntimeException::class)
        ->and(fn () => MedicationInvoiceBatchPrint::build([], $this->user))->toThrow(RuntimeException::class);
});
