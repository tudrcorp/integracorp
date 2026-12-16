<?php

declare(strict_types=1);

use App\Filament\Operations\Resources\TelemedicinePatients\Pages\RegisterRetailServices;
use App\Models\DoctorNurse;
use App\Models\ObservationCase;
use App\Models\OperationCoordinationService;
use App\Models\OperationMedicationInvoice;
use App\Models\OperationQuoteGenerator;
use App\Models\OperationServiceOrder;
use App\Models\Supplier;
use App\Models\TelemedicineInventoryShortage;
use App\Models\TelemedicineListLaboratory;
use App\Models\TelemedicineListSpecialist;
use App\Models\TelemedicinePatient;
use App\Models\TelemedicinePatientMedications;
use App\Models\User;
use App\Services\Farmadoc\FarmadocBranchesClient;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\Operations\RetailFarmadocMedications;
use App\Support\Operations\RetailServiceQuote;
use App\Support\Operations\RetailServiceProviderCatalog;
use App\Support\Operations\RetailServiceRegistration;
use App\Support\Operations\RetailServiceRegistrationException;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Once;
use Livewire\Livewire;

uses(Tests\TestCase::class);

/*
 * Medicamentos del Inventario TDG en el registro RETAIL. Farmadoc se simula con Http::fake en una
 * sucursal ficticia; las cachés de sucursales se respaldan y se restauran. Escribe casos y
 * coordinaciones: transacción revertida obligatoria (CLAUDE.md §0.2).
 */
const RETAIL_FD_BRANCH = 990101;

const RETAIL_FD_BCV_KEY = 'bcv-official-rate:cached';

function retailFdForgetCaches(): void
{
    FarmadocBranchesClient::forget();
    Cache::forget(FarmadocBranchesClient::STALE_CACHE_KEY);

    foreach ([RETAIL_FD_BRANCH, RETAIL_FD_BRANCH + 1] as $branch) {
        Cache::forget(FarmadocMeneGrandeInventoryClient::CACHE_KEY.'.'.$branch);
        Cache::forget(FarmadocMeneGrandeInventoryClient::STALE_CACHE_KEY.'.'.$branch);
    }

    Once::flush();
}

function retailFdPatient(): TelemedicinePatient
{
    $patient = TelemedicinePatient::query()->whereNull('supplier_id')->orderByDesc('id')->first();

    if (! $patient instanceof TelemedicinePatient) {
        test()->markTestSkipped('La base no tiene pacientes de telemedicina sin proveedor.');
    }

    return $patient;
}

function retailFdSupplierKey(): string
{
    $id = Supplier::query()->where('gestion_integracorp', false)->orderBy('id')->value('id');

    if ($id === null) {
        test()->markTestSkipped('La base no tiene proveedores jurídicos.');
    }

    return RetailServiceProviderCatalog::key(RetailServiceProviderCatalog::TYPE_SUPPLIER, (int) $id);
}

function retailFdAnalyst(): User
{
    $user = User::factory()->create([
        'email' => 'qa.retail.fd.'.uniqid().'@tudrencasa.com',
        'status' => 'ACTIVO',
        'departament' => ['SUPERADMIN', 'OPERACIONES'],
        'supplier_id' => null,
        'is_proveedor_amd' => false,
    ]);

    test()->actingAs($user);

    return $user;
}

beforeEach(function (): void {
    DB::beginTransaction();
    Filament::setCurrentPanel('operations');
    config(['services.farmadoc.base_url' => 'https://farmadoc.test', 'services.farmadoc.mene_grande_token' => 'token-de-prueba']);
    $this->branchCacheBackup = [
        FarmadocBranchesClient::CACHE_KEY => Cache::get(FarmadocBranchesClient::CACHE_KEY),
        FarmadocBranchesClient::STALE_CACHE_KEY => Cache::get(FarmadocBranchesClient::STALE_CACHE_KEY),
        RETAIL_FD_BCV_KEY => Cache::get(RETAIL_FD_BCV_KEY),
    ];
    // Tasa BCV fija: los montos en Bs se pueden afirmar y la prueba no consulta la API.
    Cache::put(RETAIL_FD_BCV_KEY, 40.0, now()->addMinutes(10));
    Storage::fake('public');
    retailFdForgetCaches();

    Http::fake([
        'farmadoc.test/api/external/visible-branches*' => Http::response([
            'origin' => ['name' => 'LAS DELICIAS'],
            'data' => [
                ['id' => RETAIL_FD_BRANCH, 'name' => 'SUCURSAL QA TDG', 'city' => 'MARACAIBO', 'inventory' => true, 'orders' => true],
            ],
        ]),
        'farmadoc.test/api/external/inventory/mene-grande*' => Http::response([
            'branch' => ['id' => RETAIL_FD_BRANCH, 'name' => 'SUCURSAL QA TDG'],
            'data' => [
                ['inventory_id' => 601, 'product_id' => 9101, 'code' => '7591519004144', 'name' => 'Acetaminofen 500mg 10 tab', 'category' => 'Medicamentos', 'active_ingredients' => ['Acetaminofen'], 'quantity' => 3, 'available_quantity' => 3, 'sale_price' => 1.5, 'sale_price_with_vat' => 1.5],
                ['inventory_id' => 602, 'product_id' => 9102, 'code' => '7592806121018', 'name' => 'Acetoben 100mg/5ml', 'category' => 'Medicamentos', 'active_ingredients' => ['Guaifenesina'], 'quantity' => 0, 'available_quantity' => 0],
                ['inventory_id' => 603, 'product_id' => 9103, 'code' => '7590000000001', 'name' => 'Aceite 1L', 'category' => 'Alimentos', 'quantity' => 9, 'available_quantity' => 9],
            ],
        ]),
    ]);
});

