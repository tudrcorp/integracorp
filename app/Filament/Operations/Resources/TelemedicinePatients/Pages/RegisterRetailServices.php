<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\TelemedicinePatients\Pages;

use App\Filament\Operations\Resources\OperationCoordinationServices\Pages\ManageCoordinationServiceQuotes;
use App\Filament\Operations\Resources\OperationServiceOrders\OperationServiceOrderResource;
use App\Filament\Operations\Resources\TelemedicinePatients\Actions\RegisterTpaRetailServicesAction;
use App\Filament\Operations\Resources\TelemedicinePatients\TelemedicinePatientResource;
use App\Models\OperationMedicationInvoice;
use App\Models\TelemedicinePatient;
use App\Models\User;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use App\Support\Filament\FilamentIosButton;
use App\Support\Filament\Operations\OperationsSupplierScope;
use App\Support\Filament\TelemedicinePatientPageHeader;
use App\Support\BcvOfficialRate;
use App\Support\Operations\MedicationInvoiceException;
use App\Support\Operations\QuoteInvoicePayer;
use App\Support\Operations\QuoteLinePricing;
use App\Support\Operations\RetailFarmadocMedications;
use App\Support\Operations\RetailServiceQuote;
use App\Support\Operations\RetailMainServiceCatalog;
use App\Support\Operations\RetailServiceProviderCatalog;
use App\Support\Operations\RetailServiceRegistration;
use App\Support\Operations\RetailServiceRegistrationException;
use App\Support\SecurityAudit;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;

/**
 * Registro de servicios TPA/RETAIL de un paciente: servicios principales,
 * laboratorios, estudios, especialistas y medicamentos, cada uno con su
 * proveedor. Toda la regla vive en {@see RetailServiceRegistration}; esta
 * página solo arma el formulario y el resumen en vivo.
 */
class RegisterRetailServices extends Page
{
    use InteractsWithRecord;

    protected static string $resource = TelemedicinePatientResource::class;

    protected static ?string $title = 'Registrar servicios RETAIL';

    protected static ?string $breadcrumb = 'Servicios RETAIL';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.operations.resources.telemedicine-patients.pages.register-retail-services';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * Memo por request: el select se vuelve a pintar en cada actualización en vivo.
     *
     * @var array<string, array<string, array<string, string>>>
     */
    private array $suggestionsCache = [];

    /**
     * @var array<string, string|null>
     */
    private array $providerLabelCache = [];

    /**
     * Cotizaciones recién creadas que el analista puede aprobar de una vez. Bloqueadas: el navegador
     * no puede cambiar a qué cotizaciones apuntan.
     *
     * @var list<array{id: int, label: string, service: string, total: float, total_ves: float, invoice: bool, payer: string|null, missing: list<string>}>
     */
    #[Locked]
    public array $pendingQuotes = [];

    /**
     * Servicios registrados sin cotización automática y por qué.
     *
     * @var list<array{service: string, reason: string}>
     */
    #[Locked]
    public array $unquotedServices = [];

    /**
     * Órdenes generadas desde esta página (para llevar al analista a la orden si fue una sola).
     *
     * @var list<int>
     */
    #[Locked]
    public array $approvedOrderIds = [];

    #[Locked]
    public ?string $pendingCaseUrl = null;

    /** @var array<string, array<string, string>> */
    private array $catalogCache = [];

    /** @var array{options: array<string, string>, corporate_unavailable_reason: string|null, patient_address: string|null, corporate_address: string|null}|null */
    private ?array $payerChoicesCache = null;

    private bool $bcvResolved = false;

    private ?float $bcvRateCache = null;

    public static function getRoutePath(Panel $panel): string
    {
        return '/{record}/retail';
    }

    public function mount(int|string $record): void
    {
        abort_unless(TelemedicinePatientResource::canAccess(), 403);

        $this->record = $this->resolveRecord($record);

        abort_unless(
            OperationsSupplierScope::applyToQuery(TelemedicinePatient::query(), 'supplier_id')->whereKey($this->record->getKey())->exists(),
            404,
        );

        $this->form->fill($this->emptyFormState());
    }

    public function getTitle(): string|Htmlable
    {
        return 'Registrar servicios RETAIL';
    }

    public function getHeading(): string|Htmlable
    {
        return TelemedicinePatientPageHeader::forPatient($this->getPatient(), 'retail');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->statePath('data')
            ->components([
                $this->mainServicesSection(),
                $this->catalogSection('labs', Heroicon::OutlinedBeaker, 'laboratorio'),
                $this->catalogSection('studies', Heroicon::OutlinedPhoto, 'estudio'),
                $this->catalogSection('specialists', Heroicon::OutlinedUserGroup, 'consulta'),
                $this->medicationsSection(),
                $this->quotesSection(),
                Section::make('Motivo de la atención')
                    ->description('Lo lee el médico de guardia al abrir el caso. Obligatorio si Telemedicina o AMD van a un equipo médico.')
                    ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
                    ->columnSpanFull()
                    ->schema([
                        Textarea::make('reason')
                            ->hiddenLabel()
                            ->placeholder('Ej.: fiebre de 39 °C desde ayer, solicita evaluación domiciliaria.')
                            ->rows(2)
                            ->maxLength(2000)
                            ->required(fn (Get $get): bool => $this->teamLabelFor($get) !== null)
                            ->minLength(fn (Get $get): ?int => $this->teamLabelFor($get) !== null ? 5 : null)
                            ->validationMessages([
                                'required' => 'Escriba el motivo de la atención: es lo primero que lee el médico de guardia.',
                                'min' => 'Describa el motivo con al menos 5 caracteres.',
                            ]),
                    ]),
                Section::make('Resumen')
                    ->description('Revise antes de registrar.')
                    ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                    ->columnSpanFull()
                    ->schema([
                        Placeholder::make('summary')
                            ->hiddenLabel()
                            ->content(fn (Get $get): HtmlString => $this->summary($get)),
                    ]),
            ]);
    }

