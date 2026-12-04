<?php

declare(strict_types=1);

it('recurso generador de planes expone menu accesible para usuarios autenticados', function (): void {
    $resource = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/PlanGeneratorResource.php');
    $table = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/Tables/PlanGeneratorsTable.php');
    $pdfAccess = file_get_contents(dirname(__DIR__, 2).'/app/Support/PlanGeneratorPdfAccess.php');

    expect($resource)
        ->toContain('Generador de Planes')
        ->toContain('$navigationGroup = \'SOLICITUDES\'')
        ->toContain('$navigationSort = 4')
        ->not->toContain('userCanAccessPlanGenerators')
        ->not->toContain('SUPERADMIN');

    expect($pdfAccess)
        ->toContain('Auth::check()');

    expect($table)
        ->toContain('Generador de planes')
        ->toContain('ColumnGroup::make')
        ->toContain('control_number')
        ->toContain('SelectFilter::make(\'status\')')
        ->toContain('PRE-APROBADO');
});

it('estatus del plan usa PRE-APROBADO como valor por defecto', function (): void {
    $form = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/Schemas/PlanGeneratorForm.php');
    $migration = file_get_contents(dirname(__DIR__, 2).'/database/migrations/2026_06_30_113602_change_plan_generators_status_default_to_pre_aprobado.php');

    expect($form)
        ->toContain('Select::make(\'status\')')
        ->toContain('->default(\'PRE-APROBADO\')')
        ->toContain('\'PRE-APROBADO\' => \'PRE-APROBADO\'');

    expect($migration)
        ->toContain('->default(\'PRE-APROBADO\')->change()');
});

it('crear plan generado redirige a la infolist del registro creado', function (): void {
    $create = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/Pages/CreatePlanGenerator.php');

    expect($create)
        ->toContain('protected function getRedirectUrl(): string')
        ->toContain("PlanGeneratorResource::getUrl('view', ['record' => \$this->getRecord()])");
});

it('aprobar cotizacion mantiene PRE-APROBADO y ofrece destinos de preafiliacion', function (): void {
    $view = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/Pages/ViewPlanGenerator.php');
    $resource = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/PlanGeneratorResource.php');
    $session = file_get_contents(dirname(__DIR__, 2).'/app/Support/PlanGenerators/PlanGeneratorPreAffiliationSession.php');
    $tracker = file_get_contents(dirname(__DIR__, 2).'/app/Support/UserSessionAuditTracker.php');
    $affiliationForm = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/Affiliations/Schemas/AffiliationForm.php');
    $corporateForm = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/AffiliationCorporates/Schemas/AffiliationCorporateForm.php');

    expect($view)
        ->toContain('Action::make(\'approveQuote\')')
        ->toContain('Aprobar cotización')
        ->toContain('->modalSubmitAction(false)')
        ->toContain('pre-affiliation-modal')
        ->toContain('modalContent')
        ->toContain('public function approveQuote(string $destination): void')
        ->not->toContain('\'status\' => \'APROBADA\'')
        ->toContain('AUDIT_BUSINESS_PLAN_GENERATOR_PRE_AFFILIATION_STARTED')
        // Individual y corporativo abren primero el selector de cobertura en la
        // misma modal (ver PlanGeneratorPreAffiliationFlowTest); solo Nuevos
        // Negocios guarda la sesión y redirige de una.
        ->toContain('PlanGeneratorPreAffiliationSession::store($plan, PlanGeneratorPreAffiliationSession::TYPE_NEW_BUSINESS)')
        ->toContain("\$this->replaceMountedAction('chooseIndividualCoverage')")
        ->toContain("\$this->replaceMountedAction('chooseCorporateCoverages')")
        ->toContain('AffiliationResource::getUrl(\'create\'')
        ->toContain('PlanGeneratorResource::getUrl(\'register-company\'')
        ->toContain("PlanGeneratorResource::getUrl('pre-affiliation-population'")
        ->toContain('permanece en estatus PRE-APROBADO')
        ->toContain('=== \'PRE-APROBADO\'');

    expect($resource)
        ->toContain('RegisterCompany')
        ->toContain('\'register-company\' => RegisterCompany::route(\'/{record}/register-company\')')
        ->toContain("'pre-affiliation-population' => PreAffiliationPopulation::route('/{record}/pre-affiliation-population')");

    expect($session)
        ->toContain('SESSION_KEY = \'plan_generator_pre_affiliation\'')
        ->toContain('TYPE_INDIVIDUAL = \'individual\'')
        ->toContain('TYPE_CORPORATE = \'corporate\'')
        ->toContain("TYPE_NEW_BUSINESS = 'new_business'")
        ->toContain('session()->put(\'data_records\', $payload[\'data_records\'])')
        ->toContain('session()->put(\'persons\', $payload[\'total_persons\'])');

    expect($tracker)
        ->toContain('PlanGeneratorPreAffiliationSession::forget()');

    $modal = file_get_contents(dirname(__DIR__, 2).'/resources/views/filament/business/plan-generators/pre-affiliation-modal.blade.php');

    expect($modal)
        ->toContain('pg-pre-affiliation-modal')
        ->toContain('Pre-afiliar Individual')
        ->toContain('Pre-afiliar Grupo Corporativo')
        ->toContain('Pre-afiliar Nuevo Negocio')
        ->toContain('approveQuote(\'individual\')')
        ->toContain('approveQuote(\'corporate\')')
        ->toContain('approveQuote(\'new_business\')')
        ->toContain('permanecerá en estatus PRE-APROBADO')
        ->toContain('Preparando pre-afiliación')
        ->toContain('Redirigiendo…')
        ->toContain('messageFor(option)');

    expect($affiliationForm)
        ->toContain('PlanGeneratorPreAffiliationSession::isActive()')
        ->toContain('plan_generator_rates_summary');

    expect($corporateForm)
        ->toContain('PlanGeneratorPreAffiliationSession::isActive()')
        ->toContain('plan_generator_rates_summary');
});