afterEach(function (): void {
    retailFdForgetCaches();

    foreach ($this->branchCacheBackup ?? [] as $key => $value) {
        $value === null ? Cache::forget($key) : Cache::put($key, $value, now()->addHours(24));
    }

    DB::rollBack();
});

it('lista los medicamentos de la sucursal y busca por código de barras, nombre o principio activo', function (): void {
    $acetaminofen = 'fd:601:9101:ACETAMINOFEN 500MG 10 TAB';
    $acetoben = 'fd:602:9102:ACETOBEN 100MG/5ML';

    expect(RetailFarmadocMedications::branchOptions())->toBe([RETAIL_FD_BRANCH => 'SUCURSAL QA TDG · MARACAIBO'])
        ->and(RetailFarmadocMedications::defaultBranch())->toBe(RETAIL_FD_BRANCH)
        ->and(RetailFarmadocMedications::options(null))->toBe([])
        ->and(RetailFarmadocMedications::options(RETAIL_FD_BRANCH))->toBe([
            $acetaminofen => 'ACETAMINOFEN 500MG 10 TAB · Cód. 7591519004144 · Disponible: 3',
            $acetoben => 'ACETOBEN 100MG/5ML · GUAIFENESINA · Cód. 7592806121018 · Sin existencia',
        ])
        ->and(array_keys(RetailFarmadocMedications::search(RETAIL_FD_BRANCH, '7591519004144')))->toBe([$acetaminofen])
        ->and(array_keys(RetailFarmadocMedications::search(RETAIL_FD_BRANCH, '2806121')))->toBe([$acetoben])
        ->and(array_keys(RetailFarmadocMedications::search(RETAIL_FD_BRANCH, 'acetamin')))->toContain($acetaminofen)
        ->and(array_keys(RetailFarmadocMedications::search(RETAIL_FD_BRANCH, 'guaifenesina')))->toContain($acetoben)
        ->and(RetailFarmadocMedications::search(RETAIL_FD_BRANCH, '7590000000001'))->toBe([])
        ->and(RetailFarmadocMedications::search(RETAIL_FD_BRANCH, 'ibuprofeno 400'))->toBe(['manual:IBUPROFENO 400' => '➕ Agregar «IBUPROFENO 400» (no está en el inventario)'])
        ->and(RetailFarmadocMedications::label(RETAIL_FD_BRANCH, 'manual:IBUPROFENO 400'))->toBe('IBUPROFENO 400 · Escrito a mano')
        ->and(RetailFarmadocMedications::label(RETAIL_FD_BRANCH, $acetaminofen))->toContain('Disponible: 3')
        ->and(RetailFarmadocMedications::name($acetaminofen))->toBe('ACETAMINOFEN 500MG 10 TAB')
        ->and(RetailFarmadocMedications::name('manual:IBUPROFENO 400'))->toBe('IBUPROFENO 400')
        ->and(RetailFarmadocMedications::name('Ibuprofeno 400'))->toBe('IBUPROFENO 400')
        ->and(RetailFarmadocMedications::name(null))->toBe('');
});

it('avisa sin bloquear cuando se pide más de lo disponible', function (): void {
    expect(RetailFarmadocMedications::referencePrice(RETAIL_FD_BRANCH, 'fd:601:9101:ACETAMINOFEN 500MG 10 TAB'))->toBe(1.5)
        ->and(RetailFarmadocMedications::referencePrice(RETAIL_FD_BRANCH, 'fd:602:9102:ACETOBEN 100MG/5ML'))->toBeNull()
        ->and(RetailFarmadocMedications::referencePrice(RETAIL_FD_BRANCH, 'manual:IBUPROFENO 400'))->toBeNull();

    expect(RetailFarmadocMedications::stockWarnings(RETAIL_FD_BRANCH, [
        ['name' => 'fd:601:9101:ACETAMINOFEN 500MG 10 TAB', 'quantity' => 5],
        ['name' => 'fd:602:9102:ACETOBEN 100MG/5ML', 'quantity' => 1],
        ['name' => 'manual:IBUPROFENO 400', 'quantity' => 50],
    ]))->toBe([
        '«ACETAMINOFEN 500MG 10 TAB»: pide 5 y hay 3 disponibles.',
        '«ACETOBEN 100MG/5ML»: sin existencia en la sucursal.',
    ])->and(RetailFarmadocMedications::stockWarnings(RETAIL_FD_BRANCH, [['name' => 'fd:601:9101:ACETAMINOFEN 500MG 10 TAB', 'quantity' => 3]]))->toBe([]);

    $input = RetailServiceRegistration::normalize([
        'medications_branch_id' => RETAIL_FD_BRANCH,
        'medications' => [['name' => 'fd:601:9101:ACETAMINOFEN 500MG 10 TAB', 'quantity' => 5, 'profit_percentage' => 20, 'indications' => 'Cada 8 horas']],
        'medications_provider' => retailFdSupplierKey(),
        'invoice_payer' => 'OTRO',
        'invoice_name' => 'Pagador QA',
    ]);

    expect($input['categories']['medications']['rows'][0])->toMatchArray([
        'name' => 'ACETAMINOFEN 500MG 10 TAB',
        'quantity' => 5,
        'farmadoc' => ['branch_id' => RETAIL_FD_BRANCH, 'branch_name' => 'SUCURSAL QA TDG', 'inventory_id' => 601, 'product_id' => 9101],
        'unit_cost' => 1.5,
        'percentage' => 20.0,
        'shortage' => ['reason' => 'EXISTENCIA_INSUFICIENTE', 'existence' => 3, 'branch_name' => 'SUCURSAL QA TDG'],
    ])->and($input['quote'])->toMatchArray(['bcv_rate' => 40.0, 'skip_reason' => null]);
});