    private function mainServicesSection(): Section
    {
        $rows = [];

        foreach (RetailServiceRegistration::mainServices() as $service) {
            $key = RetailServiceRegistration::serviceFieldKey($service);
            $field = 'service_providers.'.$key;
            $isSelected = fn (Get $get): bool => in_array($service, (array) $get('services'), true);
            $isQuotable = fn (Get $get): bool => $this->isQuotableProviderKey($get($field));
            $showPrices = fn (Get $get): bool => ! filled($get($field)) || $isQuotable($get);

            // Una línea por servicio marcado: proveedor, costo y utilidad (la cotización sale con ellos).
            $rows[] = Grid::make(['default' => 1, 'sm' => 2, 'lg' => 12])
                ->visible($isSelected)
                ->columnSpanFull()
                ->schema([
                    $this->providerSelect($field, $service)
                        ->label(fn (): string => 'Proveedor · '.$this->serviceTitle($service))
                        ->required($isSelected)
                        ->helperText(fn (Get $get): ?string => $this->providerHelper($get($field), RetailServiceProviderCatalog::isTeamService($service)
                            ? 'Elija un equipo médico para que el caso llegue al médico de guardia en Telemedicina.'
                            : null))
                        ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 6]),
                    $this->unitCostInput('service_prices.'.$key.'.unit_cost')
                        ->visible($showPrices)
                        ->columnSpan(['default' => 1, 'lg' => 3]),
                    $this->profitInput('service_prices.'.$key.'.profit_percentage')
                        ->visible($showPrices)
                        ->columnSpan(['default' => 1, 'lg' => 3]),
                ]);
        }

        return Section::make('Servicios principales')
            ->key('mainServices')
            ->description('Marque uno o varios y elija el proveedor de cada uno. Con un proveedor jurídico se crea la cotización al registrar; el costo y el % de utilidad puede cargarlos ahora o después, al editar la cotización.')
            ->icon(Heroicon::OutlinedSquares2x2)
            ->afterHeader([$this->addMainServiceAction(), $this->removeMainServiceAction(), $this->mainServicesHistoryAction()])
            ->columnSpanFull()
            ->schema([
                CheckboxList::make('services')
                    ->hiddenLabel()
                    ->options(fn (): array => collect(RetailServiceRegistration::mainServices())->mapWithKeys(fn (string $service): array => [$service => $this->serviceTitle($service)])->all())
                    ->descriptions([
                        'TELEMEDICINA' => 'Llega al médico de guardia si asigna un equipo médico.',
                        'AMD (ASISTENCIA MEDICA DOMICILIARIA)' => 'Llega al médico de guardia si asigna un equipo médico.',
                    ])
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->gridDirection('row')
                    ->live(),
                ...$rows,
            ]);
    }

    private function catalogSection(string $category, Heroicon $icon, string $noun): Section
    {
        $config = RetailServiceRegistration::categories()[$category];
        $hasItems = fn (Get $get): bool => collect((array) $get($category))->contains(fn (mixed $row): bool => filled(data_get($row, 'name')));
        $provider = $category.'_provider';
        $isQuotable = fn (Get $get): bool => $this->isQuotableProviderKey($get('../../'.$provider));
        $showPrices = fn (Get $get): bool => ! filled($get('../../'.$provider)) || $isQuotable($get);

        return Section::make($config['label'])
            ->icon($icon)
            ->description('Elija del catálogo. Con un proveedor jurídico se crea la cotización al registrar; el costo y el % de utilidad puede cargarlos ahora o después, al editar la cotización.')
            ->collapsible()
            ->columnSpanFull()
            ->schema([
                // Una tarjeta por ítem: ítem, costo y utilidad en una línea; el total va en «Cotizaciones y factura».
                Repeater::make($category)
                    ->hiddenLabel()
                    ->defaultItems(0)
                    ->addActionLabel('Agregar '.$noun)
                    ->maxItems(RetailServiceRegistration::MAX_ITEMS_PER_CATEGORY)
                    ->reorderable(false)
                    ->itemLabel(fn (array $state): string => filled($state['name'] ?? null) ? (string) $state['name'] : 'Nuevo '.$noun)
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 12])
                    ->schema([
                        Select::make('name')
                            ->label('Ítem')
                            ->placeholder('Busque en el catálogo')
                            ->options(fn (): array => $this->catalogOptions($category))
                            ->searchable()
                            ->required()
                            ->distinct()
                            ->validationAttribute('ítem')
                            ->validationMessages(['distinct' => 'Este ítem ya está en la lista.'])
                            ->live()
                            ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 6]),
                        $this->unitCostInput('unit_cost')
                            ->visible($showPrices)
                            ->columnSpan(['default' => 1, 'lg' => 3]),
                        $this->profitInput('profit_percentage')
                            ->visible($showPrices)
                            ->columnSpan(['default' => 1, 'lg' => 3]),
                    ])
                    ->live(),
                $this->providerSelect($provider, $config['specific_service'])
                    ->label('Proveedor')
                    ->helperText(fn (Get $get): ?string => $this->providerHelper($get($provider)))
                    ->visible($hasItems)
                    ->required($hasItems),
            ]);
    }

    private function unitCostInput(string $name): TextInput
    {
        return TextInput::make($name)
            ->label('Costo unit. USD')
            ->prefix('$')
            ->numeric()
            ->minValue(0.01)
            ->maxValue(RetailServiceQuote::MAX_UNIT_COST)
            ->step(0.01)
            ->placeholder('Opcional')
            ->validationAttribute('costo unitario')
            ->live(onBlur: true);
    }

    private function profitInput(string $name): TextInput
    {
        return TextInput::make($name)
            ->label('% Utilidad')
            ->numeric()
            ->minValue(0)
            ->maxValue(QuoteLinePricing::MAX_PERCENTAGE)
            ->step(0.01)
            ->suffix('%')
            ->placeholder('Opcional')
            ->validationAttribute('% de utilidad')
            ->live(onBlur: true);
    }

    /**
     * Aviso bajo el proveedor cuando no es jurídico: ese servicio no se cotiza al registrar.
     */
    private function providerHelper(mixed $key, ?string $default = null): ?string
    {
        if (filled($key) && ! $this->isQuotableProviderKey($key)) {
            return 'Este proveedor no es jurídico: el servicio se registra sin cotización y se cotiza luego desde «Gestionar servicio».';
        }

        return $default;
    }

    private function isQuotableProviderKey(mixed $key): bool
    {
        return (RetailServiceProviderCatalog::parseKey($key)['type'] ?? null) === RetailServiceProviderCatalog::TYPE_SUPPLIER;
    }

    /**
     * @return array<string, string>
     */
    private function catalogOptions(string $category): array
    {
        return $this->catalogCache[$category] ??= RetailServiceRegistration::catalogOptions(RetailServiceRegistration::categories()[$category]['catalog']);
    }

    private function medicationsSection(): Section
    {
        $hasItems = fn (Get $get): bool => collect((array) $get('medications'))->contains(fn (mixed $row): bool => filled(data_get($row, 'name')));
        $fromTdg = fn (Get $get): bool => $get('medications_source') !== RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER;
        // Con «Otro proveedor» no hay sucursal: la búsqueda solo ofrece agregar lo escrito y no hay precio de Farmadoc.
        $branch = fn (Get $get): mixed => $get('../../medications_source') === RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER ? null : $get('../../medications_branch_id');
        $reference = fn (Get $get): ?float => RetailFarmadocMedications::referencePrice($branch($get), $get('name'));

        return Section::make('Medicamentos')
            ->description(fn (Get $get): string => $fromTdg($get)
                ? 'Busque en el Inventario TDG por código de barras, nombre o principio activo; si no está, agréguelo a mano. Al registrar se crea la cotización. No descuenta existencia.'
                : 'Los surte otro proveedor: escriba cada medicamento con su costo. No salen del Inventario TDG ni se registran fallas de inventario.')
            ->icon(Heroicon::OutlinedEyeDropper)
            ->columnSpanFull()
            ->schema([
                ToggleButtons::make('medications_source')
                    ->label('¿De dónde salen los medicamentos?')
                    ->options([
                        RetailServiceRegistration::MEDICATIONS_FROM_TDG => 'Inventario TDG',
                        RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER => 'Otro proveedor',
                    ])
                    ->icons([
                        RetailServiceRegistration::MEDICATIONS_FROM_TDG => Heroicon::OutlinedArchiveBox,
                        RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER => Heroicon::OutlinedBuildingStorefront,
                    ])
                    ->inline()
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (Set $set, Get $get, mixed $state): void {
                        if ($state !== RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER) {
                            return;
                        }

                        // Lo elegido del Inventario TDG no aplica a otro proveedor; lo escrito a mano se conserva.
                        $rows = (array) $get('medications');

                        foreach ($rows as $key => $row) {
                            if (RetailFarmadocMedications::pick(data_get($row, 'name')) !== null) {
                                $rows[$key]['name'] = null;
                            }
                        }

                        $set('medications', $rows);
                    }),
                Select::make('medications_branch_id')
                    ->visible($fromTdg)
                    ->label('Sucursal del Inventario TDG')
                    ->placeholder('Elija la sucursal')
                    ->options(fn (): array => RetailFarmadocMedications::branchOptions())
                    ->native(false)
                    ->live()
                    ->afterStateUpdated(function (Set $set, Get $get): void {
                        // Lo elegido de otra sucursal ya no sirve; lo escrito a mano se conserva.
                        $rows = (array) $get('medications');

                        foreach ($rows as $key => $row) {
                            if (RetailFarmadocMedications::pick(data_get($row, 'name')) !== null) {
                                $rows[$key]['name'] = null;
                            }
                        }

                        $set('medications', $rows);
                    })
                    ->helperText(fn (): ?string => RetailFarmadocMedications::branchOptions() === []
                        ? 'Farmadoc no respondió con las sucursales: escriba el nombre del medicamento y elija «➕ Agregar».'
                        : null),
                Placeholder::make('medications_inventory_notice')
                    ->hiddenLabel()
                    ->content(fn (Get $get): ?string => RetailFarmadocMedications::notice($get('medications_branch_id')))
                    ->visible(fn (Get $get): bool => $fromTdg($get) && RetailFarmadocMedications::notice($get('medications_branch_id')) !== null),
                // Una tarjeta por medicamento que se reacomoda con el ancho: medicamento, cantidad, costo y
                // utilidad en una línea; duración e indicaciones debajo. Venta y totales van en el resumen.
                Repeater::make('medications')
                    ->hiddenLabel()
                    ->defaultItems(0)
                    ->addActionLabel('Agregar medicamento')
                    ->maxItems(RetailServiceRegistration::MAX_ITEMS_PER_CATEGORY)
                    ->reorderable(false)
                    ->itemLabel(fn (array $state): string => filled($state['name'] ?? null) ? RetailFarmadocMedications::name($state['name']) : 'Nuevo medicamento')
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 12])
                    ->schema([
                        Select::make('name')
                            ->label('Medicamento')
                            ->placeholder(fn (Get $get): string => $branch($get) === null && $get('../../medications_source') === RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER ? 'Escriba el nombre del medicamento' : 'Código de barras, nombre o principio activo')
                            ->options(fn (Get $get): array => RetailFarmadocMedications::options($branch($get)))
                            ->getSearchResultsUsing(fn (string $search, Get $get): array => RetailFarmadocMedications::search($branch($get), $search))
                            ->getOptionLabelUsing(fn (mixed $value, Get $get): ?string => RetailFarmadocMedications::label($branch($get), $value))
                            ->searchable()
                            ->preload()
                            ->searchDebounce(250)
                            ->searchPrompt(fn (Get $get): string => $get('../../medications_source') === RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER ? 'Escriba el nombre del medicamento (mínimo 3 letras) y elija «➕ Agregar»' : 'Escriba el código de barras, el nombre o el principio activo')
                            ->searchingMessage('Buscando…')
                            ->noSearchResultsMessage(fn (Get $get): string => $get('../../medications_source') === RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER ? 'Escriba al menos 3 letras para agregarlo.' : 'No está en el inventario. Escriba al menos 3 letras para agregarlo a mano.')
                            ->required()
                            ->validationAttribute('medicamento')
                            ->live()
                            ->columnSpan(['default' => 1, 'sm' => 2, 'lg' => 6]),
                        TextInput::make('quantity')
                            ->label('Cantidad')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(QuoteLinePricing::MAX_QUANTITY)
                            ->default(1)
                            ->required()
                            ->live(onBlur: true)
                            ->columnSpan(['default' => 1, 'lg' => 2]),
                        TextInput::make('unit_cost')
                            ->label('Costo unit. USD')
                            ->prefix('$')
                            ->numeric()
                            ->minValue(0.01)
                            ->maxValue(1000000)
                            ->step(0.01)
                            ->hint(fn (Get $get): ?string => $reference($get) !== null ? 'Ref. Farmadoc: '.$this->money($reference($get)) : null)
                            ->hintColor('gray')
                            ->placeholder(fn (Get $get): string => $reference($get) !== null ? number_format((float) $reference($get), 2, '.', '') : 'Opcional')
                            ->helperText(fn (Get $get): ?string => match (true) {
                                ! filled($get('name')) => null,
                                $reference($get) !== null => 'En blanco se usa el precio de Farmadoc.',
                                default => 'Si aún no lo tiene, déjelo en blanco y complételo al editar la cotización.',
                            })
                            ->validationAttribute('costo unitario')
                            ->live(onBlur: true)
                            ->columnSpan(['default' => 1, 'lg' => 2]),
                        TextInput::make('profit_percentage')
                            ->label('% Utilidad')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(QuoteLinePricing::MAX_PERCENTAGE)
                            ->step(0.01)
                            ->suffix('%')
                            ->placeholder('Opcional')
                            ->validationAttribute('% de utilidad')
                            ->live(onBlur: true)
                            ->columnSpan(['default' => 1, 'lg' => 2]),
                        TextInput::make('duration')
                            ->label('Duración (días)')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(3650)
                            ->placeholder('Opcional')
                            ->columnSpan(['default' => 1, 'lg' => 2]),
                        TextInput::make('indications')
                            ->label('Indicaciones')
                            ->required()
                            ->minLength(3)
                            ->maxLength(2000)
                            ->placeholder('Ej.: 1 tableta cada 8 horas')
                            ->columnSpan(['default' => 1, 'lg' => 10]),
                    ])
                    ->live(),
                Placeholder::make('medications_totals')
                    ->hiddenLabel()
                    ->content(fn (Get $get): HtmlString => $this->medicationTotals($get))
                    ->visible($hasItems),
                Placeholder::make('medications_stock_warning')
                    ->hiddenLabel()
                    ->content(fn (Get $get): HtmlString => new HtmlString(
                        '<div style="color: var(--warning-600, #d97706); font-size: 0.875rem;"><strong>Revise la existencia:</strong> '
                        .collect(RetailFarmadocMedications::stockWarnings($get('medications_branch_id'), $get('medications')))->map(fn (string $warning): string => e($warning))->implode(' ')
                        .' Puede registrarlo igual: no se descuenta del inventario y queda en Fallas de inventario.</div>'
                    ))
                    ->visible(fn (Get $get): bool => $fromTdg($get) && RetailFarmadocMedications::stockWarnings($get('medications_branch_id'), $get('medications')) !== []),
                $this->providerSelect('medications_provider', 'MEDICAMENTOS')
                    ->label('Proveedor de los medicamentos')
                    ->helperText(fn (Get $get): ?string => $this->providerHelper($get('medications_provider'), $fromTdg($get)
                        ? 'Con un proveedor jurídico (empresa) se crea la cotización al registrar.'
                        : 'El proveedor que surte los medicamentos. Con un proveedor jurídico (empresa) se crea la cotización al registrar.'))
                    ->visible($hasItems)
                    ->required($hasItems),
            ]);
    }

    /**
     * Factura (una sola para todas las cotizaciones que la llevan) y vista previa de las cotizaciones
     * que se crearán al registrar.
     */
    private function quotesSection(): Section
    {
        $needsInvoice = fn (Get $get): bool => $this->invoiceRequired($get);
        $isOther = fn (Get $get): bool => $get('invoice_payer') === OperationMedicationInvoice::PAYER_OTHER;

        return Section::make('Cotizaciones y factura')
            ->description('Una cotización por servicio con proveedor jurídico. Al registrar se crean pendientes y usted decide si las aprueba y genera las órdenes de servicio.')
            ->icon(Heroicon::OutlinedCalculator)
            ->columnSpanFull()
            ->visible(fn (Get $get): bool => $this->plannedQuotes($get) !== [])
            ->schema([
                Placeholder::make('quotes_preview')
                    ->hiddenLabel()
                    ->content(fn (Get $get): HtmlString => $this->quotesPreview($get)),
                Grid::make(['default' => 1, 'md' => 3])
                    ->visible($needsInvoice)
                    ->schema([
                        Select::make('invoice_payer')
                            ->label('Factura a nombre de')
                            ->options(fn (): array => $this->payerChoices()['options'])
                            ->disableOptionWhen(fn (string $value): bool => $value === OperationMedicationInvoice::PAYER_CORPORATE && $this->payerChoices()['corporate_unavailable_reason'] !== null)
                            ->helperText(fn (): string => trim(($this->payerChoices()['corporate_unavailable_reason'] ?? '').' Aplica a laboratorios, estudios, especialistas y medicamentos; los servicios principales se cotizan sin factura.'))
                            ->native(false)
                            ->required($needsInvoice)
                            ->live()
                            ->columnSpan(fn (Get $get): int => $isOther($get) ? 1 : 3),
                        TextInput::make('invoice_name')
                            ->label('Nombre o razón social')
                            ->maxLength(RetailServiceQuote::NAME_MAX)
                            ->required(fn (Get $get): bool => $needsInvoice($get) && $isOther($get))
                            ->visible($isOther),
                        TextInput::make('invoice_identification')
                            ->label('RIF o cédula (opcional)')
                            ->maxLength(RetailServiceQuote::IDENTIFICATION_MAX)
                            ->placeholder('Ej.: J-12345678-9')
                            ->live(onBlur: true)
                            ->visible($isOther),
                        TextInput::make('invoice_address')
                            ->label(fn (Get $get): string => $isOther($get) ? 'Dirección (opcional)' : 'Dirección del responsable de pago')
                            ->helperText(fn (Get $get): ?string => match (true) {
                                $isOther($get) && (blank($get('invoice_identification')) || blank($get('invoice_address'))) => 'Sin RIF o sin dirección, la factura se genera sin esos datos.',
                                ! $isOther($get) => 'Su ficha no tiene dirección: escríbala para la factura.',
                                default => null,
                            })
                            ->maxLength(QuoteInvoicePayer::ADDRESS_MAX)
                            ->live(onBlur: true)
                            ->required(fn (Get $get): bool => $needsInvoice($get) && $this->payerNeedsAddress($get('invoice_payer')))
                            ->visible(fn (Get $get): bool => $isOther($get) || $this->payerNeedsAddress($get('invoice_payer')))
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    private function providerSelect(string $field, string $specificService): Select
    {
        return Select::make($field)
            ->placeholder('Busque por nombre o RIF')
            ->searchable()
            ->searchDebounce(350)
            ->searchPrompt('Escriba el nombre o el RIF del proveedor natural, jurídico o aliado corporativo')
            ->searchingMessage('Buscando proveedores…')
            ->noSearchResultsMessage('Ningún proveedor coincide con la búsqueda.')
            ->options(fn (): array => $this->suggestionsCache[$specificService] ??= RetailServiceProviderCatalog::suggestions($specificService, $this->getPatient()->state_id !== null ? (int) $this->getPatient()->state_id : null))
            ->getSearchResultsUsing(fn (string $search): array => RetailServiceProviderCatalog::search($search, $specificService))
            ->getOptionLabelUsing(fn (mixed $value): ?string => $this->providerLabel($value))
            ->prefixIcon(Heroicon::OutlinedBuildingStorefront)
            ->native(false)
            ->live()
            ->validationMessages(['required' => 'Seleccione el proveedor.']);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('register-retail-services-form')
                ->livewireSubmitHandler('register')
                ->footer([
                    Actions::make([$this->registerAction(), $this->cancelAction()])
                        ->fullWidth(false)
                        ->sticky(),
                ]),
        ]);
    }

    protected function registerAction(): Action
    {
        return Action::make('register')
            ->label('Registrar servicios')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->submit('register')
            ->extraAttributes(['class' => FilamentIosButton::extraClassForFilamentColor('success')]);
    }

    protected function cancelAction(): Action
    {
        return Action::make('cancel')
            ->label('Volver a la ficha')
            ->color('gray')
            ->url(fn (): string => TelemedicinePatientResource::getUrl('view', ['record' => $this->getRecord()]))
            ->extraAttributes(['class' => FilamentIosButton::extraClassForFilamentColor('gray')]);
    }

    public function register(): void
    {
        abort_unless(TelemedicinePatientResource::canAccess(), 403);

        $data = $this->form->getState();
        $user = Auth::user();
        $patient = $this->getPatient();

        if (! $user instanceof User) {
            abort(403);
        }

        try {
            $result = RetailServiceRegistration::register($patient, $data, $user);
        } catch (RetailServiceRegistrationException $exception) {
            foreach ($exception->errors as $field => $message) {
                $this->addError('data.'.$field, $message);
            }

            Notification::make()
                ->title('No se registraron los servicios')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        } catch (Throwable $exception) {
            Log::error('RegisterRetailServices: falló el registro de servicios TPA/RETAIL', [
                'user_id' => $user->id,
                'telemedicine_patient_id' => $patient->id,
                'message' => $exception->getMessage(),
                'exception' => $exception,
            ]);

            SecurityAudit::log('AUDIT_OPERATIONS_TPA_RETAIL_SERVICES_FAILED', 'operations.telemedicine-patients.register-tpa-retail-services', [
                'telemedicine_patient_id' => $patient->id,
                'patient_name' => $patient->full_name,
                'error' => $exception->getMessage(),
                'error_class' => $exception::class,
            ], $user);

            Notification::make()
                ->title('No se registraron los servicios')
                ->body('Ocurrió un error inesperado y no se guardó nada. Intente de nuevo; si persiste, avise a Sistemas.')
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $case = $result['case'];
        $count = count($result['coordination_ids']);

        SecurityAudit::log('AUDIT_OPERATIONS_TPA_RETAIL_SERVICES_REGISTERED', 'operations.telemedicine-patients.register-tpa-retail-services', [
            'telemedicine_patient_id' => $patient->id,
            'patient_name' => $patient->full_name,
            'telemedicine_case_id' => $case->id,
            'telemedicine_case_code' => $case->code,
            'coordination_ids' => $result['coordination_ids'],
            'quote_ids' => array_column($result['quotes'], 'id'),
            'medical_team' => $result['team']['key'] ?? null,
            'medical_team_supplier_id' => $result['team']['supplier_id'] ?? null,
        ], $user);

        $body = "Caso {$case->code}: {$count} ".($count === 1 ? 'solicitud enviada' : 'solicitudes enviadas').' a Coordinación de Servicios.'
            .($result['team'] !== null ? ' El caso quedó en la bandeja del '.$result['team']['label'].'.' : '')
            .($result['shortages'] > 0 ? ' '.$result['shortages'].' '.($result['shortages'] === 1 ? 'medicamento quedó' : 'medicamentos quedaron').' en Fallas de inventario.' : '');
        $caseUrl = RegisterTpaRetailServicesAction::medicalServicesIndexUrl($case);

        if ($result['quotes'] === []) {
            Notification::make()->title('Servicios registrados')->body($body)->success()->send();

            if ($result['unquoted'] !== []) {
                Notification::make()->title('Servicios sin cotización automática')->body($this->unquotedText($result['unquoted']))->warning()->persistent()->send();
            }

            $this->redirect($caseUrl);

            return;
        }

        // Se queda en la página: el formulario se limpia (no se puede registrar dos veces) y el
        // analista decide si aprueba las cotizaciones y genera las órdenes ahora.
        $this->pendingQuotes = $result['quotes'];
        $this->unquotedServices = $result['unquoted'];
        $this->approvedOrderIds = [];
        $this->pendingCaseUrl = $caseUrl;
        $this->form->fill($this->emptyFormState());

        $approvable = count($this->approvableQuoteIds());
        $many = $approvable > 1;
        $incomplete = count($this->pendingQuotes) - $approvable;

        if ($approvable === 0) {
            // Todas tienen precios por completar: no hay nada que aprobar todavía.
            Notification::make()
                ->title('Servicios registrados')
                ->body(e($body).'<br><br>'.$this->pendingQuotesText()
                    .'<br><br><strong>'.($incomplete === 1 ? 'Complete los precios de la cotización en «Gestionar cotizaciones» → Editar y luego apruébela.' : 'Complete los precios de las cotizaciones en «Gestionar cotizaciones» → Editar y luego apruébelas.').'</strong>')
                ->success()
                ->persistent()
                ->actions([
                    Action::make('completeRetailQuotePrices')
                        ->label('Completar precios')
                        ->button()
                        ->color('warning')
                        ->url($this->manageQuotesUrl($this->pendingQuotes[0])),
                    Action::make('keepRetailQuotes')
                        ->label('Ir al caso')
                        ->color('gray')
                        ->dispatch('retail-quotes-keep')
                        ->close(),
                ])
                ->send();

            return;
        }

        Notification::make()
            ->title('Todo se generó correctamente')
            ->body(e($body).'<br><br>'.$this->pendingQuotesText()
                .'<br><br><strong>'.($many ? '¿Desea aprobar las cotizaciones y generar las órdenes de servicio ahora?' : '¿Desea aprobar la cotización y generar la orden de servicio ahora?').'</strong>'
                .($incomplete > 0 ? '<br>Las que tienen precios por completar quedan pendientes hasta que las edite.' : ''))
            ->success()
            ->persistent()
            ->actions([
                Action::make('approveRetailQuotes')
                    ->label($this->approveAllLabel())
                    ->button()
                    ->color('success')
                    ->dispatch('retail-quotes-approve')
                    ->close(),
                Action::make('keepRetailQuotes')
                    ->label(count($this->pendingQuotes) > 1 ? 'No, solo las cotizaciones' : 'No, solo la cotización')
                    ->color('gray')
                    ->dispatch('retail-quotes-keep')
                    ->close(),
            ])
            ->send();
    }

    /**
     * Cotizaciones del registro que ya tienen todos sus precios: solo esas se pueden aprobar aquí.
     *
     * @return list<int>
     */
    public function approvableQuoteIds(): array
    {
        return array_values(array_map(
            fn (array $quote): int => (int) $quote['id'],
            array_filter($this->pendingQuotes, fn (array $quote): bool => (int) ($quote['unpriced'] ?? 0) === 0),
        ));
    }

    public function approveAllLabel(): string
    {
        $approvable = count($this->approvableQuoteIds());

        return match (true) {
            $approvable < count($this->pendingQuotes) => $approvable === 1 ? 'Sí, aprobar la completa y generar orden' : 'Sí, aprobar las completas y generar órdenes',
            $approvable > 1 => 'Sí, aprobar todas y generar órdenes',
            default => 'Sí, aprobar y generar orden',
        };
    }

    /**
     * «Gestionar cotizaciones» de la coordinación de la cotización, donde se edita y se aprueba.
     *
     * @param  array{coordination_id?: int}  $quote
     */
    public function manageQuotesUrl(array $quote): string
    {
        return ManageCoordinationServiceQuotes::getUrl(['record' => (int) ($quote['coordination_id'] ?? 0)]);
    }

    /**
     * «Sí» a todas: aprueba cada cotización pendiente (cada una en su propia transacción), emite su
     * factura y genera su orden. Las que fallen siguen pendientes y se explican.
     */
    #[On('retail-quotes-approve')]
    public function approveRetailQuotes(): void
    {
        foreach ($this->approvableQuoteIds() as $quoteId) {
            $this->approveQuote($quoteId, notifyEach: false);
        }

        $this->finishApprovals();
    }

    /**
     * Aprueba una sola cotización desde el aviso de la página.
     */
    public function approveRetailQuote(int $quoteId): void
    {
        if (! in_array($quoteId, $this->approvableQuoteIds(), true)) {
            return;
        }

        $this->approveQuote($quoteId, notifyEach: true);
        $this->finishApprovals();
    }

    /**
     * «No»: las cotizaciones quedan pendientes por aprobar y se va al cuadro de servicios.
     */
    #[On('retail-quotes-keep')]
    public function keepRetailQuotes(): void
    {
        if ($this->pendingCaseUrl === null) {
            return;
        }

        $labels = array_column($this->pendingQuotes, 'label');
        $url = $this->pendingCaseUrl;
        $this->resetPendingQuotes();

        if ($labels !== []) {
            Notification::make()
                ->title(count($labels) === 1 ? 'Cotización '.$labels[0].' pendiente por aprobar' : 'Cotizaciones '.implode(', ', $labels).' pendientes por aprobar')
                ->body('Puede aprobarlas cuando quiera desde «Gestionar cotizaciones».')
                ->info()
                ->send();
        }

        $this->redirect($url);
    }

    private function approveQuote(int $quoteId, bool $notifyEach): void
    {
        abort_unless(TelemedicinePatientResource::canAccess(), 403);
        $user = Auth::user();
        $quote = collect($this->pendingQuotes)->firstWhere('id', $quoteId);

        if ($quote === null || ! $user instanceof User) {
            return;
        }

        try {
            $order = RetailServiceQuote::approve($quoteId, $user, (int) $this->getPatient()->getKey());
        } catch (Throwable $exception) {
            // Solo los mensajes pensados para el analista; un error de base de datos no se muestra tal cual.
            $known = ($exception instanceof \RuntimeException && ! $exception instanceof QueryException) || $exception instanceof MedicationInvoiceException;

            if (! $known) {
                report($exception);
            }

            Notification::make()
                ->title('No se aprobó la cotización '.$quote['label'].' ('.$quote['service'].')')
                ->body(($known ? $exception->getMessage() : 'Ocurrió un error inesperado.').' La cotización sigue pendiente: puede aprobarla desde «Gestionar cotizaciones».')
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        SecurityAudit::log('AUDIT_OPERATIONS_TPA_RETAIL_QUOTE_DIRECT_APPROVAL', 'operations.telemedicine-patients.register-tpa-retail-services', [
            'telemedicine_patient_id' => $this->getPatient()->id,
            'operation_quote_generator_id' => $quoteId,
            'operation_service_order_id' => $order['order_id'],
        ], $user);

        $this->pendingQuotes = array_values(array_filter($this->pendingQuotes, fn (array $pending): bool => $pending['id'] !== $quoteId));
        $this->approvedOrderIds[] = $order['order_id'];

        $notification = Notification::make()
            ->title('Orden '.$order['order_number'].' generada')
            ->body('Cotización '.$quote['label'].' ('.$quote['service'].') aprobada.')
            ->success();

        if ($notifyEach && $this->pendingQuotes !== []) {
            $notification->actions([
                Action::make('viewOrder')
                    ->label('Ver orden')
                    ->url(OperationServiceOrderResource::getUrl('view', ['record' => $order['order_id']]), shouldOpenInNewTab: true),
            ]);
        }

        $notification->send();
    }

    /**
     * Sin cotizaciones pendientes, lleva a la orden (si fue una sola) o al cuadro de servicios del caso.
     */
    private function finishApprovals(): void
    {
        if ($this->approvableQuoteIds() !== [] || $this->pendingCaseUrl === null) {
            return;
        }

        $incomplete = array_column($this->pendingQuotes, 'label');

        if ($incomplete !== []) {
            Notification::make()
                ->title(count($incomplete) === 1 ? 'Cotización '.$incomplete[0].' con precios por completar' : 'Cotizaciones '.implode(', ', $incomplete).' con precios por completar')
                ->body('Siguen pendientes: complete los precios en «Gestionar cotizaciones» → Editar y luego apruébelas.')
                ->warning()
                ->persistent()
                ->send();
        }

        $url = count($this->approvedOrderIds) === 1
            ? OperationServiceOrderResource::getUrl('view', ['record' => $this->approvedOrderIds[0]])
            : $this->pendingCaseUrl;

        $this->resetPendingQuotes();
        $this->redirect($url);
    }

    private function resetPendingQuotes(): void
    {
        $this->pendingQuotes = [];
        $this->unquotedServices = [];
        $this->approvedOrderIds = [];
        $this->pendingCaseUrl = null;
    }

    /**
     * Una línea por cotización pendiente (HTML ya escapado), más los servicios sin cotización.
     */
    public function pendingQuotesText(): string
    {
        $lines = array_map(fn (array $quote): string => $this->quoteLineHtml($quote), $this->pendingQuotes);

        return implode('<br>', $lines)
            .($this->unquotedServices !== [] ? '<br><br>'.$this->unquotedText($this->unquotedServices) : '');
    }

    /**
     * @param  array{label: string, service: string, total: float, total_ves: float, invoice: bool, payer: string|null, missing: list<string>, unpriced?: int}  $quote
     */
    public function quoteLineHtml(array $quote): string
    {
        $unpriced = (int) ($quote['unpriced'] ?? 0);

        return 'Cotización <strong>'.e($quote['label']).'</strong> de '.e($quote['service']).': '
            .($unpriced > 0
                ? '<strong style="color: var(--warning-600, #d97706)">precios por completar en '.($unpriced === 1 ? '1 ítem' : $unpriced.' ítems').'</strong>'
                    .($quote['total'] > 0 ? ' (parcial '.e($this->money($quote['total'])).')' : '')
                : '<strong>'.e($this->money($quote['total'])).'</strong> · Bs '.e(number_format($quote['total_ves'], 2, ',', '.')))
            .'. '.($quote['invoice'] ? 'Factura a nombre de '.e((string) $quote['payer']).'.' : 'Sin factura automática.')
            .($quote['missing'] !== [] ? ' <strong>La factura se generará sin '.e(implode(' ni ', $quote['missing'])).' del pagador.</strong>' : '');
    }

    /**
     * @param  list<array{service: string, reason: string}>  $unquoted
     */
    public function unquotedText(array $unquoted): string
    {
        return '<strong>Sin cotización automática</strong> (se cotizan desde «Gestionar servicio»): '
            .implode('; ', array_map(fn (array $row): string => e($row['service']).': '.e($row['reason']), $unquoted));
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyFormState(): array
    {
        return [
            'services' => [],
            'service_providers' => [],
            'labs' => [],
            'studies' => [],
            'specialists' => [],
            'medications' => [],
            'medications_branch_id' => RetailFarmadocMedications::defaultBranch(),
            'medications_source' => RetailServiceRegistration::MEDICATIONS_FROM_TDG,
            'service_prices' => [],
            'invoice_payer' => $this->payerChoices()['corporate_unavailable_reason'] === null
                ? OperationMedicationInvoice::PAYER_CORPORATE
                : OperationMedicationInvoice::PAYER_PATIENT,
        ];
    }

    /**
     * @return array{options: array<string, string>, corporate_unavailable_reason: string|null, patient_address: string|null, corporate_address: string|null}
     */
    private function payerChoices(): array
    {
        return $this->payerChoicesCache ??= RetailServiceQuote::payerChoices($this->getPatient());
    }

    private function payerNeedsAddress(mixed $type): bool
    {
        return match ($type) {
            OperationMedicationInvoice::PAYER_PATIENT => $this->payerChoices()['patient_address'] === null,
            OperationMedicationInvoice::PAYER_CORPORATE => $this->payerChoices()['corporate_unavailable_reason'] === null && $this->payerChoices()['corporate_address'] === null,
            default => false,
        };
    }

    /**
     * Tasa BCV del día para mostrar los montos en Bs (la misma que se usa al cotizar).
     */
    public function bcvRate(): ?float
    {
        if (! $this->bcvResolved) {
            $this->bcvResolved = true;
            $this->bcvRateCache = BcvOfficialRate::cached();
        }

        return $this->bcvRateCache;
    }

    private function money(?float $usd): string
    {
        return $usd === null ? '—' : '$ '.number_format($usd, 2, ',', '.');
    }

    /**
     * Sucursal del Inventario TDG de la que salen los medicamentos; null si los surte otro proveedor.
     */
    private function medicationsBranch(Get $get): mixed
    {
        return $get('medications_source') === RetailServiceRegistration::MEDICATIONS_FROM_PROVIDER ? null : $get('medications_branch_id');
    }

    /**
     * Totales de los medicamentos en USD y Bs a la tasa BCV del día.
     */
    private function medicationTotals(Get $get): HtmlString
    {
        $branchId = $this->medicationsBranch($get);
        $count = 0;
        $units = 0;
        $cost = 0.0;
        $total = 0.0;
        $complete = true;

        foreach ((array) $get('medications') as $row) {
            if (! filled(data_get($row, 'name'))) {
                continue;
            }

            $count++;
            $quantity = QuoteLinePricing::parseQuantity(data_get($row, 'quantity'));
            $units += $quantity ?? 0;
            $line = RetailServiceQuote::line(data_get($row, 'unit_cost'), RetailFarmadocMedications::referencePrice($branchId, data_get($row, 'name')), data_get($row, 'profit_percentage'), data_get($row, 'quantity'), null);

            if ($line['total'] === null || $quantity === null) {
                $complete = false;

                continue;
            }

            $cost += round((float) $line['unit_cost'] * $quantity, 2);
            $total += $line['total'];
        }

        $rate = $this->bcvRate();
        $cell = fn (string $label, string $value, bool $strong = false): string => '<div style="display: flex; flex-direction: column; gap: 2px; min-width: 110px">'
            .'<span style="font-size: .75rem; opacity: .65">'.e($label).'</span>'
            .'<span style="font-variant-numeric: tabular-nums;'.($strong ? ' font-size: 1.05rem; font-weight: 700;' : ' font-weight: 600;').'">'.e($value).'</span></div>';

        return new HtmlString('<div style="display: flex; flex-wrap: wrap; gap: 12px 24px; align-items: flex-end; padding: 12px 14px; border-radius: 12px; border: 1px solid rgba(127,127,127,.25)">'
            .$cell('Medicamentos', (string) $count)
            .$cell('Unidades', (string) $units)
            .$cell('Costo total', $this->money(round($cost, 2)))
            .$cell('Total USD', $this->money(round($total, 2)), true)
            .$cell('Total Bs', $rate !== null ? 'Bs '.number_format(round($total * $rate, 2), 2, ',', '.') : 'Sin tasa BCV', true)
            .$cell('Tasa BCV', $rate !== null ? number_format($rate, 2, ',', '.') : '—')
            .'</div>'
            .(! $complete ? '<p style="margin-top: 6px; font-size: .8rem; color: var(--warning-600, #d97706)">Hay medicamentos sin costo: puede registrar igual y completarlo al editar la cotización (no se aprueba hasta tener todos los costos).</p>' : '')
            .($rate === null ? '<p style="margin-top: 6px; font-size: .8rem; color: var(--warning-600, #d97706)">No se obtuvo la tasa BCV: se registra igual, pero la cotización se crea después desde «Gestionar servicio».</p>' : ''));
    }

    /**
     * Cotizaciones que se crearán al registrar, una por servicio con proveedor jurídico, con su total
     * en vivo (null mientras falte algún costo o % de utilidad).
     *
     * @return list<array{service: string, items: int, total: float|null, invoice: bool}>
     */
    private function plannedQuotes(Get $get): array
    {
        $planned = [];

        foreach ((array) $get('services') as $service) {
            if (! is_string($service) || ! in_array($service, RetailServiceRegistration::mainServices(), true)) {
                continue;
            }

            $key = RetailServiceRegistration::serviceFieldKey($service);

            if (! $this->isQuotableProviderKey($get('service_providers.'.$key))) {
                continue;
            }

            $line = RetailServiceQuote::line($get('service_prices.'.$key.'.unit_cost'), null, $get('service_prices.'.$key.'.profit_percentage'), 1, null);
            $planned[] = ['service' => $this->serviceTitle($service), 'items' => 1, 'total' => $line['total'], 'invoice' => false];
        }

        foreach (RetailServiceRegistration::categories() as $category => $config) {
            if (! $this->isQuotableProviderKey($get($category.'_provider'))) {
                continue;
            }

            $items = 0;
            $total = 0.0;

            foreach ((array) $get($category) as $row) {
                if (! filled(data_get($row, 'name'))) {
                    continue;
                }

                $items++;
                $line = $category === 'medications'
                    ? RetailServiceQuote::line(data_get($row, 'unit_cost'), RetailFarmadocMedications::referencePrice($this->medicationsBranch($get), data_get($row, 'name')), data_get($row, 'profit_percentage'), data_get($row, 'quantity'), null)
                    : RetailServiceQuote::line(data_get($row, 'unit_cost'), null, data_get($row, 'profit_percentage'), 1, null);
                $total = $total === null || $line['total'] === null ? null : $total + $line['total'];
            }

            if ($items > 0) {
                $planned[] = [
                    'service' => $config['label'],
                    'items' => $items,
                    'total' => $total !== null ? round($total, 2) : null,
                    'invoice' => RetailServiceQuote::supportsInvoice($config['specific_service']),
                ];
            }
        }

        return $planned;
    }

    private function invoiceRequired(Get $get): bool
    {
        return collect($this->plannedQuotes($get))->contains(fn (array $quote): bool => $quote['invoice']);
    }

    /**
     * Tabla de las cotizaciones que se crearán: servicio, ítems, total USD y Bs, y el total general.
     */
    private function quotesPreview(Get $get): HtmlString
    {
        $planned = $this->plannedQuotes($get);
        $rate = $this->bcvRate();
        $bs = fn (?float $usd): string => $usd === null ? '—' : ($rate !== null ? 'Bs '.number_format(round($usd * $rate, 2), 2, ',', '.') : 'Sin tasa BCV');
        $complete = collect($planned)->every(fn (array $quote): bool => $quote['total'] !== null);
        $grand = $complete ? round((float) collect($planned)->sum('total'), 2) : null;
        $cell = 'padding: 8px 10px; border-bottom: 1px solid rgba(127,127,127,.18);';
        $num = $cell.' text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap;';

        $rows = '';

        foreach ($planned as $quote) {
            $rows .= '<tr>'
                .'<td style="'.$cell.'">'.e($quote['service']).'<div style="font-size: .75rem; opacity: .65">'.($quote['invoice'] ? 'Con factura' : 'Sin factura automática').'</div></td>'
                .'<td style="'.$num.'">'.$quote['items'].'</td>'
                .'<td style="'.$num.' font-weight: 600">'.($quote['total'] === null ? '<span style="color: var(--warning-600, #d97706)">Precios por completar</span>' : e($this->money($quote['total']))).'</td>'
                .'<td style="'.$num.'">'.e($bs($quote['total'])).'</td>'
                .'</tr>';
        }

        $head = 'padding: 6px 10px; font-size: .75rem; font-weight: 600; opacity: .7; text-align: left;';

        return new HtmlString('<div style="overflow-x: auto; border-radius: 12px; border: 1px solid rgba(127,127,127,.25)">'
            .'<table style="width: 100%; border-collapse: collapse; font-size: .875rem">'
            .'<thead><tr><th style="'.$head.'">Cotización</th><th style="'.$head.' text-align: right">Ítems</th><th style="'.$head.' text-align: right">Total USD</th><th style="'.$head.' text-align: right">Total Bs</th></tr></thead>'
            .'<tbody>'.$rows.'</tbody>'
            .'<tfoot><tr><td style="padding: 10px; font-weight: 700" colspan="2">Total general'.($rate !== null ? ' <span style="font-weight: 400; font-size: .75rem; opacity: .65">· Tasa BCV '.e(number_format($rate, 2, ',', '.')).'</span>' : '').'</td>'
            .'<td style="padding: 10px; text-align: right; font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap">'.e($this->money($grand)).'</td>'
            .'<td style="padding: 10px; text-align: right; font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap">'.e($bs($grand)).'</td></tr></tfoot>'
            .'</table></div>'
            .(! $complete ? '<p style="margin-top: 6px; font-size: .8rem; color: var(--warning-600, #d97706)">Hay ítems sin costo: puede registrar igual. La cotización se crea pendiente, la completa en «Gestionar cotizaciones» → Editar y luego la aprueba. El % de utilidad en blanco cuenta como 0 %.</p>' : '')
            .($rate === null ? '<p style="margin-top: 6px; font-size: .8rem; color: var(--warning-600, #d97706)">No se obtuvo la tasa BCV: se registra igual, pero las cotizaciones se crean después desde «Gestionar servicio».</p>' : ''));
    }

    private function getPatient(): TelemedicinePatient
    {
        /** @var TelemedicinePatient */
        return $this->getRecord();
    }

    private function serviceTitle(string $service): string
    {
        return RetailMainServiceCatalog::label($service);
    }

    public static function canManageMainServices(): bool
    {
        return BusinessFilamentActionAccess::userCan(BusinessFilamentActionPermissionRegistry::MANAGE_RETAIL_MAIN_SERVICES);
    }

    private function addMainServiceAction(): Action
    {
        return Action::make('addMainService')
            ->label('Agregar servicio')
            ->icon(Heroicon::OutlinedPlus)
            ->link()
            ->visible(fn (): bool => self::canManageMainServices())
            ->modalHeading('Agregar servicio principal')
            ->modalDescription('Queda disponible de inmediato para todos los analistas en el registro RETAIL. El proveedor se elige con búsqueda libre.')
            ->modalSubmitActionLabel('Agregar')
            ->modalWidth('md')
            ->schema([
                TextInput::make('label')
                    ->label('Nombre del servicio')
                    ->placeholder('Ej.: Sesión de fisioterapia')
                    ->required()
                    ->minLength(RetailMainServiceCatalog::LABEL_MIN)
                    ->maxLength(RetailMainServiceCatalog::LABEL_MAX)
                    ->autofocus(),
                Textarea::make('note')
                    ->label('Motivo')
                    ->placeholder('Ej.: Lo solicitó la coordinación médica para los casos de rehabilitación.')
                    ->helperText('Obligatorio. Queda en el historial con su nombre y la fecha.')
                    ->required()
                    ->minLength(RetailMainServiceCatalog::NOTE_MIN)
                    ->maxLength(RetailMainServiceCatalog::NOTE_MAX)
                    ->rows(3),
            ])
            ->action(function (array $data, Action $action): void {
                abort_unless(self::canManageMainServices(), 403);

                $user = Auth::user();
                $result = RetailMainServiceCatalog::add((string) ($data['label'] ?? ''), (string) ($data['note'] ?? ''), $user instanceof User ? $user : null);

                if ($result['ok'] !== true) {
                    Notification::make()->title('No se agregó el servicio')->body($result['message'])->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title($result['reactivated'] ? 'Servicio activado de nuevo' : 'Servicio agregado')
                    ->body('«'.$result['label'].'» ya aparece en Servicios principales.')
                    ->success()
                    ->send();
            });
    }

    private function mainServicesHistoryAction(): Action
    {
        return Action::make('mainServicesHistory')
            ->label('Ver historial')
            ->icon(Heroicon::OutlinedClock)
            ->color('gray')
            ->link()
            ->visible(fn (): bool => self::canManageMainServices())
            ->modalHeading('Historial de servicios principales')
            ->modalDescription('Quién agregó o quitó cada servicio, cuándo y por qué. Últimos '.RetailMainServiceCatalog::HISTORY_LIMIT.' cambios.')
            ->modalWidth('4xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar')
            ->modalContent(function (): View {
                abort_unless(self::canManageMainServices(), 403);

                return view('filament.operations.telemedicine-patients.retail-main-services-history', ['rows' => RetailMainServiceCatalog::history()]);
            });
    }

    private function removeMainServiceAction(): Action
    {
        return Action::make('removeMainService')
            ->label('Quitar servicio')
            ->icon(Heroicon::OutlinedMinus)
            ->color('danger')
            ->link()
            ->visible(fn (): bool => self::canManageMainServices() && RetailMainServiceCatalog::removable() !== [])
            ->modalHeading('Quitar servicio principal')
            ->modalDescription('Deja de ofrecerse en el registro RETAIL. Las coordinaciones ya creadas con ese servicio no cambian, y se puede volver a agregar cuando haga falta. Telemedicina y AMD no se pueden quitar.')
            ->modalSubmitActionLabel('Quitar')
            ->modalWidth('md')
            ->schema([
                Select::make('service_id')
                    ->label('Servicio')
                    ->options(fn (): array => RetailMainServiceCatalog::removable())
                    ->required()
                    ->native(false),
                Textarea::make('note')
                    ->label('Motivo')
                    ->placeholder('Ej.: El proveedor dejó de prestar el servicio.')
                    ->helperText('Obligatorio. Queda en el historial con su nombre y la fecha.')
                    ->required()
                    ->minLength(RetailMainServiceCatalog::NOTE_MIN)
                    ->maxLength(RetailMainServiceCatalog::NOTE_MAX)
                    ->rows(3),
            ])
            ->action(function (array $data, Action $action): void {
                abort_unless(self::canManageMainServices(), 403);

                $user = Auth::user();
                $result = RetailMainServiceCatalog::remove((int) ($data['service_id'] ?? 0), (string) ($data['note'] ?? ''), $user instanceof User ? $user : null);

                if ($result['ok'] !== true) {
                    Notification::make()->title('No se quitó el servicio')->body($result['message'])->danger()->send();
                    $action->halt();

                    return;
                }

                $active = RetailMainServiceCatalog::active();
                $this->data['services'] = array_values(array_filter((array) ($this->data['services'] ?? []), fn (mixed $service): bool => in_array($service, $active, true)));

                Notification::make()
                    ->title('Servicio quitado')
                    ->body('«'.$result['label'].'» ya no aparece en Servicios principales.')
                    ->success()
                    ->send();
            });
    }

    private function providerLabel(mixed $key): ?string
    {
        if (! filled($key)) {
            return null;
        }

        return $this->providerLabelCache[(string) $key] ??= RetailServiceProviderCatalog::label($key);
    }

    /**
     * Equipo médico al que llegará el caso según lo elegido en Telemedicina y AMD.
     */
    private function teamLabelFor(Get $get): ?string
    {
        $teams = RetailServiceProviderCatalog::teamOptions();
        $services = (array) $get('services');

        foreach (RetailServiceProviderCatalog::TEAM_SERVICES as $service) {
            if (! in_array($service, $services, true)) {
                continue;
            }

            $key = $get('service_providers.'.RetailServiceRegistration::serviceFieldKey($service));

            if (is_string($key) && isset($teams[$key])) {
                return $teams[$key];
            }
        }

        return null;
    }

    private function summary(Get $get): HtmlString
    {
        $rows = [];

        foreach ((array) $get('services') as $service) {
            if (! in_array($service, RetailServiceRegistration::mainServices(), true)) {
                continue;
            }

            $rows[] = [
                'service' => $this->serviceTitle($service),
                'items' => null,
                'provider' => $this->providerLabel($get('service_providers.'.RetailServiceRegistration::serviceFieldKey($service))),
            ];
        }

        foreach (RetailServiceRegistration::categories() as $category => $config) {
            $names = collect((array) $get($category))
                ->map(fn (mixed $row): string => $category === 'medications'
                    ? RetailFarmadocMedications::name(data_get($row, 'name'))
                    : (is_array($row) ? trim((string) data_get($row, 'name')) : trim((string) $row)))
                ->filter()
                ->values()
                ->all();

            if ($names === []) {
                continue;
            }

            $rows[] = [
                'service' => $config['label'],
                'items' => $names,
                'provider' => $this->providerLabel($get($category.'_provider')),
            ];
        }

        return new HtmlString(view('filament.operations.resources.telemedicine-patients.partials.retail-services-summary', [
            'rows' => $rows,
            'teamLabel' => $this->teamLabelFor($get),
        ])->render());
    }
}