it('vista de registro de empresa expone formulario con campos requeridos', function (): void {
    $page = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/Pages/RegisterCompany.php');
    $form = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/Schemas/RegisterCompanyForm.php');
    $migration = file_get_contents(dirname(__DIR__, 2).'/database/migrations/2026_06_30_115743_create_companies_table.php');

    expect($page)
        ->toContain('Registro de Empresa')
        ->toContain('public function save(): void')
        ->toContain('Company::create(')
        ->toContain('/{record}/register-company');

    expect($form)
        ->toContain('Nombre / Razón Social')
        ->toContain('TextInput::make(\'rif\')')
        ->toContain('TextInput::make(\'email\')')
        ->toContain('TextInput::make(\'phone\')')
        ->toContain('Textarea::make(\'address\')')
        ->toContain('payment_frequency')
        ->toContain('plan_generator_column_key');

    expect($migration)
        ->toContain('Schema::create(\'companies\'')
        ->toContain('plan_generator_id')
        ->toContain('$table->string(\'rif\')');

    expect(App\Models\Company::class)->toBeString();

    $company = new App\Models\Company;
    expect($company->getFillable())->toContain('name')
        ->toContain('rif')
        ->toContain('email')
        ->toContain('phone')
        ->toContain('address')
        ->toContain('plan_generator_id')
        ->toContain('payment_frequency')
        ->toContain('total_amount');
});

it('repeater de responsables expone los campos requeridos', function (): void {
    $repeater = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/Companies/Schemas/CompanyResponsibleRepeater.php');
    $registerForm = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/Schemas/RegisterCompanyForm.php');

    expect($repeater)
        ->toContain('Nombre y Apellido')
        ->toContain('Cédula de Identidad')
        ->toContain('TextInput::make(\'company\')')
        ->toContain('TextInput::make(\'phone\')')
        ->toContain('Select::make(\'state_id\')')
        ->toContain('Select::make(\'zone_id\')')
        ->toContain('TextInput::make(\'email\')')
        ->toContain('Nro. de Días Contratados')
        ->toContain('->columns([\'default\' => 1, \'sm\' => 2, \'xl\' => 4])')
        ->toContain('CompanyResponsibleDays::validationMessage');

    expect($registerForm)
        ->toContain('Tab::make(\'Empresa\')')
        ->toContain('Tab::make(\'Responsables\')')
        ->toContain('CompanyResponsibleRepeater::make(\'responsibles\'');

    $responsible = new App\Models\CompanyResponsible;
    expect($responsible->getFillable())
        ->toContain('full_name')
        ->toContain('identity_card')
        ->toContain('company')
        ->toContain('phone')
        ->toContain('email')
        ->toContain('state_id')
        ->toContain('zone_id')
        ->toContain('contracted_days');
});

