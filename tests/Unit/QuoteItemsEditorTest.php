<?php

declare(strict_types=1);

use App\Filament\Operations\Resources\OperationCoordinationServices\Pages\ManageCoordinationServiceQuotes;
use App\Models\ObservationCase;
use App\Models\OperationCoordinationService;
use App\Models\OperationQuoteGenerator;
use App\Models\Supplier;
use App\Models\TelemedicineCase;
use App\Models\TelemedicineListLaboratory;
use App\Models\TelemedicinePatientLab;
use App\Models\TelemedicinePatientMedications;
use App\Models\User;
use App\Support\Operations\CoordinationServiceItemsManager;
use App\Support\Operations\CoordinationServiceQuoteEditForm;
use App\Support\Operations\CoordinationServiceQuoteManager;
use App\Support\Operations\MedicationInvoiceWizard;
use App\Support\Operations\QuoteInvoicePayer;
use App\Support\Operations\QuoteItemsEditor;
use App\Support\Operations\ServiceOrderFlowException;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(Tests\TestCase::class);

/*
 * Agregar y quitar ítems al editar una cotización pendiente (16/12/2026). Escribe coordinaciones,
 * ítems y cotizaciones: todo dentro de una transacción que siempre se revierte (CLAUDE.md §0.2).
 */
beforeEach(function (): void {
    DB::beginTransaction();
    Mail::fake();
    Queue::fake();
    Storage::fake('public');
    Http::fake(['*' => Http::response([], 500)]);
    Filament::setCurrentPanel('operations');

    $this->actingAs(User::factory()->make([
        'id' => 999_792,
        'name' => 'Analista Ítems Pest',
        'email' => 'analista.items.pest@tudrencasa.com',
        'status' => 'ACTIVO',
        'departament' => ['SUPERADMIN', 'OPERACIONES'],
    ]));

    MedicationInvoiceWizard::$directInvoicingEnabled = false;
    QuoteInvoicePayer::flush();
    CoordinationServiceItemsManager::flushClinicalItemsCache();
});

afterEach(function (): void {
    DB::rollBack();
    QuoteInvoicePayer::flush();
});

/**
 * Coordinación con tres laboratorios NO CUBIERTOS (A y B cotizados, C pendiente) y la cotización.
 *
 * @return array{coordination: OperationCoordinationService, labs: list<TelemedicinePatientLab>, quote: OperationQuoteGenerator}
 */
function qieScenario(string $kind = 'lab'): array
{
    $case = TelemedicineCase::query()->whereNotNull('telemedicine_patient_id')->latest('id')->first();

    if (! $case instanceof TelemedicineCase) {
        test()->markTestSkipped('No hay casos de telemedicina para armar el escenario.');
    }

    $coordination = OperationCoordinationService::query()->forceCreate([
        'telemedicine_case_id' => $case->id,
        'telemedicine_patient_id' => $case->telemedicine_patient_id,
        'patient' => 'PACIENTE PEST',
        'ci_patient' => 'V-0000000',
        'contractor' => 'PEST',
        'relationship_patient' => 'TITULAR',
        'symptoms_diagnosis' => 'PRUEBA',
        'status' => 'EN GESTION',
        'managed_by' => 'TDG',
        'created_by' => 'PEST',
    ]);

    $items = [];

    foreach (['A', 'B', 'C'] as $suffix) {
        $base = [
            'telemedicine_patient_id' => $case->telemedicine_patient_id,
            'telemedicine_case_id' => $case->id,
            'status' => $suffix === 'C' ? 'PENDIENTE' : 'EN GESTION',
            'operation_coordination_service_id' => $coordination->id,
        ];
        $name = 'ITEM COTIZACION PEST '.$suffix.' '.strtoupper(substr(md5(uniqid('', true)), 0, 6));

        $items[] = $kind === 'medication'
            ? TelemedicinePatientMedications::query()->forceCreate([...$base, 'medicine' => $name, 'indications' => 'Cada 8 horas', 'quantity' => 2, 'is_covered' => false])
            : TelemedicinePatientLab::query()->forceCreate([...$base, 'laboratory' => $name, 'type' => 'NO CUBIERTO']);
    }

    $lines = CoordinationServiceItemsManager::withSalePrices([
        ['key' => $kind.':'.$items[0]->id, 'category' => 'X', 'label' => 'A', 'unit_price_usd' => 10.0, 'profit_percentage' => 10.0, 'quantity' => $kind === 'medication' ? 2 : 1],
        ['key' => $kind.':'.$items[1]->id, 'category' => 'X', 'label' => 'B', 'unit_price_usd' => 20.0, 'profit_percentage' => null, 'quantity' => 1],
    ], 40.0);

    $quote = OperationQuoteGenerator::query()->forceCreate([
        'telemedicine_case_id' => $coordination->telemedicine_case_id,
        'telemedicine_patient_id' => $coordination->telemedicine_patient_id,
        'operation_coordination_service_id' => $coordination->id,
        'type_service' => $kind === 'medication' ? 'MEDICAMENTOS' : 'LABORATORIOS',
        'supplier_id' => Supplier::query()->orderBy('id')->value('id'),
        'status' => OperationQuoteGenerator::STATUS_PENDING,
        'items' => $lines,
        'costo_dolares' => 30,
        'costo_bolivares' => 1280,
        'porcentaje_ganancia' => 3.33,
        'subtotal' => 30,
        'total' => 32,
        'generates_invoice' => false,
        'created_by' => 'PEST',
    ]);

    return ['coordination' => $coordination, 'labs' => $items, 'quote' => $quote];
}

