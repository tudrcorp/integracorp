<?php

declare(strict_types=1);

namespace App\Filament\Operations\Pages;

use App\Enums\OperationReportFormat;
use App\Enums\OperationReportType;
use App\Filament\Concerns\AuthorizesDepartmentNavigation;
use App\Jobs\GenerateOperationReportJob;
use App\Models\OperationInventoryProduct;
use App\Models\OperationInventoryProductCategory;
use App\Models\OperationInventoryUbication;
use App\Support\Filament\FilamentIosButton;
use App\Support\Filament\Operations\OperationsSupplierScope;
use App\Support\Operations\OperationsDashboardMetrics;
use App\Support\Operations\Reports\CaseMedicationReportBuilder;
use App\Support\Operations\Reports\MedicationInvoiceReportBuilder;
use App\Support\Operations\Reports\MedicationDeliveryReportBuilder;
use App\Support\Operations\Reports\AccountsPayableStatusReportBuilder;
use App\Support\Operations\Reports\CashPaymentReportBuilder;
use App\Support\Operations\Reports\OperationInventoryReportAccess;
use App\Support\Operations\Reports\ServiceOrderStatusReportBuilder;
use App\Support\Operations\Reports\OperationInventoryReportBuilder;
use App\Support\Operations\Reports\OperationReportBuilder;
use App\Support\Operations\Reports\OperationReportFilters;
use App\Support\Operations\Reports\OperationReportGenerator;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use UnitEnum;

/**
 * Generador de reportes de Operaciones: servicios (`operation_service_statistics`),
 * inventario propio (Diagnomóvil), solo para analistas TDG con permiso de inventario
 * ({@see OperationInventoryReportAccess}), facturas de medicamentos con su permiso
 * ({@see MedicationInvoiceReportBuilder::allows()}), y medicamentos cubiertos/no
 * cubiertos por caso ({@see CaseMedicationReportBuilder}), y órdenes de servicio y
 * cuentas por pagar por estatus, cada uno con su permiso propio
 * ({@see ServiceOrderStatusReportBuilder}, {@see AccountsPayableStatusReportBuilder}),
 * y pagos de contado ({@see CashPaymentReportBuilder}), también con permiso propio.
 *
 * Tres pasos en una sola pantalla: tipo, periodo (con filtros opcionales
 * plegados) y formato. Lo pequeño se descarga al instante; el detalle grande
 * se genera en cola y aparece en «Mis reportes recientes».
 */
class GeneradorDeReportes extends Page
{
    use AuthorizesDepartmentNavigation;

    protected static ?string $navigationLabel = 'Generador de reportes';

    protected static ?string $title = 'Generador de reportes';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'REPORTES';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'generador-de-reportes';

    /**
     * Opciones de filtros cacheadas: valores distintos de columnas indexadas.
     */
    private const FILTER_OPTIONS_TTL_SECONDS = 600;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * Archivos que se están generando en cola para este usuario.
     *
     * @var list<string>
     */
    public array $pendingReports = [];

    /**
     * @var array{key: string, count: int}|null
     */
    private ?array $countMemo = null;