it('valida que la suma de dias contratados no exceda la poblacion del plan', function (): void {
    $validator = App\Support\Companies\CompanyResponsibleDays::class;

    $responsibles = [
        ['full_name' => 'Ana', 'contracted_days' => 40],
        ['full_name' => 'Luis', 'contracted_days' => 70],
    ];

    expect($validator::sumContractedDays($responsibles))->toBe(110)
        ->and($validator::validationMessage($responsibles, 101))->toContain('no puede exceder')
        ->and($validator::validationMessage($responsibles, 110))->toBeNull()
        ->and($validator::validationMessage($responsibles, 200))->toBeNull()
        ->and($validator::validationMessage($responsibles, null))->toBeNull()
        ->and($validator::helperText($responsibles, 200))->toContain('Disponibles: 90');
});

it('recurso de nuevos negocios se publica en el grupo AFILIACIONES', function (): void {
    $resource = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/Companies/CompanyResource.php');
    $table = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/Companies/Tables/CompaniesTable.php');
    $listPage = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/Companies/Pages/ListCompanies.php');
    $form = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/Companies/Schemas/CompanyForm.php');

    expect($resource)
        ->toContain('NuevosNegociosCluster::class')
        ->toContain('Empresas')
        ->toContain('App\Models\Company')
        ->toContain('CompanyInfolist')
        ->toContain('ViewCompany')
        ->toContain('withSum(\'responsibles\', \'contracted_days\')');

    expect($listPage)
        ->toContain("protected static ?string \$title = 'Empresas'")
        ->toContain('getSubheading')
        ->toContain('overviewStats')
        ->toContain('Generador de planes')
        ->toContain('Ver asociados');

    expect($table)
        ->toContain('ColumnGroup::make')
        ->toContain('population_total')
        ->toContain('population_utilization')
        ->toContain('responsibles_sum_contracted_days')
        ->toContain('planGenerator.control_number')
        ->toContain('responsibles_count')
        ->toContain('planGenerator.name')
        ->toContain('emptyStateHeading')
        ->toContain('TernaryFilter::make(\'has_plan\')')
        ->toContain('ViewAction::make()');

    $infolist = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/Companies/Schemas/CompanyInfolist.php');
    $viewPage = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/Companies/Pages/ViewCompany.php');

    expect($infolist)
        ->toContain('Tabs::make(\'companyInfolistTabs\')')
        ->toContain('Tab::make(\'Empresa\')')
        ->toContain('Tab::make(\'Cotización\')')
        ->toContain('Tab::make(\'Responsables\')')
        ->toContain("Tab::make('Notas y Observaciones')")
        ->toContain('responsibles-associates-panel')
        ->toContain('Responsables y asociados')
        ->toContain('population_total')
        ->toContain('population_utilization');

    expect($viewPage)
        ->toContain('ViewRecord')
        ->toContain('EditAction::make()')
        ->toContain("Action::make('addObservation')");

    expect($form)
        ->toContain('Tab::make(\'Responsables\')')
        ->toContain('CompanyResponsibleRepeater::make(\'responsibles\'')
        ->toContain('->relationship()');
});