it('exige la sucursal y que el producto sea de ella; lo escrito a mano no la necesita', function (array $data, ?string $field): void {
    $data['medications_provider'] = retailFdSupplierKey();
    $data['invoice_payer'] = 'OTRO';
    $data['invoice_name'] = 'Pagador QA';
    $data['medications'][0] += ['unit_cost' => 2, 'profit_percentage' => 10];

    if ($field === null) {
        expect(RetailServiceRegistration::normalize($data)['categories']['medications']['rows'][0]['farmadoc'])->toBeNull();

        return;
    }

    try {
        RetailServiceRegistration::normalize($data);
        test()->fail('Debió rechazar el registro.');
    } catch (RetailServiceRegistrationException $exception) {
        expect($exception->errors)->toHaveKey($field);
    }
})->with([
    'producto sin sucursal' => [['medications' => [['name' => 'fd:601:9101:ACETAMINOFEN 500MG 10 TAB', 'quantity' => 1, 'indications' => 'Cada 8 horas']]], 'medications_branch_id'],
    'producto de otra sucursal' => [['medications_branch_id' => RETAIL_FD_BRANCH, 'medications' => [['name' => 'fd:777:1:OTRO', 'quantity' => 1, 'indications' => 'Cada 8 horas']]], 'medications'],
    'escrito a mano sin sucursal' => [['medications' => [['name' => 'manual:IBUPROFENO 400', 'quantity' => 1, 'indications' => 'Cada 8 horas']]], null],
    'nombre suelto (registros anteriores)' => [['medications' => [['name' => 'Ibuprofeno 400', 'quantity' => 1, 'indications' => 'Cada 8 horas']]], null],
]);

it('la página registra, crea la cotización con costo, utilidad y Bs, deja las fallas y la aprueba con su orden', function (): void {
    retailFdAnalyst();
    $patient = retailFdPatient();
    $supplierKey = retailFdSupplierKey();

    $page = Livewire::test(RegisterRetailServices::class, ['record' => $patient->getKey()])
        ->assertOk()
        ->assertSee('Sucursal del Inventario TDG')
        ->assertDontSee('Factura a nombre de')
        ->assertSet('data.medications_branch_id', RETAIL_FD_BRANCH)
        ->set('data.medications', [
            // Costo en blanco: se cotiza con el de Farmadoc (1,50).
            'a' => ['name' => 'fd:601:9101:ACETAMINOFEN 500MG 10 TAB', 'quantity' => 5, 'unit_cost' => null, 'profit_percentage' => 20, 'duration' => 3, 'indications' => '1 tableta cada 8 horas'],
            'b' => ['name' => 'manual:IBUPROFENO 400', 'quantity' => 2, 'unit_cost' => 2, 'profit_percentage' => 10, 'duration' => null, 'indications' => 'Si hay dolor'],
        ])
        ->assertSee('pide 5 y hay 3 disponibles')
        ->assertSee('Ref. Farmadoc')
        ->assertSee('$ 13,40')
        ->assertSee('Bs 536,00')
        ->call('register')
        ->assertHasErrors(['data.medications_provider']);

    $page->set('data.medications_provider', $supplierKey)
        ->assertSee('Cotizaciones y factura')
        ->assertSee('Factura a nombre de')
        ->set('data.invoice_payer', 'OTRO')
        ->set('data.invoice_name', 'Empresa QA')
        ->assertSee('Sin RIF o sin dirección')
        ->call('register')
        ->assertHasNoErrors()
        ->assertNoRedirect()
        ->assertSet('data.medications', [])
        ->assertSee('¿Desea aprobar la cotización y generar la orden de servicio ahora?');

    $pending = $page->get('pendingQuotes')[0];
    $quote = OperationQuoteGenerator::query()->findOrFail($pending['id']);
    $coordination = OperationCoordinationService::query()->findOrFail($quote->operation_coordination_service_id);
    $medications = TelemedicinePatientMedications::query()->where('operation_coordination_service_id', $coordination->id)->get()->keyBy('medicine');

    // 5 × (1,50 + 20 %) + 2 × (2,00 + 10 %) = 9,00 + 4,40 = 13,40 USD; × 40 = 536 Bs.
    expect($quote->status)->toBe(OperationQuoteGenerator::STATUS_PENDING)
        ->and((float) $quote->total)->toBe(13.4)
        ->and((float) $quote->costo_dolares)->toBe(11.5)
        ->and((float) $quote->costo_bolivares)->toBe(536.0)
        ->and((int) $quote->supplier_id)->toBe((int) explode(':', $supplierKey)[1])
        ->and((bool) $quote->generates_invoice)->toBeTrue()
        ->and($quote->only(['invoice_payer_type', 'invoice_payer_name', 'invoice_payer_identification', 'invoice_payer_address']))->toBe(['invoice_payer_type' => 'OTRO', 'invoice_payer_name' => 'EMPRESA QA', 'invoice_payer_identification' => null, 'invoice_payer_address' => null])
        ->and(collect($quote->items)->pluck('unit_price_usd', 'label')->all())->toEqual(['ACETAMINOFEN 500MG 10 TAB' => 1.5, 'IBUPROFENO 400' => 2.0])
        ->and($pending['missing'])->toBe(['RIF o cédula', 'dirección'])
        ->and($coordination->status)->toBe('EN GESTION')
        ->and($medications->every(fn (TelemedicinePatientMedications $medication): bool => $medication->status === 'EN GESTION'))->toBeTrue()
        ->and($medications['ACETAMINOFEN 500MG 10 TAB']->only(['farmadoc_branch_id', 'farmadoc_inventory_id', 'farmadoc_product_id']))->toEqual(['farmadoc_branch_id' => RETAIL_FD_BRANCH, 'farmadoc_inventory_id' => 601, 'farmadoc_product_id' => 9101])
        ->and(TelemedicineInventoryShortage::query()->where('telemedicine_case_id', $coordination->telemedicine_case_id)->orderBy('medicine')->get(['medicine', 'reason', 'existence', 'requested_quantity'])->toArray())->toBe([
            ['medicine' => 'ACETAMINOFEN 500MG 10 TAB', 'reason' => 'EXISTENCIA_INSUFICIENTE', 'existence' => 3, 'requested_quantity' => 5],
            ['medicine' => 'IBUPROFENO 400', 'reason' => 'NO_EXISTE', 'existence' => null, 'requested_quantity' => 2],
        ])
        ->and(ObservationCase::query()->where('telemedicine_case_id', $coordination->telemedicine_case_id)->value('description'))->toContain('[Inventario TDG: SUCURSAL QA TDG]', 'pendiente por aprobar', 'Fallas de inventario registradas: 2');

    $page->call('approveRetailQuotes')->assertRedirect();

    $quote->refresh();
    $order = OperationServiceOrder::query()->findOrFail($quote->operation_service_order_id);
    $invoice = OperationMedicationInvoice::query()->findOrFail($quote->operation_medication_invoice_id);

    expect($quote->status)->toBe(OperationQuoteGenerator::STATUS_APPROVED)
        ->and((int) $order->operation_coordination_service_id)->toBe((int) $coordination->id)
        ->and($invoice->only(['payer_type', 'payer_name', 'payer_address']))->toBe(['payer_type' => 'OTRO', 'payer_name' => 'EMPRESA QA', 'payer_address' => null])
        ->and($page->get('pendingQuotes'))->toBe([]);

    // Un segundo intento sobre la misma cotización no aprueba ni crea otra orden.
    expect(fn () => RetailServiceQuote::approve($quote->id, auth()->user()))->toThrow(RuntimeException::class, 'ya tiene su orden');
});

