<?php

declare(strict_types=1);

use App\Models\OperationAccountsPayable;
use App\Models\OperationQuoteGenerator;
use App\Models\OperationServiceFlowEvent;
use App\Models\OperationServiceOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Operations\ServiceOrderEditor;
use App\Support\Operations\ServiceOrderQuoteSync;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(Tests\TestCase::class);

/*
 * Al cambiar el proveedor de la orden de servicio, su cotización pasa al mismo proveedor (17/12/2026).
 * Escribe en órdenes y cotizaciones reales: transacción revertida y disco de PDF falso.
 */
beforeEach(function (): void {
    DB::beginTransaction();
    Storage::fake('public');

    $this->actingAs(User::factory()->make(['id' => 999_795, 'name' => 'Analista OS Pest', 'email' => 'analista.os.pest@tudrencasa.com', 'status' => 'ACTIVO', 'departament' => ['OPERACIONES']]));

    $this->quote = OperationQuoteGenerator::query()
        ->whereNull('annulled_at')->whereNotNull('operation_service_order_id')->whereNotNull('supplier_id')
        ->whereHas('operationServiceOrder', fn ($order) => $order->whereNull('doctor_nurse_id')->where('status', '!=', 'ANULADA')
            ->whereNotIn('id', OperationAccountsPayable::query()->whereNotNull('operation_service_order_id')->select('operation_service_order_id')))
        ->latest('id')->first();

    if (! $this->quote instanceof OperationQuoteGenerator) {
        $this->markTestSkipped('No hay una orden con cotización vigente y sin cuenta por pagar.');
    }

    $this->order = OperationServiceOrder::query()->findOrFail($this->quote->operation_service_order_id);
    $this->otherSupplier = Supplier::query()->whereKeyNot($this->quote->supplier_id)->whereNotNull('ubicacion_principal')->where('ubicacion_principal', '!=', '')->firstOrFail();
});

afterEach(fn () => DB::rollBack());

it('cambiar el proveedor de la orden cambia el de su cotización, sin tocar precios, y deja la traza', function (): void {
    $before = $this->quote->only(['total', 'subtotal', 'costo_bolivares', 'items']);
    $oldName = $this->quote->providerName();

    $changes = ServiceOrderEditor::apply($this->order, [...ServiceOrderEditor::fillData($this->order->fresh()), 'supplier_id' => $this->otherSupplier->id, 'reason' => 'El proveedor original no tenía el medicamento.'], auth()->user());
    $quote = $this->quote->fresh();

    expect((int) $this->order->fresh()->supplier_id)->toBe((int) $this->otherSupplier->id)
        ->and((int) $quote->supplier_id)->toBe((int) $this->otherSupplier->id)
        ->and($quote->supplier_address)->toBe((string) $this->otherSupplier->ubicacion_principal)
        ->and($quote->supplier_external)->toBeNull()
        ->and($quote->only(['total', 'subtotal', 'costo_bolivares', 'items']))->toBe($before)
        ->and(collect($changes)->first(fn (string $change): bool => str_starts_with($change, 'Cotización')))->toContain('proveedor: '.$oldName.' → '.trim((string) $this->otherSupplier->name))
        ->and($quote->quote_pdf_path)->not->toBe($this->quote->quote_pdf_path)
        ->and($this->order->fresh()->associated_quote_pdf_path)->toBe($quote->quote_pdf_path);

    Storage::disk('public')->assertExists($quote->quote_pdf_path);

    $event = OperationServiceFlowEvent::query()->where('operation_service_order_id', $this->order->id)->latest('id')->firstOrFail();

    expect($event->operation_quote_generator_id)->toBe($quote->id)
        ->and($event->description)->toContain('proveedor:')
        ->and($event->changes)->toHaveKey('cotizacion_proveedor');
});

it('a un proveedor externo: la cotización lo guarda y lo muestra', function (): void {
    ServiceOrderEditor::apply($this->order, [...ServiceOrderEditor::fillData($this->order->fresh()), 'supplier_id' => null, 'supplier_external' => 'Farmacia del Barrio', 'reason' => 'Se compró en una farmacia fuera de la red.'], auth()->user());
    $quote = $this->quote->fresh();

    expect($quote->supplier_id)->toBeNull()
        ->and($quote->supplier_external)->toBe('Farmacia del Barrio')
        ->and($quote->supplier_address)->toBeNull()
        ->and($quote->providerName())->toBe('Farmacia del Barrio (externo)');
});

it('la vista previa avisa el cambio en la cotización sin guardar nada', function (): void {
    $preview = ServiceOrderEditor::preview($this->order->fresh(), [...ServiceOrderEditor::fillData($this->order->fresh()), 'supplier_id' => $this->otherSupplier->id]);

    expect(collect($preview['changes'])->filter(fn (string $change): bool => str_starts_with($change, 'Cotización'))->implode(' '))->toContain('proveedor:')
        ->and((int) $this->quote->fresh()->supplier_id)->toBe((int) $this->quote->supplier_id);
});

it('sin cambio de proveedor no toca la cotización, y una anulada nunca se toca', function (): void {
    expect(ServiceOrderQuoteSync::syncProvider($this->order, $this->quote))->toBeNull();

    $this->order->forceFill(['supplier_id' => $this->otherSupplier->id])->saveQuietly();
    $this->quote->forceFill(['annulled_at' => now()])->saveQuietly();

    expect(ServiceOrderQuoteSync::syncProvider($this->order, $this->quote->fresh()))->toBeNull()
        ->and((int) $this->quote->fresh()->supplier_id)->not->toBe((int) $this->otherSupplier->id);
});

it('el comando lista sin cambiar y con --apply alinea las cotizaciones desalineadas', function (): void {
    $this->order->forceFill(['supplier_id' => $this->otherSupplier->id])->saveQuietly();

    Artisan::call('operations:sync-quote-providers', ['--order' => [$this->order->id]]);

    expect(Artisan::output())->toContain('Simulación')
        ->and((int) $this->quote->fresh()->supplier_id)->not->toBe((int) $this->otherSupplier->id);

    Artisan::call('operations:sync-quote-providers', ['--order' => [$this->order->id], '--apply' => true]);

    expect(Artisan::output())->toContain('corregida')
        ->and((int) $this->quote->fresh()->supplier_id)->toBe((int) $this->otherSupplier->id)
        ->and(OperationServiceFlowEvent::query()->where('operation_quote_generator_id', $this->quote->id)->latest('id')->value('description'))->toContain('Corrección del sistema');

    Artisan::call('operations:sync-quote-providers', ['--order' => [$this->order->id]]);

    expect(Artisan::output())->toContain('mismo proveedor');
});