it('formulario generador incluye matrices alineadas con columnas compartidas', function (): void {
    $form = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/Schemas/PlanGeneratorForm.php');
    $stacked = file_get_contents(dirname(__DIR__, 2).'/resources/views/filament/business/plan-generators/stacked-matrices-editor.blade.php');
    $trait = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/Pages/Concerns/InteractsWithPlanGeneratorMatrix.php');

    expect($form)
        ->toContain('Tabs::make(\'planGeneratorFormTabs\')')
        ->toContain('TABS_CONTAINER')
        ->toContain('persistTab()')
        ->toContain('Cuerpo de la cotización')
        ->toContain('quotation_page_count')
        ->toContain('plan_page_number')
        ->toContain('quotation_pages')
        ->toContain('plan-generator-quotation')
        ->toContain('PlanGeneratorImageGallery')
        ->toContain('quotation-page-gallery-button')
        ->toContain('quotation-gallery-modal')
        ->toContain('Agregar columna')
        ->toContain('->collapsible()')
        ->toContain('->collapsed()')
        ->toContain('stacked-matrices-editor')
        ->toContain('include_monthly_total')
        ->toContain('Matrices del plan')
        ->toContain('Propuesta comercial')
        ->toContain('control_number')
        ->toContain('client_data')
        ->toContain("->afterStateUpdatedJs(<<<'JS'")
        ->toContain("\$set('name', \$state.toUpperCase());")
        ->toContain("\$set('client_data', \$state.toUpperCase());")
        ->toContain('PlanGeneratorAgentLookup::field()')
        ->toContain('issued_at')
        ->toContain('population_unit')
        ->toContain('ToggleButtons::make(\'population_unit\')')
        ->toContain('population_summary')
        ->toContain('ColorPicker::make(\'brand_color\')')
        ->toContain('PlanGeneratorBrandColor::DEFAULT')
        ->toContain('Hidden::make(\'rows\')')
        ->toContain('Hidden::make(\'rate_rows\')')
        ->toContain('normalizeColumns');

    expect($stacked)
        ->toContain('Beneficios del Plan')
        ->toContain('Tarifa individual Anual')
        ->toContain('$populationUnitLabel')
        ->toContain('pg-stacked-editor')
        ->toContain('addMatrixRow')
        ->toContain('addRateRow')
        ->toContain('setAllBenefitsIncluded')
        ->toContain('Marcar todos');

    expect($trait)->toContain('matrixFormStateForPersistence');
});

it('editor de beneficios usa select con catalogo, evita duplicados y permite crear', function (): void {
    $form = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/Schemas/PlanGeneratorForm.php');
    $stacked = file_get_contents(dirname(__DIR__, 2).'/resources/views/filament/business/plan-generators/stacked-matrices-editor.blade.php');
    // Las acciones del editor viven en el trait de filas, compartido con la
    // modal que deriva cotizaciones desde la tabla.
    $trait = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/Pages/Concerns/InteractsWithPlanGeneratorMatrixRows.php');

    expect($form)
        ->toContain('use App\Models\Benefit;')
        ->toContain('\'benefitOptions\'')
        ->toContain('->pluck(\'description\')');

    expect($stacked)
        ->toContain('<select')
        // El editor se comparte con la modal que deriva cotizaciones, así que
        // la ruta del estado es un parámetro y no `data` fijo (ver
        // PlanGeneratorDerivedQuotationTest).
        ->toContain('{{ $matrixStatePath }}.rows.{{ $rowKey }}.benefit_label')
        ->toContain('Seleccione un beneficio')
        ->toContain('benefitsUsedByOtherRows')
        ->toContain('createPlanGeneratorBenefit')
        ->toContain('Nuevo beneficio')
        ->toContain('$benefitSelectKey')
        ->toContain('wire:key="{{ $benefitSelectKey }}"')
        ->not->toContain('Definición del beneficio');

    expect($trait)
        ->toContain('public function createPlanGeneratorBenefit(')
        ->toContain('Benefit::query()->firstOrCreate(')
        ->toContain('Beneficio duplicado');
});

it('estado de matriz inicializa celdas por columna', function (): void {
    $rows = App\Support\PlanGenerators\PlanGeneratorMatrixState::ensureRowsHaveCells([
        'row-1' => ['benefit_label' => 'Test'],
    ], [
        ['column_key' => 'col-a', 'header_label' => 'Ideal 5K'],
    ]);

    expect($rows['row-1']['cells']['col-a']['is_selected'])->toBeFalse()
        ->and($rows['row-1']['cells']['col-a']['coverage_amount'])->toBeNull();
});