it('«No, solo la cotización» la deja pendiente y lleva al cuadro de servicios', function (): void {
    retailFdAnalyst();

    $page = Livewire::test(RegisterRetailServices::class, ['record' => retailFdPatient()->getKey()])
        ->set('data.medications', ['a' => ['name' => 'manual:IBUPROFENO 400', 'quantity' => 1, 'unit_cost' => 3, 'profit_percentage' => 0, 'indications' => 'Si hay dolor']])
        ->set('data.medications_provider', retailFdSupplierKey())
        ->set('data.invoice_payer', 'OTRO')
        ->set('data.invoice_name', 'Empresa QA')
        ->set('data.invoice_identification', 'J-12345678-9')
        ->set('data.invoice_address', 'Maracaibo')
        ->call('register')
        ->assertHasNoErrors();

    $quoteId = $page->get('pendingQuotes')[0]['id'];

    expect($page->get('pendingQuotes')[0]['missing'])->toBe([]);

    $page->call('keepRetailQuotes')->assertRedirect();

    expect(OperationQuoteGenerator::query()->whereKey($quoteId)->value('status'))->toBe(OperationQuoteGenerator::STATUS_PENDING)
        ->and(OperationQuoteGenerator::query()->whereKey($quoteId)->value('operation_service_order_id'))->toBeNull()
        ->and($page->get('pendingQuotes'))->toBe([]);
});

it('valida costo, utilidad y pagador de la factura', function (array $row, array $invoice, string $field, string $message): void {
    try {
        RetailServiceRegistration::normalize([
            'medications_branch_id' => RETAIL_FD_BRANCH,
            'medications' => [['quantity' => 1, 'indications' => 'Cada 8 horas', ...$row]],
            'medications_provider' => retailFdSupplierKey(),
            ...$invoice,
        ]);
        test()->fail('Debió rechazar el registro.');
    } catch (RetailServiceRegistrationException $exception) {
        expect($exception->errors)->toHaveKey($field)
            ->and($exception->getMessage())->toContain($message);
    }
})->with([
    'costo no numérico' => [['name' => 'manual:IBUPROFENO 400', 'unit_cost' => 'abc', 'profit_percentage' => 10], ['invoice_payer' => 'OTRO', 'invoice_name' => 'Pagador QA'], 'medications', 'costo unitario'],
    'costo sobre el máximo' => [['name' => 'fd:602:9102:ACETOBEN 100MG/5ML', 'unit_cost' => 2000000, 'profit_percentage' => 10], ['invoice_payer' => 'OTRO', 'invoice_name' => 'Pagador QA'], 'medications', 'costo unitario'],
    'costo negativo' => [['name' => 'manual:IBUPROFENO 400', 'unit_cost' => -1, 'profit_percentage' => 10], ['invoice_payer' => 'OTRO', 'invoice_name' => 'Pagador QA'], 'medications', 'mayor que 0'],
    'utilidad negativa' => [['name' => 'manual:IBUPROFENO 400', 'unit_cost' => 2, 'profit_percentage' => -5], ['invoice_payer' => 'OTRO', 'invoice_name' => 'Pagador QA'], 'medications', '% de utilidad'],
    'indicaciones en blanco' => [['name' => 'manual:IBUPROFENO 400', 'unit_cost' => 2, 'profit_percentage' => 10, 'indications' => ' '], ['invoice_payer' => 'OTRO', 'invoice_name' => 'Pagador QA'], 'medications', 'indicaciones'],
    'utilidad fuera de rango' => [['name' => 'manual:IBUPROFENO 400', 'unit_cost' => 2, 'profit_percentage' => 100000], ['invoice_payer' => 'OTRO', 'invoice_name' => 'Pagador QA'], 'medications', '% de utilidad'],
    'sin pagador' => [['name' => 'manual:IBUPROFENO 400', 'unit_cost' => 2, 'profit_percentage' => 10], [], 'invoice_payer', 'a nombre de quién'],
    'otro pagador sin nombre' => [['name' => 'manual:IBUPROFENO 400', 'unit_cost' => 2, 'profit_percentage' => 10], ['invoice_payer' => 'OTRO', 'invoice_name' => ' '], 'invoice_name', 'razón social'],
]);