/**
 * Datos del formulario «Editar» con las filas indicadas.
 *
 * @param  list<array<string, mixed>>  $rows
 * @return array<string, mixed>
 */
function qieData(OperationQuoteGenerator $quote, array $rows): array
{
    return [...CoordinationServiceQuoteEditForm::defaults($quote), 'edit_quote_bcv_rate' => 40.0, 'edit_quote_line_items' => $rows];
}

function qieCatalogLab(): TelemedicineListLaboratory
{
    $entry = TelemedicineListLaboratory::query()->whereNotNull('name')->where('name', '!=', '')->orderBy('id')->first();

    if (! $entry instanceof TelemedicineListLaboratory) {
        test()->markTestSkipped('El catálogo de laboratorios está vacío.');
    }

    return $entry;
}

it('quita un ítem, suma uno de la coordinación y crea uno nuevo del catálogo en una sola edición', function (): void {
    ['coordination' => $coordination, 'labs' => $labs, 'quote' => $quote] = qieScenario();
    $catalog = qieCatalogLab();
    $currentKeys = ['lab:'.$labs[0]->id, 'lab:'.$labs[1]->id];

    // Lo que ve el analista: C es de la coordinación; el catálogo ofrece ítems nuevos.
    expect(QuoteItemsEditor::addableExisting($coordination, $quote, $currentKeys))->toHaveKey('lab:'.$labs[2]->id)
        ->and(QuoteItemsEditor::allowsNewItems($coordination, $quote))->toBeTrue()
        ->and(QuoteItemsEditor::search($coordination, $quote, mb_substr((string) $catalog->name, 0, 6), $currentKeys))->toHaveKey(QuoteItemsEditor::OPTION_CATALOG.'lab:'.$catalog->id);

    $existingRow = QuoteItemsEditor::rowFor($coordination, $quote, 'lab:'.$labs[2]->id, $currentKeys);
    $newRow = QuoteItemsEditor::rowFor($coordination, $quote, QuoteItemsEditor::OPTION_CATALOG.'lab:'.$catalog->id, $currentKeys);

    expect(QuoteItemsEditor::isNewKey($newRow['key']))->toBeTrue()
        ->and($newRow['new_catalog_id'])->toBe((int) $catalog->id);

    $data = qieData($quote, [
        ['key' => 'lab:'.$labs[0]->id, 'unit_price_usd' => 10, 'profit_percentage' => 10],
        [...$existingRow, 'unit_price_usd' => 5, 'profit_percentage' => 20],
        [...$newRow, 'unit_price_usd' => 7, 'profit_percentage' => null],
    ]);

    expect(CoordinationServiceQuoteManager::updatePendingQuote($quote, $coordination, $data))->toBeTrue();

    $quote->refresh();
    $created = TelemedicinePatientLab::query()->where('operation_coordination_service_id', $coordination->id)->whereNotIn('id', collect($labs)->pluck('id'))->sole();

    // 11 + 6 + 7 = 24 USD de venta; costo 22.
    expect(collect($quote->items)->pluck('key')->all())->toBe(['lab:'.$labs[0]->id, 'lab:'.$labs[2]->id, 'lab:'.$created->id])
        ->and((float) $quote->total)->toBe(24.0)
        ->and((float) $quote->subtotal)->toBe(22.0)
        ->and((float) $quote->costo_bolivares)->toBe(960.0)
        ->and($created->only(['laboratory', 'type', 'status', 'telemedicine_case_id']))->toBe(['laboratory' => trim((string) $catalog->name), 'type' => 'NO CUBIERTO', 'status' => 'EN GESTION', 'telemedicine_case_id' => $coordination->telemedicine_case_id])
        ->and($labs[1]->refresh()->status)->toBe('PENDIENTE')
        ->and($labs[2]->refresh()->status)->toBe('EN GESTION')
        ->and(ObservationCase::query()->where('telemedicine_case_id', $coordination->telemedicine_case_id)->latest('id')->value('description'))
        ->toContain('Ítems agregados:', 'Ítems quitados (vuelven a PENDIENTE en la coordinación): B');

    // Lo quitado puede volver a cotizarse.
    expect(QuoteItemsEditor::addableExisting($coordination, $quote, collect($quote->items)->pluck('key')->all()))->toHaveKey('lab:'.$labs[1]->id);
});