it('marcar todos incluye cada beneficio y conserva la cobertura', function (): void {
    $columns = [
        ['column_key' => 'col-a', 'header_label' => 'PLAN PRUEBA 5K'],
        ['column_key' => 'col-b', 'header_label' => 'PLAN PRUEBA 10K'],
    ];
    $rows = [
        'row-1' => [
            'benefit_label' => 'TELEMEDICINA',
            'cells' => [
                'col-a' => ['is_selected' => false, 'coverage_amount' => 5000],
                'col-b' => ['is_selected' => true, 'coverage_amount' => null],
            ],
        ],
        'row-2' => [
            'benefit_label' => 'LABORATORIO',
            'cells' => [],
        ],
    ];

    $marcadas = App\Support\PlanGenerators\PlanGeneratorMatrixState::withBenefitsIncluded($rows, $columns, true);

    expect($marcadas['row-1']['cells']['col-a']['is_selected'])->toBeTrue()
        ->and($marcadas['row-1']['cells']['col-a']['coverage_amount'])->toBe(5000)
        ->and($marcadas['row-1']['cells']['col-b']['is_selected'])->toBeTrue()
        ->and($marcadas['row-2']['cells']['col-a']['is_selected'])->toBeTrue()
        ->and($marcadas['row-2']['cells']['col-b']['is_selected'])->toBeTrue();

    $limpias = App\Support\PlanGenerators\PlanGeneratorMatrixState::withBenefitsIncluded($marcadas, $columns, false);

    expect($limpias['row-1']['cells']['col-a']['is_selected'])->toBeFalse()
        ->and($limpias['row-1']['cells']['col-a']['coverage_amount'])->toBe(5000)
        ->and($limpias['row-2']['cells']['col-b']['is_selected'])->toBeFalse();
});

it('infolist y vista muestran matrices alineadas del plan generado', function (): void {
    $infolist = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/Schemas/PlanGeneratorInfolist.php');
    $preview = file_get_contents(dirname(__DIR__, 2).'/resources/views/filament/business/plan-generators/stacked-matrices-preview.blade.php');
    $viewPage = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/Pages/ViewPlanGenerator.php');
    $resource = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/PlanGeneratorResource.php');
    $pdf = file_get_contents(dirname(__DIR__, 2).'/resources/views/documents/plan-generator-preview.blade.php');
    $pdfBody = file_get_contents(dirname(__DIR__, 2).'/resources/views/documents/partials/plan-generator-plan-body.blade.php');

    expect($infolist)
        ->toContain('Tabs::make(\'planGeneratorInfolistTabs\')')
        ->toContain('TABS_CONTAINER')
        ->toContain('persistTab()')
        ->toContain('Cuerpo de la cotización')
        ->toContain('stacked-matrices-preview')
        ->toContain('plan-pdf-trigger')
        ->toContain('PlanGeneratorPreviewBuilder')
        ->toContain('Propuesta comercial')
        ->toContain('control_number')
        ->toContain('population_summary');

    expect($infolist)
        ->toContain('brand_color')
        ->toContain('Color de la cotización PDF');

    expect($preview)
        ->toContain('Beneficios del Plan')
        ->toContain('Tarifa individual Anual')
        ->toContain('colspan="2"')
        ->toContain('matrix-column-colgroup')
        ->toContain('matrix-alignment-styles');

    expect($viewPage)
        ->toContain('planPdfPreview')
        ->toContain('plan-pdf-panel');

    expect($resource)
        ->toContain('ViewPlanGenerator')
        ->toContain('PlanGeneratorInfolist')
        ->toContain('canView');

    expect($pdf)->toContain('useQuotationBody')
        ->toContain('pdf-image-frame')
        ->toContain('A4 portrait')
        ->toContain('pdf-plan-margin-cell')
        ->toContain('$brandColor')
        ->toContain('brandColorBorder')
        ->toContain('plan-generator-plan-body');

    expect($pdfBody)->toContain('matrix-column-colgroup')
        ->toContain('usePdfWidths')
        ->toContain('pdf-benefits-title')
        ->toContain('class="benefit-col" style="width: {{ $leadPercent }}%;"')
        ->toContain('proposal-block')
        ->toContain('PlanGeneratorBrandColor::resolve')
        ->toContain('Propuesta Comercial')
        ->toContain('Nro. Control:')
        ->toContain('Datos del cliente:')
        ->toContain('$populationUnitLabel');
});