it('sin proveedor jurídico registra igual, sin cotización automática y con el motivo', function (): void {
    $doctorNurseId = DoctorNurse::query()->orderBy('id')->value('id');

    if ($doctorNurseId === null) {
        test()->markTestSkipped('La base no tiene proveedores naturales.');
    }

    $input = RetailServiceRegistration::normalize([
        'medications' => [['name' => 'manual:IBUPROFENO 400', 'quantity' => 1, 'unit_cost' => 2, 'profit_percentage' => 10, 'indications' => 'Cada 8 horas']],
        'medications_provider' => RetailServiceProviderCatalog::key(RetailServiceProviderCatalog::TYPE_DOCTOR_NURSE, (int) $doctorNurseId),
        'invoice_payer' => 'OTRO',
        'invoice_name' => 'Pagador QA',
    ]);

    // Sin servicios cotizables no se pide la factura ni la tasa: se cotiza luego desde «Gestionar servicio».
    expect($input['quote'])->toBeNull();
});

it('«Otro pagador» se factura sin dirección y tiene su etiqueta', function (): void {
    expect(OperationMedicationInvoice::payerLabel('OTRO'))->toBe('Otro pagador')
        ->and(OperationMedicationInvoice::payerOptions())->not->toHaveKey('OTRO')
        ->and(file_get_contents(app_path('Support/Operations/QuoteInvoiceIssuer.php')))->toContain('$addressRequired = $quote->invoice_payer_type !== OperationMedicationInvoice::PAYER_OTHER');
});

it('al cambiar de sucursal quita lo elegido de la anterior y conserva lo escrito a mano', function (): void {
    retailFdAnalyst();

    Livewire::test(RegisterRetailServices::class, ['record' => retailFdPatient()->getKey()])
        ->set('data.medications', [
            'a' => ['name' => 'fd:601:9101:ACETAMINOFEN 500MG 10 TAB', 'quantity' => 1, 'profit_percentage' => 10, 'indications' => 'Diaria'],
            'b' => ['name' => 'manual:IBUPROFENO 400', 'quantity' => 1, 'unit_cost' => 2, 'profit_percentage' => 10, 'indications' => 'Diaria'],
        ])
        ->set('data.medications_branch_id', null)
        ->assertSet('data.medications.a.name', null)
        ->assertSet('data.medications.b.name', 'manual:IBUPROFENO 400');
});