it('no guarda nada si un ítem ya está en otra cotización, si no queda ninguno o si falta un precio', function (): void {
    ['coordination' => $coordination, 'labs' => $labs, 'quote' => $quote] = qieScenario();
    $catalog = qieCatalogLab();
    $countBefore = TelemedicinePatientLab::query()->where('operation_coordination_service_id', $coordination->id)->count();
    $itemsBefore = $quote->items;

    // C entra a otra cotización pendiente mientras el analista edita.
    $other = $quote->replicate();
    $other->items = [['key' => 'lab:'.$labs[2]->id, 'label' => 'C', 'unit_price_usd' => 1]];
    $other->save();

    $newRow = QuoteItemsEditor::rowFor($coordination, $quote, QuoteItemsEditor::OPTION_CATALOG.'lab:'.$catalog->id, []);
    $taken = qieData($quote, [
        ['key' => 'lab:'.$labs[0]->id, 'unit_price_usd' => 10],
        [...$newRow, 'unit_price_usd' => 7],
        ['key' => 'lab:'.$labs[2]->id, 'label' => 'C', 'unit_price_usd' => 5],
    ]);

    expect(CoordinationServiceQuoteManager::updatePendingQuote($quote, $coordination, $taken))->toBeFalse()
        // El ítem nuevo del catálogo no quedó creado: se revirtió todo.
        ->and(TelemedicinePatientLab::query()->where('operation_coordination_service_id', $coordination->id)->count())->toBe($countBefore)
        ->and($quote->refresh()->items)->toEqual($itemsBefore)
        ->and($labs[1]->refresh()->status)->toBe('EN GESTION')
        ->and(fn () => QuoteItemsEditor::rowFor($coordination, $quote, 'lab:'.$labs[2]->id, []))->toThrow(ServiceOrderFlowException::class, 'ya no se puede agregar');

    expect(CoordinationServiceQuoteManager::updatePendingQuote($quote, $coordination, qieData($quote, [])))->toBeFalse()
        ->and(CoordinationServiceQuoteManager::updatePendingQuote($quote, $coordination, qieData($quote, [
            ['key' => 'lab:'.$labs[0]->id, 'unit_price_usd' => 10],
            [...$newRow, 'unit_price_usd' => null],
        ])))->toBeFalse()
        ->and(TelemedicinePatientLab::query()->where('operation_coordination_service_id', $coordination->id)->count())->toBe($countBefore);

    // Un ítem de otra coordinación o una clave inventada no entran.
    $foreign = TelemedicinePatientLab::query()->where('operation_coordination_service_id', '!=', $coordination->id)->value('id') ?? 1;

    expect(CoordinationServiceQuoteManager::updatePendingQuote($quote, $coordination, qieData($quote, [
        ['key' => 'lab:'.$labs[0]->id, 'unit_price_usd' => 10],
        ['key' => 'lab:'.$foreign, 'unit_price_usd' => 10],
    ])))->toBeFalse()
        ->and($quote->refresh()->items)->toEqual($itemsBefore);
});