    public function mount(): void
    {
        $this->form->fill([
            'type' => OperationReportType::ServiceDetail->value,
            'period' => OperationReportFilters::PERIOD_THIS_MONTH,
            'format' => OperationReportFormat::Excel->value,
        ]);
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'Elija el reporte, el periodo y el formato. Incluye servicios, medicamentos por caso'
            .(OperationInventoryReportAccess::allows() ? ', inventario Diagnomóvil' : '')
            .(MedicationInvoiceReportBuilder::allows() ? ', facturas a pacientes' : '')
            .(ServiceOrderStatusReportBuilder::allows() || AccountsPayableStatusReportBuilder::allows() || CashPaymentReportBuilder::allows() ? ', órdenes de servicio, cuentas por pagar y pagos de contado' : '')
            .'.';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('1. ¿Qué reporte necesita?')
                    ->schema([
                        ViewField::make('type')
                            ->hiddenLabel()
                            ->view('filament.operations.pages.partials.report-type-picker')
                            ->viewData(['groups' => self::typeGroups()])
                            ->required()
                            ->in(fn (): array => array_column(self::availableTypes(), 'value'))
                            ->live()
                            ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                                $type = OperationReportType::tryFrom((string) $state);
                                $format = OperationReportFormat::tryFrom((string) $get('format'));

                                if ($type !== null && ($format === null || ! $type->supportsFormat($format))) {
                                    $set('format', $type->formats()[0]->value);
                                }
                            }),
                    ])
                    ->columnSpanFull(),
                Section::make('2. Periodo')
                    ->description(fn (Get $get): string => match (true) {
                        self::selectedType($get)?->isInventory() ?? false => 'Por fecha del movimiento de inventario.',
                        self::selectedType($get)?->isMedicationInvoices() ?? false => 'Por fecha de emisión de la factura.',
                        self::selectedType($get)?->isCaseMedications() ?? false => 'Por fecha en que el médico asignó el medicamento al caso.',
                        self::selectedType($get)?->isMedicationDeliveries() ?? false => 'Por fecha de emisión de la orden de servicio de medicamentos.',
                        self::selectedType($get)?->isServiceOrdersByStatus() ?? false => 'Por fecha de creación de la orden de servicio.',
                        self::selectedType($get)?->isAccountsPayableByStatus() ?? false => 'Por fecha de registro de la factura en cuentas por pagar.',
                        self::selectedType($get)?->isCashPayments() ?? false => 'Por fecha del pago de contado.',
                        default => 'Por fecha de inicio del servicio.',
                    })
                    ->visible(fn (Get $get): bool => self::selectedType($get)?->usesPeriod() ?? true)
                    ->schema([
                        ToggleButtons::make('period')
                            ->hiddenLabel()
                            ->options(OperationReportFilters::periodOptions())
                            ->inline()
                            ->required()
                            ->live(),
                        Grid::make(2)
                            ->visible(fn (Get $get): bool => $get('period') === OperationReportFilters::PERIOD_CUSTOM)
                            ->schema([
                                DatePicker::make('from')
                                    ->label('Desde')
                                    ->native(false)
                                    ->displayFormat('d/m/Y')
                                    ->maxDate(now())
                                    ->required(fn (Get $get): bool => $get('period') === OperationReportFilters::PERIOD_CUSTOM)
                                    ->live(onBlur: true),
                                DatePicker::make('to')
                                    ->label('Hasta')
                                    ->native(false)
                                    ->displayFormat('d/m/Y')
                                    ->maxDate(now())
                                    ->afterOrEqual('from')
                                    ->required(fn (Get $get): bool => $get('period') === OperationReportFilters::PERIOD_CUSTOM)
                                    ->live(onBlur: true),
                            ]),
                        Section::make('Filtros de facturas (opcional)')
                            ->description('Déjelo vacío para incluir todas. Las anuladas se listan pero no suman al total.')
                            ->visible(fn (Get $get): bool => self::selectedType($get)?->isMedicationInvoices() ?? false)
                            ->compact()
                            ->schema([
                                Grid::make(['default' => 1, 'md' => 2])
                                    ->schema([
                                        Select::make('invoice_types')
                                            ->label('Tipo')
                                            ->multiple()
                                            ->placeholder('Todos')
                                            ->options(\App\Models\OperationMedicationInvoice::typeOptions())
                                            ->live(),
                                        Select::make('invoice_statuses')
                                            ->label('Estado de la factura')
                                            ->multiple()
                                            ->placeholder('Todos')
                                            ->options(MedicationInvoiceReportBuilder::statusOptions())
                                            ->live(),
                                    ]),
                            ]),
                        Section::make('Filtros de medicamentos (opcional)')
                            ->description('Déjelo vacío para incluir cubiertos y no cubiertos. El reporte trae detalle sin indicaciones y una conciliación por caso y paciente.')
                            ->visible(fn (Get $get): bool => self::selectedType($get)?->isCaseMedications() ?? false)
                            ->compact()
                            ->schema([
                                Select::make('coverages')
                                    ->label('Cobertura')
                                    ->multiple()
                                    ->placeholder('Todas')
                                    ->options(CaseMedicationReportBuilder::coverageOptions())
                                    ->live(),
                            ]),
                        Section::make('Filtros de entrega de medicamentos (opcional)')
                            ->description('Déjelos vacíos para incluir todo. Sin elegir estatus entran todas las órdenes menos las canceladas.')
                            ->visible(fn (Get $get): bool => self::selectedType($get)?->isMedicationDeliveries() ?? false)
                            ->compact()
                            ->schema([
                                Grid::make(['default' => 1, 'md' => 2])
                                    ->schema([
                                        Select::make('order_statuses')
                                            ->label('Estatus de la orden')
                                            ->multiple()
                                            ->placeholder('Todos menos canceladas')
                                            ->options(MedicationDeliveryReportBuilder::statusOptions())
                                            ->live(),
                                        Select::make('coverages')
                                            ->label('Cobertura')
                                            ->multiple()
                                            ->placeholder('Cubiertos y no cubiertos')
                                            ->helperText('Una orden entra si tiene al menos un medicamento con esa cobertura.')
                                            ->options(MedicationDeliveryReportBuilder::coverageOptions())
                                            ->live(),
                                    ]),
                            ]),
                        Section::make('Filtros de órdenes de servicio')
                            ->description('Elija los estatus que quiere ver (al menos uno). Documento del aliado y proveedor son opcionales.')
                            ->visible(fn (Get $get): bool => self::selectedType($get)?->isServiceOrdersByStatus() ?? false)
                            ->compact()
                            ->schema([
                                Grid::make(['default' => 1, 'md' => 2])
                                    ->schema([
                                        Select::make('order_statuses')
                                            ->label('Estatus de la orden')
                                            ->multiple()
                                            ->placeholder('Elija uno o más estatus')
                                            ->options(ServiceOrderStatusReportBuilder::statusOptions())
                                            ->required(fn (Get $get): bool => self::selectedType($get)?->isServiceOrdersByStatus() ?? false)
                                            ->validationMessages(['required' => 'Elija al menos un estatus de orden.'])
                                            ->live(),
                                        Select::make('document_statuses')
                                            ->label('Documento del Aliado de Servicio')
                                            ->multiple()
                                            ->placeholder('Todos')
                                            ->options(ServiceOrderStatusReportBuilder::documentOptions())
                                            ->live(),
                                        Select::make('order_suppliers')
                                            ->label('Proveedor')
                                            ->multiple()
                                            ->searchable()
                                            ->placeholder('Todos')
                                            ->options(fn (): array => Cache::remember('operation-reports:order-suppliers', self::FILTER_OPTIONS_TTL_SECONDS, fn (): array => ServiceOrderStatusReportBuilder::supplierOptions()))
                                            ->live()
                                            ->columnSpanFull(),
                                    ]),
                            ]),
                        Section::make('Filtros de cuentas por pagar')
                            ->description('Elija los estatus que quiere ver (al menos uno). El proveedor es opcional.')
                            ->visible(fn (Get $get): bool => self::selectedType($get)?->isAccountsPayableByStatus() ?? false)
                            ->compact()
                            ->schema([
                                Grid::make(['default' => 1, 'md' => 2])
                                    ->schema([
                                        Select::make('payable_statuses')
                                            ->label('Estatus de la cuenta por pagar')
                                            ->multiple()
                                            ->placeholder('Elija uno o más estatus')
                                            ->options(AccountsPayableStatusReportBuilder::statusOptions())
                                            ->required(fn (Get $get): bool => self::selectedType($get)?->isAccountsPayableByStatus() ?? false)
                                            ->validationMessages(['required' => 'Elija al menos un estatus de cuenta por pagar.'])
                                            ->live(),
                                        Select::make('payable_suppliers')
                                            ->label('Proveedor')
                                            ->multiple()
                                            ->searchable()
                                            ->placeholder('Todos')
                                            ->options(fn (): array => Cache::remember('operation-reports:payable-suppliers', self::FILTER_OPTIONS_TTL_SECONDS, fn (): array => AccountsPayableStatusReportBuilder::supplierOptions()))
                                            ->live(),
                                    ]),
                            ]),
                        Section::make('Filtros de pagos de contado')
                            ->description('Elija los estatus que quiere ver (al menos uno). Tipo, moneda y proveedor son opcionales.')
                            ->visible(fn (Get $get): bool => self::selectedType($get)?->isCashPayments() ?? false)
                            ->compact()
                            ->schema([
                                Grid::make(['default' => 1, 'md' => 2])
                                    ->schema([
                                        Select::make('cash_statuses')
                                            ->label('Estatus del pago')
                                            ->multiple()
                                            ->placeholder('Elija uno o ambos estatus')
                                            ->options(CashPaymentReportBuilder::statusOptions())
                                            ->required(fn (Get $get): bool => self::selectedType($get)?->isCashPayments() ?? false)
                                            ->validationMessages(['required' => 'Elija al menos un estatus del pago de contado.'])
                                            ->live(),
                                        Select::make('cash_kinds')
                                            ->label('Tipo de pago')
                                            ->multiple()
                                            ->placeholder('Individuales y masivos')
                                            ->options(CashPaymentReportBuilder::kindOptions())
                                            ->live(),
                                        Select::make('cash_currencies')
                                            ->label('Moneda del pago')
                                            ->multiple()
                                            ->placeholder('Todas')
                                            ->options(CashPaymentReportBuilder::currencyOptions())
                                            ->live(),
                                        Select::make('cash_suppliers')
                                            ->label('Proveedor')
                                            ->multiple()
                                            ->searchable()
                                            ->placeholder('Todos')
                                            ->options(fn (): array => Cache::remember('operation-reports:cash-suppliers', self::FILTER_OPTIONS_TTL_SECONDS, fn (): array => CashPaymentReportBuilder::supplierOptions()))
                                            ->live(),
                                    ]),
                            ]),
                        Section::make('Filtros (opcional)')
                            ->description('Déjelos vacíos para incluir todo.')
                            ->visible(fn (Get $get): bool => ! (self::selectedType($get)?->isInventory() ?? false)
                                && ! (self::selectedType($get)?->isMedicationInvoices() ?? false)
                                && ! (self::selectedType($get)?->isCaseMedications() ?? false)
                                && ! (self::selectedType($get)?->isMedicationDeliveries() ?? false)
                                && ! (self::selectedType($get)?->isOrdersOrPayables() ?? false))
                            ->collapsible()
                            ->collapsed()
                            ->compact()
                            ->schema([
                                Grid::make(['default' => 1, 'md' => 2])
                                    ->schema([
                                        self::filterSelect('statuses', 'Estatus del servicio', 'service_status'),
                                        self::filterSelect('coverages', 'Cobertura', 'coverage'),
                                        self::filterSelect('business_lines', 'Línea de negocio', 'business_line'),
                                        self::filterSelect('services', 'Servicio', 'service'),
                                        self::filterSelect('service_providers', 'Proveedor de servicio', 'service_provider')
                                            ->columnSpanFull(),
                                    ]),
                            ]),
                    ])
                    ->columnSpanFull(),
                Section::make(fn (Get $get): string => self::selectedType($get)?->usesPeriod() ? 'Filtros de inventario (opcional)' : '2. Filtros de inventario (opcional)')
                    ->description(fn (Get $get): string => self::selectedType($get)?->usesPeriod()
                        ? 'Déjelos vacíos para incluir todo el inventario.'
                        : 'Este reporte muestra la existencia al momento de generarlo. Déjelos vacíos para incluir todo.')
                    ->visible(fn (Get $get): bool => self::selectedType($get)?->isInventory() ?? false)
                    ->schema([
                        Grid::make(['default' => 1, 'md' => 2])
                            ->schema([
                                Select::make('ubications')
                                    ->label('Ubicación')
                                    ->multiple()
                                    ->placeholder('Todas')
                                    ->options(fn (): array => self::inventoryOptions('ubications'))
                                    ->live(),
                                Select::make('categories')
                                    ->label('Categoría')
                                    ->multiple()
                                    ->searchable()
                                    ->placeholder('Todas')
                                    ->options(fn (): array => self::inventoryOptions('categories'))
                                    ->live(),
                                Select::make('products')
                                    ->label('Producto')
                                    ->multiple()
                                    ->searchable()
                                    ->placeholder('Todos')
                                    ->helperText('Busque por nombre o código.')
                                    ->options(fn (): array => self::inventoryOptions('products'))
                                    ->live(),
                                Select::make('stock_statuses')
                                    ->label('Estado del stock')
                                    ->multiple()
                                    ->placeholder('Todos')
                                    ->options(OperationReportFilters::stockStatusOptions())
                                    ->helperText(fn (): string => 'Stock bajo: hasta '.OperationInventoryReportBuilder::lowStockThreshold().' unidades.')
                                    ->visible(fn (Get $get): bool => self::selectedType($get) === OperationReportType::InventoryGeneral)
                                    ->live(),
                            ]),
                    ])
                    ->columnSpanFull(),
                Section::make('3. Formato')
                    ->schema([
                        ToggleButtons::make('format')
                            ->hiddenLabel()
                            ->options(fn (Get $get): array => collect(self::selectedType($get)?->formats() ?? OperationReportFormat::cases())
                                ->mapWithKeys(fn (OperationReportFormat $format): array => [$format->value => $format->label()])
                                ->all())
                            ->icons(collect(OperationReportFormat::cases())
                                ->mapWithKeys(fn (OperationReportFormat $format): array => [$format->value => $format->icon()])
                                ->all())
                            ->inline()
                            ->required()
                            ->live(),
                        Placeholder::make('summary')
                            ->hiddenLabel()
                            ->content(fn (Get $get): HtmlString => $this->summaryHtml($get)),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('operation-report-generator-form')
                    ->livewireSubmitHandler('generate')
                    ->footer([
                        Actions::make([
                            Action::make('generate')
                                ->label('Generar reporte')
                                ->icon(Heroicon::OutlinedArrowDownTray)
                                ->color('primary')
                                ->submit('generate')
                                ->extraAttributes([
                                    'class' => FilamentIosButton::extraClassForFilamentColor('primary'),
                                ]),
                        ])->fullWidth(false),
                    ]),
                View::make('filament.operations.pages.partials.recent-reports'),
            ]);
    }

    public function generate(): ?BinaryFileResponse
    {
        $data = $this->form->getState();
        $user = Auth::user();

        if ($user === null) {
            return null;
        }

        $type = OperationReportType::from((string) $data['type']);
        $format = OperationReportFormat::from((string) $data['format']);

        if ($type->isInventory() && ! OperationInventoryReportAccess::allows()) {
            $this->notifyError('Sin acceso', 'No tiene permiso para generar reportes de inventario.');

            return null;
        }

        if ($type->isMedicationInvoices() && ! MedicationInvoiceReportBuilder::allows()) {
            $this->notifyError('Sin acceso', 'No tiene permiso para generar el reporte de facturas de medicamentos.');

            return null;
        }

        if (! OperationReportGenerator::userCanGenerate($type)) {
            $this->notifyError('Sin acceso', 'No tiene permiso para generar el reporte «'.$type->label().'».');

            return null;
        }

        if (! $type->supportsFormat($format)) {
            $this->notifyError('Formato no disponible', '«'.$type->label().'» solo se genera en '.implode(', ', array_map(fn (OperationReportFormat $f): string => $f->label(), $type->formats())).'.');

            return null;
        }

        try {
            $filters = OperationReportFilters::fromArray($data);
        } catch (InvalidArgumentException $exception) {
            $this->notifyError('Revise el periodo', $exception->getMessage());

            return null;
        }

        if (($type->isServiceOrdersByStatus() && $filters->orderStatuses === []) || ($type->isAccountsPayableByStatus() && $filters->payableStatuses === []) || ($type->isCashPayments() && $filters->cashStatuses === [])) {
            $this->notifyError('Elija los estatus', 'Indique al menos un estatus para armar el reporte.', 'warning');

            return null;
        }

        $count = OperationReportBuilder::count($type, $filters);

        if ($count === 0) {
            $this->notifyError('No hay datos', 'No hay '.$type->rowNoun()[1].' para '.($type->usesPeriod() ? 'el periodo y ' : '').'los filtros seleccionados.', 'warning');

            return null;
        }

        $filename = OperationReportGenerator::filename($type, $format);

        if (OperationReportGenerator::shouldQueue($type, $format, $count)) {
            GenerateOperationReportJob::dispatch($type->value, $format->value, $filters->toArray(), (int) $user->getAuthIdentifier(), $filename);
            $this->pendingReports[] = $filename;

            Notification::make()
                ->title('Estamos generando su reporte')
                ->body(number_format($count, 0, ',', '.').' '.$type->rowNoun()[$count === 1 ? 0 : 1].'. Puede seguir trabajando: aparecerá en «Mis reportes recientes» y en la campana.')
                ->info()
                ->send();

            return null;
        }

        try {
            OperationReportGenerator::store($type, $format, $filters, (int) $user->getAuthIdentifier(), $filename);
        } catch (Throwable $exception) {
            report($exception);
            $this->notifyError('No se pudo generar el reporte', 'Intente nuevamente. Si el problema continúa, acote el periodo.');

            return null;
        }

        $path = OperationReportGenerator::absolutePathFor((int) $user->getAuthIdentifier(), $filename);

        return $path === null ? null : response()->download($path, $filename, ['Content-Type' => $format->mimeType()]);
    }

    /**
     * Revisa si los reportes en cola ya están listos (la vista sólo sondea
     * mientras haya alguno pendiente).
     */
    public function checkPendingReports(): void
    {
        $userId = (int) Auth::id();
        $ready = array_values(array_filter(
            $this->pendingReports,
            fn (string $filename): bool => OperationReportGenerator::exists($userId, $filename),
        ));

        if ($ready === []) {
            return;
        }

        $this->pendingReports = array_values(array_diff($this->pendingReports, $ready));

        Notification::make()
            ->title(count($ready) === 1 ? 'Su reporte está listo' : 'Sus reportes están listos')
            ->body('Descárguelo en «Mis reportes recientes».')
            ->success()
            ->send();
    }

    /**
     * @return list<array{name: string, label: string, size: string, created_at: \Carbon\CarbonImmutable, format: OperationReportFormat|null}>
     */
    public function getRecentReportsProperty(): array
    {
        $userId = Auth::id();

        return $userId === null ? [] : OperationReportGenerator::recent((int) $userId);
    }

    public function downloadUrl(string $filename): string
    {
        return route('operations.reports.download', ['file' => $filename]);
    }

    private function summaryHtml(Get $get): HtmlString
    {
        $type = self::selectedType($get);
        $format = OperationReportFormat::tryFrom((string) $get('format'));

        if ($type === null) {
            return new HtmlString('');
        }

        try {
            $count = $this->matchingCount($type, OperationReportFilters::fromArray([
                'period' => $get('period'),
                'from' => $get('from'),
                'to' => $get('to'),
                'statuses' => $get('statuses'),
                'coverages' => $type->isInventory() || $type->isMedicationInvoices() ? [] : $get('coverages'),
                'business_lines' => $get('business_lines'),
                'services' => $get('services'),
                'service_providers' => $get('service_providers'),
                'ubications' => $get('ubications'),
                'categories' => $get('categories'),
                'products' => $get('products'),
                'stock_statuses' => $type === OperationReportType::InventoryGeneral ? $get('stock_statuses') : [],
                'invoice_statuses' => $type->isMedicationInvoices() ? $get('invoice_statuses') : [],
                'invoice_types' => $type->isMedicationInvoices() ? $get('invoice_types') : [],
                'order_statuses' => $get('order_statuses'),
                'document_statuses' => $get('document_statuses'),
                'order_suppliers' => $get('order_suppliers'),
                'payable_statuses' => $get('payable_statuses'),
                'payable_suppliers' => $get('payable_suppliers'),
                'cash_statuses' => $get('cash_statuses'),
                'cash_kinds' => $get('cash_kinds'),
                'cash_currencies' => $get('cash_currencies'),
                'cash_suppliers' => $get('cash_suppliers'),
            ]));
        } catch (InvalidArgumentException $exception) {
            return new HtmlString('<p class="text-sm text-amber-700 dark:text-amber-400">'.e($exception->getMessage()).'</p>');
        }

        if (($type->isServiceOrdersByStatus() && blank($get('order_statuses'))) || ($type->isAccountsPayableByStatus() && blank($get('payable_statuses'))) || ($type->isCashPayments() && blank($get('cash_statuses')))) {
            return new HtmlString('<p class="text-sm text-amber-700 dark:text-amber-400">Elija al menos un estatus en los filtros para ver cuántos registros incluirá el reporte.</p>');
        }

        $formatted = number_format($count, 0, ',', '.');
        [$singular, $plural] = $type->rowNoun();
        $headline = $count === 0
            ? 'No hay '.$plural.' con estos criterios.'
            : 'Se incluirán <strong>'.$formatted.'</strong> '.($count === 1 ? $singular : $plural).'.';

        $hint = match (true) {
            $count === 0 => $type->usesPeriod() ? 'Amplíe el periodo o quite filtros.' : 'Quite filtros para ver más resultados.',
            $format === OperationReportFormat::Pdf && $type->isDetail() && $count > OperationReportGenerator::PDF_ROW_LIMIT => 'El PDF mostrará los primeros '.number_format(OperationReportGenerator::PDF_ROW_LIMIT, 0, ',', '.').' y se generará en segundo plano. Para el listado completo use Excel o CSV.',
            $format === OperationReportFormat::Pdf && $type->hasManyRows() => 'El PDF (hasta '.number_format(OperationReportGenerator::PDF_ROW_LIMIT, 0, ',', '.').' filas) se generará en segundo plano y le avisaremos al terminar.',
            $format !== null && OperationReportGenerator::shouldQueue($type, $format, $count) => 'Es un reporte grande: se generará en segundo plano y le avisaremos al terminar.',
            default => 'La descarga es inmediata.',
        };

        return new HtmlString(
            '<div class="flex flex-col gap-0.5 rounded-xl bg-gray-50 px-4 py-3 text-sm dark:bg-white/5">'
            .'<span class="text-gray-900 dark:text-white">'.$headline.'</span>'
            .'<span class="text-gray-500 dark:text-gray-400">'.e($hint).'</span>'
            .'</div>'
        );
    }

    private function matchingCount(OperationReportType $type, OperationReportFilters $filters): int
    {
        $key = $type->value.'|'.md5(serialize($filters->toArray()));

        if ($this->countMemo !== null && $this->countMemo['key'] === $key) {
            return $this->countMemo['count'];
        }

        $count = OperationReportBuilder::count($type, $filters);
        $this->countMemo = ['key' => $key, 'count' => $count];

        return $count;
    }

    private static function selectedType(Get $get): ?OperationReportType
    {
        return OperationReportType::tryFrom((string) $get('type'));
    }

    /**
     * Tipos que el usuario puede generar: el inventario y la facturación solo con su permiso.
     *
     * @return list<OperationReportType>
     */
    private static function availableTypes(): array
    {
        return array_merge(...array_column(self::typeGroups(), 'types'));
    }

    /**
     * @return list<array{label: string, types: list<OperationReportType>}>
     */
    private static function typeGroups(): array
    {
        $groups = [
            ['label' => 'Servicios', 'types' => OperationReportType::forGroup(OperationReportType::GROUP_SERVICES)],
            ['label' => 'Medicamentos', 'types' => OperationReportType::forGroup(OperationReportType::GROUP_MEDICATIONS)],
        ];

        if (OperationInventoryReportAccess::allows()) {
            $groups[] = ['label' => 'Inventario Diagnomóvil', 'types' => OperationReportType::forGroup(OperationReportType::GROUP_INVENTORY)];
        }

        if (MedicationInvoiceReportBuilder::allows()) {
            $groups[] = ['label' => 'Facturación', 'types' => OperationReportType::forGroup(OperationReportType::GROUP_BILLING)];
        }

        /** Cada reporte de esta sección tiene su propio permiso: solo se listan los permitidos. */
        $ordersAndPayables = array_values(array_filter(
            OperationReportType::forGroup(OperationReportType::GROUP_ORDERS_PAYABLES),
            fn (OperationReportType $type): bool => OperationReportGenerator::userCanGenerate($type),
        ));

        if ($ordersAndPayables !== []) {
            $groups[] = ['label' => 'Órdenes y cuentas por pagar', 'types' => $ordersAndPayables];
        }

        return $groups;
    }

    /**
     * Opciones de los filtros de inventario (catálogos cortos, cacheados).
     *
     * @return array<int, string>
     */
    private static function inventoryOptions(string $catalog): array
    {
        return Cache::remember(
            'operation-reports:inventory-options:'.$catalog,
            self::FILTER_OPTIONS_TTL_SECONDS,
            fn (): array => match ($catalog) {
                'ubications' => OperationInventoryUbication::query()->orderBy('name')->pluck('name', 'id')->all(),
                'categories' => OperationInventoryProductCategory::query()->orderBy('name')->pluck('name', 'id')->all(),
                'products' => OperationInventoryProduct::query()
                    ->orderBy('name')
                    ->limit(2000)
                    ->get(['id', 'code', 'name'])
                    ->mapWithKeys(fn (OperationInventoryProduct $product): array => [$product->id => $product->name.' · '.$product->code])
                    ->all(),
                default => [],
            },
        );
    }

    private static function filterSelect(string $name, string $label, string $column): Select
    {
        return Select::make($name)
            ->label($label)
            ->multiple()
            ->searchable()
            ->placeholder('Todos')
            ->options(fn (): array => self::distinctValues($column))
            ->live();
    }

    /**
     * Valores presentes en la columna, dentro del alcance del usuario.
     *
     * @return array<string, string>
     */
    private static function distinctValues(string $column): array
    {
        $user = Auth::user();
        $scopeKey = OperationsSupplierScope::currentSupplierId()
            ?? (in_array('ATENMEDI', is_array($user?->departament) ? $user->departament : [], true) ? 'atenmedi' : 'tdg');

        return Cache::remember(
            'operation-reports:options:'.$column.':'.$scopeKey,
            self::FILTER_OPTIONS_TTL_SECONDS,
            fn (): array => OperationsDashboardMetrics::statisticsQuery()
                ->whereNotNull($column)
                ->where($column, '<>', '')
                ->distinct()
                ->orderBy($column)
                ->limit(500)
                ->pluck($column, $column)
                ->all(),
        );
    }

    private function notifyError(string $title, string $body, string $status = 'danger'): void
    {
        Notification::make()
            ->title($title)
            ->body($body)
            ->status($status)
            ->send();
    }
}