it('todo el retail se cotiza: servicio principal y laboratorios con proveedor jurídico; el especialista natural queda sin cotización', function (): void {
    retailFdAnalyst();
    $doctorNurseId = DoctorNurse::query()->orderBy('id')->value('id');

    if ($doctorNurseId === null) {
        test()->markTestSkipped('La base no tiene proveedores naturales.');
    }

    $supplierKey = retailFdSupplierKey();
    $lab = (string) TelemedicineListLaboratory::query()->orderBy('name')->value('name');
    $specialist = (string) TelemedicineListSpecialist::query()->orderBy('name')->value('name');

    $page = Livewire::test(RegisterRetailServices::class, ['record' => retailFdPatient()->getKey()])
        ->set('data.services', ['URGEN CARE'])
        ->set('data.service_providers.urgen_care', $supplierKey)
        ->set('data.service_prices.urgen_care', ['unit_cost' => 50, 'profit_percentage' => 20])
        ->set('data.labs', ['a' => ['name' => $lab, 'unit_cost' => null, 'profit_percentage' => 10]])
        ->set('data.labs_provider', $supplierKey)
        ->set('data.specialists', ['a' => ['name' => $specialist]])
        ->set('data.specialists_provider', RetailServiceProviderCatalog::key(RetailServiceProviderCatalog::TYPE_DOCTOR_NURSE, (int) $doctorNurseId))
        ->assertSee('Cotizaciones y factura')
        ->assertSee('$ 60,00')
        ->assertSee('Este proveedor no es jurídico')
        // El laboratorio sin costo no bloquea: la vista previa avisa que sus precios quedan por completar.
        ->assertSee('Precios por completar');

    // 60 (urgen care) + 22 (laboratorio) = 82 USD; × 40 = 3.280 Bs.
    $page->set('data.labs.a.unit_cost', 20)
        ->assertSee('$ 82,00')
        ->assertSee('Bs 3.280,00')
        ->set('data.invoice_payer', 'OTRO')
        ->set('data.invoice_name', 'Empresa QA')
        ->call('register')
        ->assertHasNoErrors()
        ->assertNoRedirect()
        ->assertSee('Aprobar solo esta')
        ->assertSee('Sin cotización automática');

    $pending = collect($page->get('pendingQuotes'))->keyBy('service');
    $serviceQuote = OperationQuoteGenerator::query()->findOrFail($pending->except('Laboratorios')->first()['id']);
    $labQuote = OperationQuoteGenerator::query()->findOrFail($pending['Laboratorios']['id']);

    expect($pending)->toHaveCount(2)
        ->and($page->get('unquotedServices'))->toHaveCount(1)
        ->and($page->get('unquotedServices')[0]['service'])->toBe('Consultas con especialista')
        ->and((float) $serviceQuote->total)->toBe(60.0)
        ->and($serviceQuote->type_service)->toBe('URGEN CARE')
        ->and((bool) $serviceQuote->generates_invoice)->toBeFalse()
        ->and((float) $labQuote->total)->toBe(22.0)
        ->and($labQuote->type_service)->toBe('LABORATORIOS')
        ->and((bool) $labQuote->generates_invoice)->toBeTrue()
        ->and($labQuote->invoice_payer_name)->toBe('EMPRESA QA')
        ->and(OperationCoordinationService::query()->whereKey($labQuote->operation_coordination_service_id)->value('status'))->toBe('EN GESTION');

    // Aprueba solo el laboratorio: se queda en la página con la otra pendiente.
    $page->call('approveRetailQuote', $labQuote->id)->assertNoRedirect();

    expect($labQuote->refresh()->status)->toBe(OperationQuoteGenerator::STATUS_APPROVED)
        ->and($labQuote->operation_service_order_id)->not->toBeNull()
        ->and($labQuote->operation_medication_invoice_id)->not->toBeNull()
        ->and(array_column($page->get('pendingQuotes'), 'id'))->toBe([$serviceQuote->id]);

    // «Sí, aprobar todas» con la que falta: dos órdenes en total, vuelve al cuadro del caso.
    $page->call('approveRetailQuotes')->assertRedirect();

    expect($serviceQuote->refresh()->status)->toBe(OperationQuoteGenerator::STATUS_APPROVED)
        ->and($serviceQuote->operation_service_order_id)->not->toBeNull()
        ->and($serviceQuote->operation_medication_invoice_id)->toBeNull()
        // El ítem de la orden de un servicio principal es el propio servicio (antes quedaba sin nombre y fallaba).
        ->and(DB::table('operation_service_order_items')->where('operation_service_order_id', $serviceQuote->operation_service_order_id)->pluck('item_name')->all())->toBe(['URGEN CARE'])
        ->and($page->get('pendingQuotes'))->toBe([]);

    // Un segundo intento no aprueba dos veces.
    expect(fn () => RetailServiceQuote::approve($labQuote->id, auth()->user()))->toThrow(RuntimeException::class, 'ya tiene su orden');
});

it('el costo y el % de utilidad son opcionales al registrar, pero si se escriben se validan ítem por ítem', function (): void {
    $doctorNurseId = DoctorNurse::query()->orderBy('id')->value('id');
    $lab = (string) TelemedicineListLaboratory::query()->orderBy('name')->value('name');

    if ($doctorNurseId !== null) {
        $input = RetailServiceRegistration::normalize([
            'labs' => [['name' => $lab]],
            'labs_provider' => RetailServiceProviderCatalog::key(RetailServiceProviderCatalog::TYPE_DOCTOR_NURSE, (int) $doctorNurseId),
        ]);

        expect($input['quote'])->toBeNull()
            ->and($input['categories']['labs']['rows'][0]['name'])->toBe($lab);
    }

    expect(fn () => RetailServiceRegistration::normalize(['labs' => [['name' => $lab, 'unit_cost' => 'abc', 'profit_percentage' => 10]], 'labs_provider' => retailFdSupplierKey(), 'invoice_payer' => 'OTRO', 'invoice_name' => 'Pagador QA']))
        ->toThrow(RetailServiceRegistrationException::class, 'costo unitario')
        ->and(fn () => RetailServiceRegistration::normalize(['labs' => [['name' => $lab, 'unit_cost' => 5, 'profit_percentage' => 10], ['name' => $lab, 'unit_cost' => 5, 'profit_percentage' => 10]], 'labs_provider' => retailFdSupplierKey()]))
        ->toThrow(RetailServiceRegistrationException::class, 'repetido')
        ->and(fn () => RetailServiceRegistration::normalize(['services' => ['URGEN CARE'], 'service_providers' => ['urgen_care' => retailFdSupplierKey()], 'service_prices' => ['urgen_care' => ['unit_cost' => 10, 'profit_percentage' => -1]]]))
        ->toThrow(RetailServiceRegistrationException::class, '% de utilidad');

    // En blanco se acepta: la cotización se crea con los precios por completar.
    $blank = RetailServiceRegistration::normalize([
        'services' => ['URGEN CARE'],
        'service_providers' => ['urgen_care' => retailFdSupplierKey()],
        'service_prices' => ['urgen_care' => ['unit_cost' => '', 'profit_percentage' => null]],
        'labs' => [['name' => $lab]],
        'labs_provider' => retailFdSupplierKey(),
        'invoice_payer' => 'OTRO',
        'invoice_name' => 'Pagador QA',
    ]);

    expect($blank['services'][0]['pricing'])->toBe(['unit_cost' => null, 'percentage' => null])
        ->and($blank['categories']['labs']['rows'][0])->toMatchArray(['unit_cost' => null, 'percentage' => null]);

    // Solo servicios principales: se cotizan sin factura, así que no se pide el pagador.
    $input = RetailServiceRegistration::normalize(['services' => ['URGEN CARE'], 'service_providers' => ['urgen_care' => retailFdSupplierKey()], 'service_prices' => ['urgen_care' => ['unit_cost' => 10, 'profit_percentage' => 5]]]);

    expect($input['services'][0]['pricing'])->toBe(['unit_cost' => 10.0, 'percentage' => 5.0])
        ->and($input['quote'])->toMatchArray(['invoice' => null, 'bcv_rate' => 40.0]);
});