it('un medicamento nuevo exige cantidad e indicaciones y se cotiza con su cantidad', function (): void {
    ['coordination' => $coordination, 'labs' => $medications, 'quote' => $quote] = qieScenario('medication');
    $keys = ['medication:'.$medications[0]->id, 'medication:'.$medications[1]->id];

    expect(QuoteItemsEditor::search($coordination, $quote, 'ibuprofeno 400', $keys))->toHaveKey(QuoteItemsEditor::OPTION_MANUAL.'IBUPROFENO 400')
        ->and(fn () => QuoteItemsEditor::rowFor($coordination, $quote, QuoteItemsEditor::OPTION_MANUAL.'IBUPROFENO 400', $keys, ['quantity' => 3, 'indications' => ' ']))->toThrow(ServiceOrderFlowException::class, 'indicaciones')
        ->and(fn () => QuoteItemsEditor::rowFor($coordination, $quote, QuoteItemsEditor::OPTION_MANUAL.'IBUPROFENO 400', $keys, ['quantity' => 0, 'indications' => 'Cada 8 horas']))->toThrow(ServiceOrderFlowException::class, 'cantidad');

    $row = QuoteItemsEditor::rowFor($coordination, $quote, QuoteItemsEditor::OPTION_MANUAL.'IBUPROFENO 400', $keys, ['quantity' => 3, 'indications' => 'Cada 8 horas', 'duration' => 5]);
    $existing = QuoteItemsEditor::rowFor($coordination, $quote, 'medication:'.$medications[2]->id, $keys);

    // Uno de la coordinación llega con la cantidad recetada.
    expect($existing['quantity'])->toBe(2);

    expect(CoordinationServiceQuoteManager::updatePendingQuote($quote, $coordination, qieData($quote, [
        ['key' => $keys[0], 'unit_price_usd' => 10, 'profit_percentage' => 10, 'quantity' => 2],
        [...$row, 'unit_price_usd' => 2, 'profit_percentage' => 50],
    ])))->toBeTrue();

    $created = TelemedicinePatientMedications::query()->where('operation_coordination_service_id', $coordination->id)->where('medicine', 'IBUPROFENO 400')->sole();

    // 2 × 11 + 3 × 3 = 31 USD.
    expect((float) $quote->refresh()->total)->toBe(31.0)
        ->and($created->only(['indications', 'quantity', 'duration', 'status']))->toEqual(['indications' => 'Cada 8 horas', 'quantity' => 3, 'duration' => 5, 'status' => 'EN GESTION'])
        ->and(collect($quote->items)->firstWhere('key', 'medication:'.$created->id)['quantity'])->toBe(3)
        ->and($medications[1]->refresh()->status)->toBe('PENDIENTE');
});

it('una cotización de cortesía o de un servicio principal no crea ítems nuevos', function (): void {
    ['coordination' => $coordination, 'labs' => $labs, 'quote' => $quote] = qieScenario();
    $catalog = qieCatalogLab();

    $quote->forceFill(['is_courtesy' => true])->save();

    expect(QuoteItemsEditor::allowsNewItems($coordination, $quote))->toBeFalse()
        ->and(QuoteItemsEditor::search($coordination, $quote, (string) $catalog->name, []))->not->toHaveKey(QuoteItemsEditor::OPTION_CATALOG.'lab:'.$catalog->id)
        ->and(fn () => QuoteItemsEditor::rowFor($coordination, $quote, QuoteItemsEditor::OPTION_CATALOG.'lab:'.$catalog->id, []))->toThrow(ServiceOrderFlowException::class, 'no se pueden crear');

    $quote->forceFill(['is_courtesy' => false, 'type_service' => 'URGEN CARE'])->save();

    expect(QuoteItemsEditor::allowsNewItems($coordination, $quote))->toBeFalse();
});

it('la modal de edición muestra «Agregar ítem», deja quitar filas y guarda', function (): void {
    ['coordination' => $coordination, 'labs' => $labs, 'quote' => $quote] = qieScenario();

    $page = Livewire::test(ManageCoordinationServiceQuotes::class, ['record' => $coordination->getKey()])
        ->mountAction('editPendingQuote', ['quoteId' => $quote->id])
        ->assertActionMounted('editPendingQuote')
        ->assertMountedActionModalSee('Agregar ítem a la cotización')
        ->assertMountedActionModalSee('Agregar a la cotización');

    $lines = $page->get('mountedActions.0.data.edit_quote_line_items');
    $keep = collect($lines)->filter(fn (array $line): bool => $line['key'] === 'lab:'.$labs[0]->id)->all();

    $page->set('mountedActions.0.data.edit_quote_line_items', $keep)
        ->callMountedAction()
        ->assertHasNoErrors();

    expect(collect($quote->refresh()->items)->pluck('key')->all())->toBe(['lab:'.$labs[0]->id])
        ->and($labs[1]->refresh()->status)->toBe('PENDIENTE');
});

it('el botón «Agregar a la cotización» suma la fila en la modal', function (): void {
    ['coordination' => $coordination, 'labs' => $labs, 'quote' => $quote] = qieScenario();

    $page = Livewire::test(ManageCoordinationServiceQuotes::class, ['record' => $coordination->getKey()])
        ->mountAction('editPendingQuote', ['quoteId' => $quote->id])
        ->set('mountedActions.0.data.edit_quote_add_item', 'lab:'.$labs[2]->id)
        ->callAction(\Filament\Actions\Testing\TestAction::make('addQuoteLine')->schemaComponent('editQuoteAddItemActions'));

    $keys = collect($page->get('mountedActions.0.data.edit_quote_line_items'))->pluck('key')->all();

    expect($keys)->toContain('lab:'.$labs[2]->id)
        ->and($page->get('mountedActions.0.data.edit_quote_add_item'))->toBeNull();
});