it('cuerpo de cotizacion sincroniza paginas y valida imagenes', function (): void {
    $synced = App\Support\PlanGenerators\PlanGeneratorQuotationState::syncImagePagesForQuotation([
        ['page_number' => 1, 'image' => 'a.jpg'],
        ['page_number' => 2, 'image' => 'b.jpg'],
        ['page_number' => 4, 'image' => 'c.jpg'],
    ], 4, 3);

    expect($synced)->toHaveCount(3)
        ->and(array_column($synced, 'page_number'))->toBe([1, 2, 4])
        ->and(App\Support\PlanGenerators\PlanGeneratorQuotationState::extractImagePath($synced[0]['image']))->toBe('a.jpg')
        ->and(App\Support\PlanGenerators\PlanGeneratorQuotationState::extractImagePath($synced[1]['image']))->toBe('b.jpg')
        ->and(App\Support\PlanGenerators\PlanGeneratorQuotationState::extractImagePath($synced[2]['image']))->toBe('c.jpg');

    expect(App\Support\PlanGenerators\PlanGeneratorQuotationState::toFileUploadState('plan-generator-quotation/a.jpg'))
        ->toBe(['plan-generator-quotation/a.jpg' => 'plan-generator-quotation/a.jpg'])
        ->and(App\Support\PlanGenerators\PlanGeneratorQuotationState::toFileUploadState(null))
        ->toBe([]);

    expect(App\Support\PlanGenerators\PlanGeneratorQuotationValidator::validationMessage(2, 1, [
        ['page_number' => 2, 'image' => null],
    ]))->toContain('debe incluir una imagen');

    expect(App\Support\PlanGenerators\PlanGeneratorQuotationValidator::validationMessage(3, 2, [
        ['page_number' => 1, 'image' => 'a.jpg'],
        ['page_number' => 3, 'image' => 'b.jpg'],
    ]))->toBeNull();

    expect(App\Support\PlanGenerators\PlanGeneratorQuotationState::extractImagePath([
        'plan-generator-quotation/factura.jpg' => 'plan-generator-quotation/factura.jpg',
    ]))->toBe('plan-generator-quotation/factura.jpg');

    expect(App\Support\PlanGenerators\PlanGeneratorQuotationValidator::validationMessage(3, 2, [
        ['page_number' => 1, 'image' => ['plan-generator-quotation/a.jpg' => 'plan-generator-quotation/a.jpg']],
        ['page_number' => 3, 'image' => ['plan-generator-quotation/b.jpg']],
    ]))->toBeNull();

    expect(App\Support\PlanGenerators\PlanGeneratorQuotationValidator::validationMessage(2, null, [
        ['page_number' => 1, 'image' => 'a.jpg'],
        ['page_number' => 2, 'image' => 'b.jpg'],
    ]))->toContain('Indique en qué página');
});

it('preview builder formatea montos y rutas pdf del plan generado', function (): void {
    $routes = file_get_contents(dirname(__DIR__, 2).'/routes/web.php');
    $controller = file_get_contents(dirname(__DIR__, 2).'/app/Http/Controllers/BusinessPlanGeneratorPdfController.php');

    expect(App\Support\PlanGenerators\PlanGeneratorPreviewBuilder::formatCoverageAmount(5000.0))->toBe('5.000')
        ->and(App\Support\PlanGenerators\PlanGeneratorPreviewBuilder::formatCoverageAmount(10000.0))->toBe('10.000')
        ->and(App\Support\PlanGenerators\PlanGeneratorPreviewBuilder::formatCoverageAmount(20000.0))->toBe('20.000')
        ->and(App\Support\PlanGenerators\PlanGeneratorPreviewBuilder::formatCoverageAmount(50000.5))->toBe('50.001')
        ->and(App\Support\PlanGenerators\PlanGeneratorPreviewBuilder::formatCoverageAmount(null))->toBe('')
        ->and(App\Support\PlanGenerators\PlanGeneratorPreviewBuilder::formatRateAmount(265.0))->toBe('265')
        ->and(App\Support\PlanGenerators\PlanGeneratorPreviewBuilder::formatRateAmount(1068.0))->toBe('1.068');

    expect($routes)
        ->toContain('business.plan-generators.pdf.preview')
        ->toContain('business.plan-generators.pdf.download')
        ->toContain('BusinessPlanGeneratorPdfController');

    expect($controller)
        ->toContain('PlanGeneratorPdfAccess')
        ->toContain('outputBinaryCached')
        ->toContain('preview')
        ->toContain('download');
});