it('con «Otro proveedor» registra los medicamentos sin Inventario TDG, sin fallas y con el costo por completar si falta', function (): void {
    retailFdAnalyst();
    $patient = retailFdPatient();
    $supplierKey = retailFdSupplierKey();

    $page = Livewire::test(RegisterRetailServices::class, ['record' => $patient->getKey()])
        ->assertSet('data.medications_source', RetailServiceRegistration::MEDICATIONS_FROM_TDG)
        ->set('data.medications', [
            'a' => ['name' => 'fd:601:9101:ACETAMINOFEN 500MG 10 TAB', 'quantity' => 5, 'unit_cost' => null, 'profit_percentage' => 20, 'indications' => 'Cada 8 horas'],
            'b' => ['name' => 'manual:IBUPROFENO 400', 'quantity' => 2, 'unit_cost' => 2, 'profit_percentage' => 10, 'indications' => 'Si hay dolor'],
        ])
        ->set('data.medications_source', RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER)
        // Lo del Inventario TDG se quita; lo escrito a mano se conserva.
        ->assertSet('data.medications.a.name', null)
        ->assertSet('data.medications.b.name', 'manual:IBUPROFENO 400')
        ->assertDontSee('Sucursal del Inventario TDG')
        ->assertSee('No salen del Inventario TDG');

    $page->set('data.medications.a', ['name' => 'manual:AMOXICILINA 500', 'quantity' => 3, 'unit_cost' => null, 'profit_percentage' => 10, 'indications' => 'Cada 12 horas'])
        ->set('data.medications_provider', $supplierKey)
        ->set('data.invoice_payer', 'OTRO')
        ->set('data.invoice_name', 'Empresa QA')
        ->assertSee('Precios por completar')
        ->call('register')
        ->assertHasNoErrors()
        ->assertSee('Completar precios')
        ->assertDontSee('Sí, aprobar');

    $pending = $page->get('pendingQuotes')[0];
    $quote = OperationQuoteGenerator::query()->findOrFail($pending['id']);
    $medications = TelemedicinePatientMedications::query()->where('operation_coordination_service_id', $quote->operation_coordination_service_id)->get();

    // La amoxicilina queda sin costo: solo cuenta 2 × (2,00 + 10 %) = 4,40 USD hasta que la editen.
    expect($pending['unpriced'])->toBe(1)
        ->and($page->instance()->approvableQuoteIds())->toBe([])
        ->and((float) $quote->total)->toBe(4.4)
        ->and($quote->status)->toBe(OperationQuoteGenerator::STATUS_PENDING)
        ->and($medications)->toHaveCount(2)
        ->and($medications->every(fn (TelemedicinePatientMedications $medication): bool => $medication->farmadoc_branch_id === null && $medication->farmadoc_inventory_id === null))->toBeTrue()
        ->and(TelemedicineInventoryShortage::query()->where('telemedicine_case_id', $medications->first()->telemedicine_case_id)->exists())->toBeFalse()
        ->and(ObservationCase::query()->where('telemedicine_case_id', $medications->first()->telemedicine_case_id)->value('description'))->toContain('[Surtidos por otro proveedor: no salen del Inventario TDG]');
});

it('el servidor rechaza productos del Inventario TDG con «Otro proveedor» y un origen desconocido', function (): void {
    $base = [
        'medications_provider' => retailFdSupplierKey(),
        'invoice_payer' => 'OTRO',
        'invoice_name' => 'Pagador QA',
        'medications_branch_id' => RETAIL_FD_BRANCH,
    ];

    $reject = function (array $data, string $field, string $message) use ($base): void {
        try {
            RetailServiceRegistration::normalize([...$base, ...$data]);
            test()->fail('Debió rechazar el registro.');
        } catch (RetailServiceRegistrationException $exception) {
            expect($exception->errors)->toHaveKey($field)
                ->and(implode(' ', (array) $exception->errors[$field]))->toContain($message);
        }
    };

    $reject(['medications_source' => RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER, 'medications' => [['name' => 'fd:601:9101:ACETAMINOFEN 500MG 10 TAB', 'quantity' => 1, 'unit_cost' => 2, 'profit_percentage' => 10, 'indications' => 'Cada 8 horas']]], 'medications', 'es del Inventario TDG');
    $reject(['medications_source' => RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER, 'medications' => [['name' => 'manual:IBUPROFENO 400', 'quantity' => 1, 'unit_cost' => 0, 'profit_percentage' => 10, 'indications' => 'Cada 8 horas']]], 'medications', 'mayor que 0');
    $reject(['medications_source' => 'farmacia', 'medications' => [['name' => 'manual:IBUPROFENO 400', 'quantity' => 1, 'unit_cost' => 2, 'profit_percentage' => 10, 'indications' => 'Cada 8 horas']]], 'medications_source', 'elija de dónde salen');

    $ok = RetailServiceRegistration::normalize([...$base, 'medications_source' => RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER, 'medications' => [['name' => 'manual:IBUPROFENO 400', 'quantity' => 1, 'unit_cost' => 2, 'profit_percentage' => 10, 'indications' => 'Cada 8 horas']]]);

    expect($ok['categories']['medications']['source'])->toBe(RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER)
        ->and($ok['categories']['medications']['rows'][0]['shortage'])->toBeNull()
        ->and($ok['categories']['medications']['rows'][0]['farmadoc'])->toBeNull();
});

