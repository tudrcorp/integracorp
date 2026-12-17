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

    Artisan::call('operations:sync-service-order-quotes', ['--order' => [$this->order->id]]);

    expect(Artisan::output())->toContain('Simulación')
        ->and((int) $this->quote->fresh()->supplier_id)->not->toBe((int) $this->otherSupplier->id);

    Artisan::call('operations:sync-service-order-quotes', ['--order' => [$this->order->id], '--apply' => true]);

    expect(Artisan::output())->toContain('corregida')
        ->and((int) $this->quote->fresh()->supplier_id)->toBe((int) $this->otherSupplier->id)
        ->and(OperationServiceFlowEvent::query()->where('operation_quote_generator_id', $this->quote->id)->latest('id')->value('description'))->toContain('Corrección del sistema');

    Artisan::call('operations:sync-service-order-quotes', ['--order' => [$this->order->id]]);

    expect(Artisan::output())->toContain('coinciden con su orden');
});

it('renombrar un ítem o cambiar su indicación también cambia la cotización, sin tocar precios', function (): void {
    $data = ServiceOrderEditor::fillData($this->order->fresh());
    $first = $data['items'][0];
    $data['items'][0]['item_name'] = 'MEDICAMENTO CORREGIDO PEST';
    $data['items'][0]['dosage_instruction'] = 'Tomar 1 cada 8 horas por 5 días';
    $before = $this->quote->only(['total', 'subtotal', 'costo_bolivares']);
    $map = ServiceOrderQuoteSync::lineMap($this->order->fresh(), $this->quote);
    $key = $map[(int) $first['id']] ?? null;

    if ($key === null) {
        $this->markTestSkipped('El primer ítem de la orden no tiene línea en la cotización.');
    }

    $changes = ServiceOrderEditor::apply($this->order, [...$data, 'reason' => 'El nombre del medicamento estaba mal escrito.'], auth()->user());
    $quote = $this->quote->fresh();
    $line = collect($quote->items)->firstWhere('key', $key);

    expect($line['label'])->toBe('MEDICAMENTO CORREGIDO PEST')
        ->and($line['order_item_id'])->toBe((int) $first['id'])
        ->and($quote->only(['total', 'subtotal', 'costo_bolivares']))->toBe($before)
        ->and(implode(' | ', $changes))->toContain('ítem «'.trim((string) $first['item_name']).'» → «MEDICAMENTO CORREGIDO PEST»')
        ->and($this->order->fresh()->associated_quote_pdf_path)->toBe($quote->quote_pdf_path);

    if (str_starts_with($key, 'medication:')) {
        expect($line['detail'])->toBe('Tomar 1 cada 8 horas por 5 días');
    }

    // El enlace queda fijo: un segundo cambio de nombre sigue encontrando su línea.
    $again = ServiceOrderEditor::fillData($this->order->fresh());
    $again['items'][0]['item_name'] = 'OTRO NOMBRE PEST';
    ServiceOrderEditor::apply($this->order, [...$again, 'reason' => 'Segundo ajuste del nombre.'], auth()->user());

    expect(collect($this->quote->fresh()->items)->firstWhere('key', $key)['label'])->toBe('OTRO NOMBRE PEST');
});

it('en laboratorios y estudios la cobertura de la cotización no se pisa con la indicación', function (): void {
    $quote = $this->quote;
    $lines = collect($quote->items)->values()->all();
    $lines[0]['key'] = 'lab:'.(int) explode(':', (string) $lines[0]['key'], 2)[1];
    $lines[0]['detail'] = 'NO CUBIERTO';
    $lines[0]['order_item_id'] = (int) $this->order->operationServiceOrderItems()->orderBy('id')->value('id');
    $quote->forceFill(['items' => $lines])->saveQuietly();

    $data = ServiceOrderEditor::fillData($this->order->fresh());
    $data['items'][0]['dosage_instruction'] = 'Indicación nueva';
    ServiceOrderEditor::apply($this->order, [...$data, 'reason' => 'Ajuste de la indicación.'], auth()->user());

    expect(collect($quote->fresh()->items)->first()['detail'])->toBe('NO CUBIERTO');
});

it('la cotización con factura emitida acepta el cambio de nombre (no cambia el monto)', function (): void {
    $this->quote->forceFill(['operation_medication_invoice_id' => 999999])->saveQuietly();
    $data = ServiceOrderEditor::fillData($this->order->fresh());
    $data['items'][0]['item_name'] = 'NOMBRE CON FACTURA PEST';

    ServiceOrderEditor::apply($this->order, [...$data, 'reason' => 'Corrección del nombre con factura.'], auth()->user());

    expect(collect($this->quote->fresh()->items)->pluck('label')->all())->toContain('NOMBRE CON FACTURA PEST');

    // Cambiar la cantidad sí sigue bloqueado.
    $blocked = ServiceOrderEditor::fillData($this->order->fresh());
    $blocked['items'][0]['quantity'] = (int) $blocked['items'][0]['quantity'] + 3;

    expect(fn () => ServiceOrderEditor::apply($this->order, [...$blocked, 'reason' => 'Más unidades del medicamento.'], auth()->user()))
        ->toThrow(App\Support\Operations\OperationServiceOrderFinalizationException::class, 'no se puede cambiar');
});

it('la ventana «Editar orden» abre y avisa que la cotización también cambia', function (): void {
    Filament\Facades\Filament::setCurrentPanel('operations');
    $this->actingAs(User::factory()->make(['id' => 999_796, 'name' => 'Analista OS Pest', 'email' => 'analista.os2.pest@tudrencasa.com', 'status' => 'ACTIVO', 'departament' => ['SUPERADMIN', 'OPERACIONES']]));

    $page = Livewire\Livewire::test(App\Filament\Operations\Resources\OperationServiceOrders\Pages\ViewOperationServiceOrder::class, ['record' => $this->order->getKey()])
        ->mountAction('edit_order')
        ->assertActionMounted('edit_order')
        ->set('mountedActions.0.data.supplier_id', $this->otherSupplier->id)
        ->assertMountedActionModalSee('también pasará a');

    $firstKey = array_key_first((array) $page->get('mountedActions.0.data.items'));

    $page->set('mountedActions.0.data.items.'.$firstKey.'.item_name', 'NOMBRE NUEVO PEST')
        ->assertMountedActionModalSee('Estos cambios también se aplicarán a la cotización');
});