it('columnas del plan se normalizan y alinean celdas en el mismo orden', function (): void {
    $ordered = App\Support\PlanGenerators\PlanGeneratorMatrixState::orderBenefitCellsForColumns([
        'col-b' => ['is_selected' => true, 'coverage_amount' => 100],
        'col-a' => ['is_selected' => false, 'coverage_amount' => null],
    ], [
        ['column_key' => 'col-a', 'header_label' => 'AS1'],
        ['column_key' => 'col-b', 'header_label' => 'AS2'],
    ]);

    expect(array_keys($ordered))->toBe(['col-a', 'col-b'])
        ->and($ordered['col-b']['is_selected'])->toBeTrue();

    expect(App\Support\PlanGenerators\PlanGeneratorMatrixState::normalizeColumns([
        ['column_key' => 'x', 'header_label' => 'Plan A'],
        ['header_label' => 'Sin key'],
        ['column_key' => 'y', 'header_label' => 'Plan B'],
    ]))->toHaveCount(2);

    $rateRows = App\Support\PlanGenerators\PlanGeneratorMatrixState::ensureRateRowsHaveCells([
        'rate-1' => ['age_range_label' => '0 - 30', 'population' => 29],
    ], [
        ['column_key' => 'col-a', 'header_label' => 'Especial US$ 5K'],
    ]);

    expect($rateRows['rate-1']['cells']['col-a']['rate_amount'])->toBeNull();
});

it('validador de poblacion exige que el total coincida con la suma por rango etario', function (): void {
    $validator = App\Support\PlanGenerators\PlanGeneratorPopulationValidator::class;

    expect($validator::parsePopulationTotal('101 personas'))->toBe(101)
        ->and($validator::sumRateRowPopulations([
            'r1' => ['population' => 29],
            'r2' => ['population' => 72],
        ]))->toBe(101)
        ->and($validator::validationMessage('101 personas', [
            'r1' => ['population' => 29],
            'r2' => ['population' => 72],
        ]))->toBeNull()
        ->and($validator::validationMessage('101 personas', [
            'r1' => ['population' => 10],
        ]))->toContain('debe ser igual a la suma')
        ->and($validator::helperText('1000', [
            'r1' => ['population' => 500],
            'r2' => ['population' => 500],
        ], 'meses'))->toContain('mes(es)');
});

it('enum de unidad de poblacion expone etiquetas y opciones', function (): void {
    $unit = App\Enums\PlanGeneratorPopulationUnit::class;

    expect($unit::Poblacion->label())->toBe('Población')
        ->and($unit::Meses->label())->toBe('Meses')
        ->and($unit::Dias->label())->toBe('Días')
        ->and($unit::Horas->label())->toBe('Horas')
        ->and($unit::resolve('horas'))->toBe($unit::Horas)
        ->and($unit::resolve(null))->toBe($unit::Poblacion)
        ->and($unit::options())->toHaveKeys(['poblacion', 'meses', 'dias', 'horas']);
});

it('layout de columnas alinea bloque de planes entre matrices', function (): void {
    $layout = App\Support\PlanGenerators\PlanGeneratorMatrixColumnLayout::class;

    expect($layout::LEAD_PERCENT + $layout::PLAN_BLOCK_PERCENT)->toEqual(100.0)
        ->and($layout::RATE_AGE_PERCENT + $layout::RATE_POP_PERCENT)->toEqual($layout::LEAD_PERCENT)
        ->and($layout::planColumnPercent(3))->toEqual($layout::PLAN_BLOCK_PERCENT / 3)
        ->and($layout::planColumnWidthMm(3))->toBe('28.33')
        ->and($layout::leadWidthMm())->toBe('85.00')
        ->and($layout::rateAgeWidthMm())->toBe('68.00')
        ->and($layout::ratePopWidthMm())->toBe('17.00');

    $colgroup = file_get_contents(dirname(__DIR__, 2).'/resources/views/filament/business/plan-generators/partials/matrix-column-colgroup.blade.php');
    expect($colgroup)
        ->toContain('PlanGeneratorMatrixColumnLayout')
        ->toContain('usePdfWidths')
        ->toContain('pg-col-rate-age')
        ->toContain('pg-col-lead')
        ->toContain('rateAgeWidthMm')
        ->toContain('leadWidthMm')
        ->toContain('pg-col-plan');
});