it('una cotización con precios por completar no se aprueba hasta editarla; ya completa, sí', function (): void {
    retailFdAnalyst();
    $user = auth()->user();

    $page = Livewire::test(RegisterRetailServices::class, ['record' => retailFdPatient()->getKey()])
        ->set('data.medications_source', RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER)
        ->set('data.medications', ['a' => ['name' => 'manual:IBUPROFENO 400', 'quantity' => 2, 'unit_cost' => null, 'profit_percentage' => null, 'indications' => 'Si hay dolor']])
        ->set('data.medications_provider', retailFdSupplierKey())
        ->set('data.invoice_payer', 'OTRO')
        ->set('data.invoice_name', 'Empresa QA')
        ->call('register')
        ->assertHasNoErrors();

    $pending = $page->get('pendingQuotes')[0];
    $quote = OperationQuoteGenerator::query()->findOrFail($pending['id']);
    $coordination = OperationCoordinationService::query()->findOrFail($quote->operation_coordination_service_id);

    expect((float) $quote->total)->toBe(0.0)
        ->and(collect($quote->items)->pluck('unit_price_usd')->all())->toBe([null])
        ->and($quote->observations)->toContain('Precios por completar en 1 ítem')
        ->and(ObservationCase::query()->where('telemedicine_case_id', $coordination->telemedicine_case_id)->value('description'))->toContain('Precios por completar en 1 ítem')
        ->and($page->instance()->manageQuotesUrl($pending))->toContain('/manage-quotes');

    // Ni el botón de la página ni el servidor la aprueban.
    $page->call('approveRetailQuote', $quote->id);
    expect($quote->refresh()->status)->toBe(OperationQuoteGenerator::STATUS_PENDING)
        ->and(fn () => RetailServiceQuote::approve($quote->id, $user))->toThrow(RuntimeException::class, 'sin precio del proveedor')
        ->and(App\Support\Operations\CoordinationServiceQuoteManager::approvalBlockReason($coordination, $quote))->toContain('sin precio del proveedor');

    // «Ir al caso» la deja pendiente.
    $page->call('keepRetailQuotes')->assertRedirect();

    // Se edita en «Gestionar cotizaciones» con los precios y ya se puede aprobar.
    $data = App\Support\Operations\CoordinationServiceQuoteEditForm::defaults($quote);
    $data['edit_quote_line_items'][0]['unit_price_usd'] = 3;
    $data['edit_quote_line_items'][0]['profit_percentage'] = 10;

    expect(App\Support\Operations\CoordinationServiceQuoteManager::updatePendingQuote($quote, $coordination, $data))->toBeTrue();

    // 2 × (3,00 + 10 %) = 6,60 USD.
    expect((float) $quote->refresh()->total)->toBe(6.6)
        ->and(App\Support\Operations\CoordinationServiceQuoteManager::approvalBlockReason($coordination, $quote))->toBeNull();

    $order = RetailServiceQuote::approve($quote->id, $user);

    expect($order['order_id'])->toBeGreaterThan(0)
        ->and($quote->refresh()->status)->toBe(OperationQuoteGenerator::STATUS_APPROVED);
});

it('con cotizaciones completas e incompletas solo aprueba las completas y avisa de las otras', function (): void {
    retailFdAnalyst();
    $lab = (string) TelemedicineListLaboratory::query()->orderBy('name')->value('name');

    $page = Livewire::test(RegisterRetailServices::class, ['record' => retailFdPatient()->getKey()])
        ->set('data.medications_source', RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER)
        ->set('data.medications', ['a' => ['name' => 'manual:IBUPROFENO 400', 'quantity' => 1, 'unit_cost' => 3, 'profit_percentage' => 0, 'indications' => 'Si hay dolor']])
        ->set('data.medications_provider', retailFdSupplierKey())
        ->set('data.labs', ['l' => ['name' => $lab, 'unit_cost' => null, 'profit_percentage' => null]])
        ->set('data.labs_provider', retailFdSupplierKey())
        ->set('data.invoice_payer', 'OTRO')
        ->set('data.invoice_name', 'Empresa QA')
        ->call('register')
        ->assertHasNoErrors()
        ->assertSee('Sí, aprobar la completa y generar orden')
        ->assertSee('Completar precios');

    $quotes = collect($page->get('pendingQuotes'))->keyBy(fn (array $quote): string => $quote['unpriced'] > 0 ? 'incomplete' : 'complete');

    $page->call('approveRetailQuotes')->assertRedirect();

    expect(OperationQuoteGenerator::query()->whereKey($quotes['complete']['id'])->value('status'))->toBe(OperationQuoteGenerator::STATUS_APPROVED)
        ->and(OperationQuoteGenerator::query()->whereKey($quotes['incomplete']['id'])->value('status'))->toBe(OperationQuoteGenerator::STATUS_PENDING)
        ->and(OperationQuoteGenerator::query()->whereKey($quotes['incomplete']['id'])->value('operation_service_order_id'))->toBeNull();
});

it('al editar una cotización con «Otro pagador» se conserva ese pagador', function (): void {
    $fields = file_get_contents(app_path('Support/Operations/QuoteInvoiceFormFields.php'));
    $manager = file_get_contents(app_path('Support/Operations/CoordinationServiceQuoteManager.php'));

    expect($fields)->toContain("OperationMedicationInvoice::PAYER_OTHER => 'Otro pagador (el registrado en la cotización)'")
        ->and($fields)->toContain('[...self::allowedPayerTypes($livewire), OperationMedicationInvoice::PAYER_OTHER]')
        ->and($manager)->toContain('$keepsOtherPayer');
});