it('total grupal calcula anual semestral y trimestral por columna', function (): void {
    $columns = [
        ['column_key' => 'col-a', 'header_label' => 'Especial US$ 5K'],
        ['column_key' => 'col-b', 'header_label' => 'Especial US$ 10K'],
    ];

    $rateRows = [
        'r1' => [
            'age_range_label' => '0 - 30',
            'population' => 29,
            'cells' => [
                'col-a' => ['rate_amount' => 265],
                'col-b' => ['rate_amount' => 289],
            ],
        ],
        'r2' => [
            'age_range_label' => '31 - 65',
            'population' => 72,
            'cells' => [
                'col-a' => ['rate_amount' => 289],
                'col-b' => ['rate_amount' => 321],
            ],
        ],
    ];

    $totals = App\Support\PlanGenerators\PlanGeneratorGroupTotalCalculator::totalsByColumn($columns, $rateRows);

    expect($totals['annual']['col-a'])->toEqual(265 * 29 + 289 * 72)
        ->and($totals['semestral']['col-a'])->toEqual((265 * 29 + 289 * 72) / 2)
        ->and($totals['trimestral']['col-a'])->toEqual((265 * 29 + 289 * 72) / 4)
        ->and($totals['mensual']['col-a'])->toEqual((265 * 29 + 289 * 72) / 12)
        ->and(App\Support\PlanGenerators\PlanGeneratorGroupTotalCalculator::formatGroupTotal(28493.0))->toBe('$28.493')
        ->and(App\Support\PlanGenerators\PlanGeneratorGroupTotalCalculator::groupTotalRows(false))->toHaveCount(3)
        ->and(App\Support\PlanGenerators\PlanGeneratorGroupTotalCalculator::groupTotalRows(true))->toHaveCount(4)
        ->and(collect(App\Support\PlanGenerators\PlanGeneratorGroupTotalCalculator::groupTotalRows(true))->pluck('label')->last())->toBe('Total Mensual');

    $partial = file_get_contents(dirname(__DIR__, 2).'/resources/views/filament/business/plan-generators/partials/group-total-matrix.blade.php');
    expect($partial)
        ->toContain('Total Grupal')
        ->not->toContain('aria-hidden="true"')
        ->not->toContain('pg-col-rate-pop')
        ->toContain('groupTotalRows')
        ->toContain('includeMonthlyTotal');

    // El bloque de cálculos vive en partials, en el orden en que se imprime.
    $pdfBody = implode("\n", array_map(static fn (string $file): string => (string) file_get_contents(dirname(__DIR__, 2).'/resources/views/documents/partials/'.$file.'.blade.php'), ['plan-generator-plan-body', 'plan-generator-calc-rates', 'plan-generator-calc-group', 'plan-generator-calc-conditions']));
    expect($pdfBody)
        ->toContain('Total grupal')
        ->not->toMatch('/Total Grupal<\/th>\s*<th[^>]*>\s*<\/th>/');

    $benefitStatus = file_get_contents(dirname(__DIR__, 2).'/resources/views/filament/business/plan-generators/partials/benefit-cell-status-preview.blade.php');
    expect($benefitStatus)
        ->not->toContain('Incluido')
        ->toContain('bg-rose-100')
        ->toContain('−');
});

it('galeria de imagenes del generador de planes expone recurso y registro automatico', function (): void {
    $resource = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGeneratorImages/PlanGeneratorImageResource.php');
    $gallery = App\Support\PlanGenerators\PlanGeneratorImageGallery::class;
    $modal = file_get_contents(dirname(__DIR__, 2).'/resources/views/filament/business/plan-generators/quotation-gallery-modal.blade.php');
    $button = file_get_contents(dirname(__DIR__, 2).'/resources/views/filament/business/plan-generators/quotation-page-gallery-button.blade.php');
    $concern = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Business/Resources/PlanGenerators/Pages/Concerns/InteractsWithPlanGeneratorQuotationGallery.php');

    expect($resource)
        ->toContain('Galería de imágenes')
        ->toContain('PlanGeneratorImage::class');

    expect($gallery::nameFromPath('plan-generator-quotation/portada-2026.jpg'))->toBe('Portada 2026');

    expect($modal)
        ->toContain('selectQuotationGalleryImage')
        ->toContain('Galería de imágenes');

    expect($button)
        ->toContain('Elegir de la galería')
        ->toContain('openQuotationGalleryPicker');

    expect($concern)
        ->toContain('selectQuotationGalleryImage')
        ->toContain('quotationGalleryPickerPageNumber');
});
