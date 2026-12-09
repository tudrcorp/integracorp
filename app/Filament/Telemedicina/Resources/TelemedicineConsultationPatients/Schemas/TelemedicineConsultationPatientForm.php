<?php

namespace App\Filament\Telemedicina\Resources\TelemedicineConsultationPatients\Schemas;

use App\Enums\ClinicalServiceChannel;
use App\Models\NoPathologicalHistory;
use App\Models\OperationDocumentList;
use App\Models\OperationInventory;
use App\Models\TelemedicineCase;
use App\Models\TelemedicineConsultationPatient;
use App\Models\TelemedicineGeneralService;
use App\Models\TelemedicineListLaboratory;
use App\Models\TelemedicineListSpecialist;
use App\Models\TelemedicineListStudy;
use App\Models\TelemedicinePatient;
use App\Models\TelemedicinePriority;
use App\Models\TelemedicineServiceList;
use App\Models\User;
use App\Support\ClinicalEntitlements\ClinicalQuotaFormGuard;
use App\Support\ClinicalEntitlements\TelemedicineConsultationClinicalUi;
use App\Support\Filament\FilamentIosButton;
use App\Support\Filament\PatientAgeDisplay;
use App\Support\Operations\LabImagingResultsFollowUpRegistrar;
use App\Support\Telemedicine\ConsultationFormContext;
use App\Support\Telemedicine\ProvidesConsultationFormContext;
use App\Support\Telemedicine\TelemedicineAmdFollowUpVisit;
use App\Support\Telemedicine\TelemedicineCaseDischargeGuard;
use App\Support\Telemedicine\TelemedicineCaseTdgReassignmentCoordination;
use App\Support\Telemedicine\TelemedicineConsultationReference;
use App\Support\Telemedicine\TelemedicineConsultationSigningDoctor;
use App\Support\Telemedicine\TelemedicineConsultationWizardSteps;
use App\Support\Telemedicine\TelemedicineDirectMedicationDelivery;
use App\Support\Telemedicine\TelemedicineFarmadocMedicationPicker;
use App\Support\Telemedicine\TelemedicineInitialDiagnosisUpdater;
use App\Support\Telemedicine\TelemedicineMedicationCoverage;
use App\Support\Telemedicine\TelemedicineMedicationInventoryOptions;
use App\Support\Telemedicine\TelemedicineMedicationPicker;
use App\Support\Telemedicine\TelemedicineReceiptUploadLinks;
use App\Support\Telemedicine\TelemedicineSupplyInventoryOptions;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\LivewireField;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Icon;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Enums\GridDirection;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\HtmlString;
use Livewire\Component;

class TelemedicineConsultationPatientForm
{
    private const WIZARD_IOS_CLASS = 'fi-telemedicine-consultation-wizard';

    private static function caseWithDoctor(mixed $case): ?TelemedicineCase
    {
        if (! $case instanceof TelemedicineCase) {
            return null;
        }

        if (! $case->relationLoaded('telemedicineDoctor')) {
            $case->loadMissing('telemedicineDoctor');
        }

        return $case;
    }

    /**
     * Contexto clínico de la pestaña actual (Livewire), no de la sesión global.
     */
    private static function formContext(Schema $schema): ConsultationFormContext
    {
        $livewire = $schema->getLivewire();

        if ($livewire instanceof ProvidesConsultationFormContext) {
            return $livewire->consultationFormContext();
        }

        if (is_object($livewire) && method_exists($livewire, 'getRecord')) {
            $record = $livewire->getRecord();
            if ($record instanceof TelemedicineConsultationPatient) {
                $case = TelemedicineCase::query()->find($record->telemedicine_case_id);
                $patient = TelemedicinePatient::query()->find($record->telemedicine_patient_id);

                return new ConsultationFormContext(
                    case: $case instanceof TelemedicineCase ? $case : null,
                    patient: $patient instanceof TelemedicinePatient ? $patient : null,
                    consultation: $record,
                );
            }
        }

        return ConsultationFormContext::fromSession();
    }

    /**
     * Insumos médicos consumidos por el médico en la consulta o el seguimiento.
     *
     * El listado sale del inventario (categoría de producto «Insumos Médicos») y,
     * cuando el consumo descuenta existencias, se acota al almacén del caso.
     */
    private static function medicalSuppliesFieldset(mixed $case): Fieldset
    {
        return Fieldset::make('Insumos médicos consumidos')
            ->schema([
                Placeholder::make('medical_supplies_empty_notice')
                    ->hiddenLabel()
                    ->content('Todavía no hay insumos médicos cargados en el inventario. En cuanto Operaciones los registre aparecerán aquí para seleccionarlos.')
                    ->visible(fn (): bool => self::supplyOptionsForCase($case) === [])
                    ->columnSpanFull(),
                Repeater::make('medical_supplies')
                    ->hiddenLabel()
                    ->addActionLabel('Agregar insumo consumido')
                    ->defaultItems(0)
                    ->reorderable(false)
                    ->visible(fn (): bool => self::supplyOptionsForCase($case) !== [])
                    ->table([
                        TableColumn::make('Insumo médico'),
                        TableColumn::make('Cantidad consumida')->width('22%'),
                    ])
                    ->schema([
                        Select::make('operation_inventory_id')
                            ->label('Insumo médico')
                            ->placeholder('Busque el insumo por nombre')
                            ->options(fn (): array => self::supplyOptionsForCase($case))
                            ->getSearchResultsUsing(fn (string $search): array => TelemedicineSupplyInventoryOptions::searchOptionsForCase(
                                self::caseWithDoctor($case),
                                $search,
                                self::caseWithDoctor($case)?->telemedicineDoctor,
                            ))
                            ->getOptionLabelUsing(function ($value): ?string {
                                if (! filled($value)) {
                                    return null;
                                }

                                $name = OperationInventory::query()->whereKey($value)->value('name');

                                return filled($name) ? (string) $name : null;
                            })
                            ->searchable()
                            ->preload()
                            ->distinct()
                            ->required()
                            ->validationMessages([
                                'required' => 'Seleccione el insumo médico consumido.',
                                'distinct' => 'Este insumo ya está en la lista: ajuste la cantidad en lugar de repetirlo.',
                            ]),
                        TextInput::make('quantity')
                            ->label('Cantidad consumida')
                            ->numeric()
                            ->integer()
                            ->default(1)
                            ->minValue(1)
                            ->required()
                            ->maxValue(fn (Get $get): int|float => TelemedicineSupplyInventoryOptions::availableExistence(
                                (int) $get('operation_inventory_id')
                            ) ?? INF)
                            ->validationMessages([
                                'required' => 'Indique cuántas unidades consumió.',
                                'min' => 'La cantidad debe ser al menos 1.',
                                'max' => 'La cantidad supera la existencia disponible del insumo.',
                            ]),
                    ])
                    ->columnSpanFull(),
            ])->columnSpanFull()->columns(1);
    }

    /**
     * Memorizado por request: el fieldset consulta las opciones para la
     * visibilidad del aviso, la del repetidor y el propio select.
     *
     * @var array<string, array<int|string, string>>
     */
    private static array $supplyOptionsCache = [];

    /**
     * @return array<int|string, string>
     */
    private static function supplyOptionsForCase(mixed $case): array
    {
        $caseModel = self::caseWithDoctor($case);
        $cacheKey = 'case:'.($caseModel?->id ?? 'none');

        return self::$supplyOptionsCache[$cacheKey] ??= TelemedicineSupplyInventoryOptions::optionsForCase(
            $caseModel,
            $caseModel?->telemedicineDoctor,
        );
    }

    private static function labImagingResultsPreview(array $documents, int $countCase): View
    {
        return View::make('filament.telemedicina.consultations.lab-imaging-results-preview')
            ->viewData([
                'documents' => $documents,
                'embeddedInModal' => false,
            ])
            ->columnSpanFull()
            ->visible(function (Get $get) use ($documents, $countCase): bool {
                if ($documents === [] || ! self::isFollowUpConsultationContext($countCase)) {
                    return false;
                }

                $selected = (int) $get('telemedicine_service_list_id');

                if ($selected < 1) {
                    return true;
                }

                return LabImagingResultsFollowUpRegistrar::isReadingResultsServiceListId($selected);
            });
    }

    private static function informAmdTrigger(): View
    {
        return View::make('filament.telemedicina.consultations.inform-amd-trigger')
            ->columnSpanFull()
            ->visible(fn (Get $get): bool => (int) $get('telemedicine_service_list_id') === TelemedicineCaseTdgReassignmentCoordination::AMD_SERVICE_LIST_ID);
    }

    /**
     * Seguimiento hecho como visita AMD: su historia va por «Informar AMD».
     * Ver {@see TelemedicineAmdFollowUpVisit}.
     */
    private static function isAmdFollowUpVisit(Get $get): bool
    {
        return TelemedicineAmdFollowUpVisit::applies(
            $get('telemedicine_service_list_id'),
            $get('feedbackOne'),
        );
    }

    /**
     * Ocupa el lugar de las secciones ocultas para que el médico sepa por qué no
     * las ve y dónde registrar la visita.
     */
    private static function amdFollowUpNotice(): View
    {
        return View::make('filament.telemedicina.consultations.amd-follow-up-notice')
            ->viewData(['notice' => TelemedicineAmdFollowUpVisit::NOTICE])
            ->columnSpanFull()
            ->visible(fn (Get $get): bool => self::isAmdFollowUpVisit($get));
    }

    private static function isConsultaGeneralSelected(Get $get): bool
    {
        return (int) $get('telemedicine_service_list_id') === TelemedicineServiceList::CONSULTA_GENERAL_ID;
    }

    /**
     * El cuestionario de seguimiento aplica cuando el caso ya tiene consulta inicial
     * y no se está editando esa consulta inicial.
     */
    private static function isFollowUpConsultationContext(int $countCase): bool
    {
        $action = session()->get('action') ?? null;

        if ($countCase < 1) {
            return false;
        }

        if (isset($action) && $action == 'edit' && session()->get('status') == 'CONSULTA INICIAL') {
            return false;
        }

        return true;
    }

    private static function returnToReviewBar(): View
    {
        return View::make('filament.telemedicina.consultations.review.back-bar')
            ->columnSpanFull();
    }

    private static function generalServiceSelect(): Select
    {
        return Select::make('telemedicine_general_service_id')
            ->label('Servicio General')
            ->live()
            ->options(fn (): \Illuminate\Support\Collection => TelemedicineGeneralService::query()
                ->active()
                ->orderBy('name')
                ->pluck('name', 'id'))
            ->searchable()
            ->preload()
            ->nullable()
            ->placeholder('Opcional — seleccione si aplica')
            ->visible(fn (Get $get): bool => self::isConsultaGeneralSelected($get))
            ->dehydrated(fn (Get $get): bool => self::isConsultaGeneralSelected($get))
            ->helperText('Opcional. Catálogo de Consulta General, gestionado por analistas TDG. Puede dejarlo vacío.');
    }

    private static function complementsCheckboxList(): CheckboxList
    {
        return CheckboxList::make('complements')
            ->label('Complementos')
            ->columnSpanFull(1)
            ->live()
            ->gridDirection(GridDirection::Row)
            ->options(fn (): array => TelemedicineConsultationClinicalUi::complementOptions())
            ->descriptions(fn (): array => TelemedicineConsultationClinicalUi::complementOptionDescriptions())
            ->helperText(function (Get $get, Component $livewire): ?string {
                $notices = ClinicalQuotaFormGuard::uncoveredOnlyComplementNotices($livewire, $get('complements'));

                if ($notices !== []) {
                    return implode(' ', $notices);
                }

                return TelemedicineConsultationClinicalUi::complementsHelperText($get('complements'));
            })
            ->hint(fn (Get $get): ?string => TelemedicineConsultationClinicalUi::specialistNotContemplatedHint($get('complements')))
            ->hintColor('warning')
            ->hintIcon(fn (Get $get): ?Heroicon => TelemedicineConsultationClinicalUi::specialistNotContemplatedHint($get('complements')) !== null
                ? Heroicon::OutlinedExclamationTriangle
                : null)
            ->afterStateUpdated(function (mixed $state, mixed $old, Component $livewire): void {
                ClinicalQuotaFormGuard::notifyUncoveredOnlyComplements($livewire, $state, $old);

                if (! TelemedicineConsultationClinicalUi::shouldNotifySpecialistNotContemplated($state, $old)) {
                    return;
                }

                Notification::make()
                    ->title('Especialista no contemplado en el uso clínico')
                    ->body(TelemedicineConsultationClinicalUi::SPECIALIST_NOT_CONTEMPLATED_MESSAGE)
                    ->warning()
                    ->send();
            });
    }

    /**
     * @param  mixed  $state
     */
    private static function syncServiceListSideEffects(Set $set, Get $get, $state): void
    {
        if ((string) $get('telemedicine_service_list_drift_id') === (string) $state
            && ! TelemedicineConsultationClinicalUi::isFollowUpServiceListId(filled($state) ? (int) $state : null)) {
            $set('telemedicine_service_list_drift_id', null);
        }

        if ((int) $state !== TelemedicineServiceList::CONSULTA_GENERAL_ID) {
            $set('telemedicine_general_service_id', null);
        }
    }

    public static function configure(Schema $schema): Schema
    {
        $context = self::formContext($schema);
        $case = $context->case;
        $patient = $context->patient;
        $consultation = $context->consultation;
        $caseId = $context->caseId();
        $defaultTelemedicineServiceListId = $context->defaultServiceListId();
        $isTelemedicineServiceListIdLocked = $defaultTelemedicineServiceListId !== null;
        $countCase = filled($caseId)
            ? TelemedicineConsultationPatient::where('telemedicine_case_id', $caseId)->count()
            : 0;
        if ($context->isEditingInitialConsultation()) {
            $countCase = 0;
        }
        /** El alta no se bloquea por servicios abiertos: solo se avisa (ver TelemedicineCaseDischargeGuard). */
        $openServicesNotice = filled($caseId)
            ? TelemedicineCaseDischargeGuard::openServicesNotice((int) $caseId)
            : null;
        $labImagingResultDocuments = filled($caseId)
            ? LabImagingResultsFollowUpRegistrar::previewDocumentsForCase((int) $caseId)
            : [];
        /*
         * Quien prescribe es el médico en sesión (el firmante), no el asignado al caso.
         * Si es de un proveedor, no usa el inventario TDC: registra el medicamento como
         * «Cubierto por <proveedor>» o «No cubierto».
         */
        $prescriber = TelemedicineConsultationSigningDoctor::forUser(Auth::user()) ?? self::caseWithDoctor($case)?->telemedicineDoctor;
        $providerCoverage = TelemedicineMedicationInventoryOptions::prescriberUsesProviderCoverage($prescriber);
        $coveredColumnLabel = $providerCoverage
            ? TelemedicineMedicationInventoryOptions::providerCoverageLabel($prescriber)
            : 'Cubierto';
        /*
         * Con el cupo de medicamentos cubierto no hay OTP: el listado pierde las
         * columnas de inventario y cubierto y solo admite medicamentos no cubiertos.
         * Se decide al armar el esquema porque el repeater en tabla empareja
         * encabezados y campos por posición: ocultar un campo dejaría la cabecera.
         */
        $medicationUncoveredOnly = ClinicalQuotaFormGuard::coveredIsHidden($schema->getLivewire(), ClinicalServiceChannel::Medication);
        $medicationUncoveredNotice = $medicationUncoveredOnly
            ? ClinicalQuotaFormGuard::uncoveredOnlyNotice($schema->getLivewire(), ClinicalServiceChannel::Medication)
            : null;
        $showMedicationInventory = ! $providerCoverage && ! $medicationUncoveredOnly;
        /*
         * Con inventario TDC no hay columna de cubierto escrito a mano: lo que no está en la
         * lista se agrega desde el mismo selector («➕ Agregar») y queda como falla de inventario.
         * El médico de un proveedor conserva su columna «Cubierto por …».
         */
        $showCoveredText = $providerCoverage && ! $medicationUncoveredOnly;
        $medicationWarehouse = TelemedicineMedicationPicker::warehouseFor(self::caseWithDoctor($case));
        /*
         * Médico de TDG (no de proveedor): los medicamentos salen del Inventario TDG (Farmadoc) de la
         * sucursal que indique primero. Sin sucursales disponibles (Farmadoc no responde) no se
         * exige: puede recetar agregando a mano y queda como falla.
         */
        $usesFarmadocBranch = ! $providerCoverage;
        $branchRequired = fn (): bool => $usesFarmadocBranch && TelemedicineFarmadocMedicationPicker::branchOptions() !== [];
        $rowBranch = fn (Get $get): mixed => $get('../../farmadoc_branch_id');
        $rowLocked = fn (Get $get): bool => $branchRequired() && blank($get('../../farmadoc_branch_id'));
        // Gestión directa: un bloque de comprobante por fila marcada (ver TelemedicineDirectMedicationDelivery).
        // No cubiertos en gestión directa: solo si el paciente tiene grupo corporativo al que facturar.
        $directPatientId = $patient?->getKey() ?? $case?->telemedicine_patient_id;
        $corporatePayerAvailable = fn (): bool => TelemedicineDirectMedicationDelivery::corporatePayerAvailable(filled($directPatientId) ? (int) $directPatientId : null);
        $syncDirectDeliveries = function (Get $get, Set $set, string $prefix) use ($usesFarmadocBranch): void {
            if (! $usesFarmadocBranch) {
                return;
            }

            $rows = $get($prefix.'medications');
            $current = $get($prefix.TelemedicineDirectMedicationDelivery::FORM_FIELD);

            $set($prefix.TelemedicineDirectMedicationDelivery::FORM_FIELD, TelemedicineDirectMedicationDelivery::formEntries(
                is_array($rows) ? $rows : [],
                is_array($current) ? $current : [],
                $get($prefix.'farmadoc_branch_id'),
            ));
        };

        return $schema
            ->components([
                Wizard::make([

                    Step::make('Datos del Paciente')
                        ->key(TelemedicineConsultationWizardSteps::PATIENT, isInheritable: false)
                        ->description('Verifica referencia, caso y datos de contacto del paciente.')
                        ->icon(Heroicon::OutlinedUserCircle)
                        ->schema([
                            self::returnToReviewBar(),
                            Section::make()
                                ->heading('Datos del Paciente')
                                ->description('Información principal sobre el paciente')
                                ->icon(Heroicon::OutlinedIdentification)
                                ->iconColor('primary')
                                ->schema([
                                    Fieldset::make('Datos del Caso')
                                        ->schema([
                                            Hidden::make('telemedicine_case_id')->default($case?->id),
                                            // Firma quien atiende, no el asignado al caso: en el pool TDG
                                            // un médico abre el caso de otro. El valor definitivo se fija
                                            // en el servidor al guardar (mutateFormDataBeforeCreate).
                                            Hidden::make('telemedicine_doctor_id')
                                                ->default(TelemedicineConsultationSigningDoctor::defaultIdForForm(Auth::user(), $case)),
                                            Hidden::make('telemedicine_patient_id')->default($case?->telemedicine_patient_id),
                                            Hidden::make('assigned_by')->default(Auth::user()->id),
                                            Hidden::make('status')->default(function () use ($countCase) {
                                                if ($countCase < 1) {
                                                    return 'CONSULTA INICIAL';
                                                }

                                                return 'EN SEGUIMIENTO';
                                            }),
                                            TextInput::make('code_reference')
                                                ->label('Referencia')
                                                ->default(fn (): string => TelemedicineConsultationReference::generate())
                                                ->required()
                                                ->disabled()
                                                ->dehydrated(),
                                            TextInput::make('telemedicine_case_code')
                                                ->label('Código del Caso')
                                                ->default($case?->code)
                                                ->disabled()
                                                ->dehydrated(),
                                        ])->columnSpanFull()->columns(6),

                                    Fieldset::make('Información Adicional')
                                        ->schema([
                                            TextInput::make('full_name')
                                                ->label('Paciente')
                                                ->default($patient?->full_name)
                                                ->disabled()
                                                ->dehydrated(),
                                            TextInput::make('nro_identificacion')
                                                ->label('Número de Identificación')
                                                ->prefix('V-')
                                                ->default($patient?->nro_identificacion)
                                                ->disabled()
                                                ->dehydrated(),
                                            TextInput::make('sex')
                                                ->label('Sexo')
                                                ->default($patient?->sex)
                                                ->disabled()
                                                ->dehydrated(),
                                            TextInput::make('age')
                                                ->hint(PatientAgeDisplay::inputHint('birth_date'))
                                                ->label('Edad')
                                                ->prefix(' Años')
                                                ->default($patient?->age)
                                                ->disabled()
                                                ->dehydrated(),
                                            TextInput::make('phone_ppal')
                                                ->label('Número de Teléfono Principal')
                                                ->default($case?->patient_phone)
                                                ->disabled()
                                                ->dehydrated(),
                                            TextInput::make('phone_secondary')
                                                ->label('Número de Teléfono Secundario')
                                                ->default($case?->patient_phone_2)
                                                ->disabled()
                                                ->dehydrated(),
                                            TextArea::make('address')
                                                ->autosize()
                                                ->label('Dirección')
                                                ->helperText('Direccion descrita por el paciente al momento de la asignación del caso.')
                                                ->default($case?->patient_address)
                                                ->disabled()
                                                ->columnSpanFull()
                                                ->dehydrated(),
                                            TextArea::make('directionAmbulance')
                                                ->autosize()
                                                ->label('Dirección alternativa para estacionamiento de Ambulancia')
                                                ->helperText('Esta en la dirección alternativa donde el paciente puede recibir un servicio de ambulancia.')
                                                ->default($case?->directionAmbulance)
                                                ->disabled()
                                                ->columnSpanFull()
                                                ->dehydrated()
                                                ->hidden(fn () => blank($case?->directionAmbulance)),
                                        ])->columnSpanFull()->columns(3),
                                ])
                                ->columnSpanFull(),

                            Section::make('Prioridad de servicio')
                                ->description('Aplica en consulta inicial y en seguimiento. Debe indicarse siempre, incluso si en un paso posterior se registra alta médica.')
                                ->icon(Heroicon::OutlinedBolt)
                                ->iconColor('warning')
                                ->schema([
                                    Select::make('telemedicine_priority_id')
                                        ->label('Prioridad de servicio')
                                        ->live()
                                        ->options(TelemedicinePriority::all()->pluck('name', 'id'))
                                        ->searchable()
                                        ->required(),
                                ])
                                ->columns(2)
                                ->columnSpanFull(),
                        ]),

                    Step::make('Motivo de la Consulta')
                        ->key(TelemedicineConsultationWizardSteps::REASON, isInheritable: false)
                        ->description('Signos vitales, motivo de consulta y tipo de servicio.')
                        ->icon(Heroicon::OutlinedHeart)
                        ->hidden(function () use ($countCase) {

                            $action = session()->get('action') ?? null;

                            if ($countCase < 1) {
                                return false;
                            }
                            if (isset($action) && $action == 'edit' && session()->get('status') == 'CONSULTA INICIAL') {
                                return false;
                            }

                            return true;
                        })
                        ->schema([
                            self::returnToReviewBar(),
                            Fieldset::make('Información sobre Signos Vitales')
                                ->schema([
                                    TextInput::make('pa')
                                        ->label('Presión Arterial')
                                        ->helperText('Presión Arterial (mmHg)')
                                        ->numeric()
                                        ->prefixIcon('healthicons-f-i-utensils'),
                                    TextInput::make('fc')
                                        ->label('Frecuencia Cardíaca')
                                        ->helperText('Frecuencia Cardíaca (lpm)')
                                        ->numeric()
                                        ->prefixIcon('healthicons-f-i-utensils'),
                                    TextInput::make('fr')
                                        ->label('Frecuencia Respiratoria')
                                        ->helperText('Frecuencia Respiratoria (rpm)')
                                        ->numeric()
                                        ->prefixIcon('healthicons-f-i-utensils'),
                                    TextInput::make('temp')
                                        ->label('Temperatura')
                                        ->helperText('Temperatura (°C)')
                                        ->numeric()
                                        ->prefixIcon('healthicons-f-i-utensils'),
                                    TextInput::make('saturacion')
                                        ->label('Saturación')
                                        ->helperText('Saturación (% de oxigeno en sangre)')
                                        ->numeric()
                                        ->prefixIcon('healthicons-f-i-utensils'),
                                ])->columnSpanFull()->columns(5),

                            Fieldset::make('Indice de Masa Corporal (IMC)')
                                ->schema([
                                    TextInput::make('peso')
                                        ->label('Peso')
                                        ->helperText('Peso (kg), el punto(.) es el separador de decimales. Ej: 60.5')
                                        ->numeric()
                                        ->live(onBlur: true)
                                        ->prefixIcon('healthicons-f-i-utensils'),
                                    TextInput::make('estatura')
                                        ->label('Estatura')
                                        ->helperText('Metros(mts), el punto(.) es el separador de decimales, Ej: 1.70')
                                        ->numeric()
                                        ->live(onBlur: true)
                                        ->prefixIcon('healthicons-f-i-utensils')
                                        ->afterStateUpdated(function (string $context, $state, Set $set, Get $get) {
                                            $cal = $get('peso') / ($get('estatura') * $get('estatura'));
                                            $set('imc', round($cal, 2));
                                        }),
                                    TextInput::make('imc')
                                        // peso/estatura * 2
                                        ->label('Indice de Masa Corporal (IMC)')
                                        ->helperText('')
                                        ->numeric()
                                        ->disabled()
                                        ->dehydrated()
                                        ->prefixIcon('healthicons-f-i-utensils'),
                                ])->columnSpanFull()->columns(3),

                            Fieldset::make('Consulta')
                                ->schema([
                                    Grid::make(1)
                                        ->schema([
                                            Textarea::make('reason_consultation')
                                                ->label('Motivo de Consulta')
                                                ->helperText('Precargado con el motivo indicado por el analista al asignar el caso. Puede ajustarlo si es necesario.')
                                                ->autosize()
                                                ->default(fn (): ?string => filled($case?->reason) ? (string) $case->reason : null)
                                                ->afterStateUpdatedJs(<<<'JS'
                                    $set('reason_consultation', $state.toUpperCase());
                                JS),
                                            Textarea::make('actual_phatology')
                                                ->label('Enfermedad Actual')
                                                ->autosize()
                                                ->afterStateUpdatedJs(<<<'JS'
                                        $set('actual_phatology', $state.toUpperCase());
                                    JS),

                                            Textarea::make('background')
                                                ->label('Antecedentes Asociados')
                                                ->autosize()
                                                ->default(function () {
                                                    $history = session()->get('patologicalHistorySelected');
                                                    Log::info($history);
                                                    if ($history) {
                                                        return $history;
                                                    }

                                                    return null;
                                                })
                                                ->belowContent([
                                                    // Icon::make(Heroicon::InformationCircle),
                                                    // 'This is the user\'s full name.',
                                                    Action::make('associatePathologicalHistory')
                                                        ->label('Asociar Antecedente')
                                                        ->color('no-urgente')
                                                        ->icon('heroicon-s-share')
                                                        ->slideOver()
                                                        ->modalHeading('Histórico de Antecedentes No Patológicos')
                                                        ->modalContent(function () use ($patient) {

                                                            $records = $patient?->telemedicinePatientHistory()->orderByDesc('created_at')->get()->first();
                                                            if ($records === null) {
                                                                return view('pathological-history-table', ['records' => collect()]);
                                                            }
                                                            $record = $records->toArray();
                                                            $history = NoPathologicalHistory::where('telemedicine_history_patient_id', $record['id'])->get();

                                                            return view('pathological-history-table', ['records' => $history]);
                                                        })
                                                        ->action(function (Action $action, Component $livewire) use ($case, $patient) { // 👈 INYECTA Component $livewire

                                                            // 1. **Lógica de procesamiento (Aquí se establece la sesión)**
                                                            // Si la modal tiene campos, se procesan aquí.
                                                            $nuevoValorDeSesion = session()->get('patologicalHistorySelected');
                                                            // Session::put('patologicalHistorySelected', $nuevoValorDeSesion);

                                                            // 2. **Sincronización del estado (EL PASO CLAVE)**
                                                            // Accede al formulario del componente Livewire y establece el valor del campo 'background'.
                                                            $livewire->form->fill([
                                                                'telemedicine_case_id' => $case?->id,
                                                                'telemedicine_doctor_id' => TelemedicineConsultationSigningDoctor::defaultIdForForm(Auth::user(), $case),
                                                                'telemedicine_patient_id' => $case?->telemedicine_patient_id,
                                                                'assigned_by' => Auth::user()->id,
                                                                'status' => 'CONSULTA INICIAL',
                                                                'code_reference' => TelemedicineConsultationReference::generate(),
                                                                'full_name' => $case?->patient_name,
                                                                'telemedicine_case_code' => $case?->code,
                                                                'nro_identificacion' => $patient?->nro_identificacion,
                                                                'age' => $patient?->age,
                                                                'sex' => $patient?->sex,
                                                                'phone_ppal' => $case?->patient_phone,
                                                                'phone_secondary' => $case?->patient_phone_2,
                                                                'address' => $case?->patient_address,
                                                                'reason_consultation' => $case?->reason,
                                                                'background' => $nuevoValorDeSesion,
                                                            ]);
                                                        })
                                                        ->hidden(function () use ($patient) {
                                                            $exist = $patient?->noPathologicalHistories()->exists();
                                                            if ($exist) {
                                                                // ... Si el paciente tiene historia registrada lo muestro!
                                                                return false;
                                                            }

                                                            // ... Si el paciente no tiene historia registrada lo oculto!
                                                            return true;
                                                        }),
                                                ])
                                                ->afterStateUpdatedJs(<<<'JS'
                                                    $set('background', $state.toUpperCase());
                                                JS),

                                            Textarea::make('diagnostic_impression')
                                                ->label('Impresión Diagnóstica')
                                                ->autosize()
                                                ->afterStateUpdatedJs(<<<'JS'
                                                    $set('diagnostic_impression', $state.toUpperCase());
                                                JS),

                                            // ...Asignación de Servicio
                                            Fieldset::make('Asignación de Servicio y Actualización de Priroridad')
                                                ->hidden(function (Get $get) {
                                                    if ($get('feedbackOne') == false) {
                                                        return false;
                                                    }

                                                    return true;
                                                })
                                                ->schema([
                                                    Select::make('telemedicine_service_list_id')
                                                        ->label('Tipo de Servicio')
                                                        ->live()
                                                        ->default($defaultTelemedicineServiceListId)
                                                        ->disabled($isTelemedicineServiceListIdLocked)
                                                        ->dehydrated(true)
                                                        ->options(fn (): array => TelemedicineConsultationClinicalUi::type1Options())
                                                        ->rules([
                                                            fn (Component $livewire): \Closure => ClinicalQuotaFormGuard::rule($livewire, ClinicalServiceChannel::Type1),
                                                        ])
                                                        ->helperText(function (Get $get, Component $livewire) {
                                                            $state = $get('telemedicine_service_list_id');
                                                            $blocked = ClinicalQuotaFormGuard::helperText(
                                                                $livewire,
                                                                ClinicalServiceChannel::Type1,
                                                                filled($state) ? (int) $state : null,
                                                            );

                                                            if ($blocked !== null) {
                                                                return $blocked;
                                                            }

                                                            $banner = TelemedicineConsultationClinicalUi::bannerMessage();
                                                            if (filled($banner)) {
                                                                return $banner;
                                                            }
                                                            $state = $get('telemedicine_service_list_id');
                                                            $cupo = TelemedicineConsultationClinicalUi::type1Helper(filled($state) ? (int) $state : null);
                                                            if (! filled($state)) {
                                                                return $cupo ?? 'Seleccione un servicio incluido en el plan del afiliado.';
                                                            }
                                                            $service = TelemedicineServiceList::find($state);

                                                            return trim(($service?->description ?? '').' · '.($cupo ?? ''));
                                                        })
                                                        ->afterStateUpdated(function (Set $set, $state, Get $get, Component $livewire): void {
                                                            self::syncServiceListSideEffects($set, $get, $state);

                                                            ClinicalQuotaFormGuard::notifyIfBlocked(
                                                                $livewire,
                                                                ClinicalServiceChannel::Type1,
                                                                filled($state) ? (int) $state : null,
                                                            );
                                                        })
                                                        ->searchable()
                                                        ->required(fn (): bool => TelemedicineConsultationClinicalUi::type1Options() !== []),
                                                    Select::make('telemedicine_service_list_drift_id')
                                                        ->label('Tipo de Servicio de Deriva')
                                                        ->live()
                                                        ->options(fn (Get $get): array => TelemedicineConsultationClinicalUi::type1DriftOptions(
                                                            filled($get('telemedicine_service_list_id')) ? (int) $get('telemedicine_service_list_id') : null
                                                        ))
                                                        ->helperText(fn (Get $get): ?string => TelemedicineConsultationClinicalUi::type1DriftOptions(
                                                            filled($get('telemedicine_service_list_id')) ? (int) $get('telemedicine_service_list_id') : null
                                                        ) === []
                                                            ? 'Este plan no tiene otro servicio tipo 1 distinto para derivar.'
                                                            : 'El seguimiento siempre está disponible: un seguimiento puede derivar a otro seguimiento.')
                                                        ->searchable()
                                                        ->required(fn (Get $get): bool => TelemedicineConsultationClinicalUi::type1DriftOptions(
                                                            filled($get('telemedicine_service_list_id')) ? (int) $get('telemedicine_service_list_id') : null
                                                        ) !== []),
                                                    self::generalServiceSelect(),
                                                    self::complementsCheckboxList(),
                                                    self::informAmdTrigger(),
                                                ])->columnSpanFull()->columns(4),

                                        ])->columnSpanFull()->columns(2),
                                ])->columnSpanFull(),

                            Fieldset::make('Observaciones')
                                ->schema([
                                    Grid::make(4)
                                        ->schema([
                                            Select::make('priorityMonitoring')
                                                ->label('Próximo Seguimiento')
                                                ->required()
                                                ->options([
                                                    30 => '30 minutos',
                                                    60 => '60 minutos',
                                                    90 => '90 minutos',
                                                    120 => '120 minutos',
                                                    150 => '150 minutos',
                                                    180 => '180 minutos',
                                                    24 => '24 horas',
                                                ]),
                                        ]),
                                    Textarea::make('observations')
                                        ->label('Información Adicional')
                                        ->autosize(),
                                ])->columnSpanFull()->columns(1),

                            self::medicalSuppliesFieldset($case),

                        ]),

                    Step::make('Cuestionario de Seguimiento')
                        ->key(TelemedicineConsultationWizardSteps::FOLLOW_UP, isInheritable: false)
                        ->description('Seguimiento clínico, servicio y prioridad.')
                        ->icon(Heroicon::OutlinedClipboardDocumentList)
                        ->hidden(function () use ($countCase) {

                            $action = session()->get('action') ?? null;

                            if ($countCase < 1) {
                                return true;
                            }

                            if (isset($action) && $action == 'edit' && session()->get('status') == 'CONSULTA INICIAL') {
                                return true;
                            }

                            return false;
                        })
                        ->schema([
                            self::returnToReviewBar(),
                            self::labImagingResultsPreview($labImagingResultDocuments, $countCase),
                            self::amdFollowUpNotice(),
                            Fieldset::make('Diagnóstico principal')
                                ->hidden(fn (Get $get): bool => self::isAmdFollowUpVisit($get))
                                ->schema([
                                    Textarea::make(TelemedicineInitialDiagnosisUpdater::FORM_FIELD)
                                        ->label('Diagnóstico principal de la consulta inicial')
                                        ->helperText('Actualice el diagnóstico registrado en la consulta inicial si evolucionó. El cambio queda en la bitácora del caso.')
                                        ->autosize()
                                        ->required(function () use ($countCase): bool {
                                            $action = session()->get('action') ?? null;

                                            if ($countCase < 1) {
                                                return false;
                                            }

                                            if (isset($action) && $action == 'edit' && session()->get('status') == 'CONSULTA INICIAL') {
                                                return false;
                                            }

                                            return true;
                                        })
                                        ->default(fn (): string => filled($caseId)
                                            ? TelemedicineInitialDiagnosisUpdater::currentDiagnosis((int) $caseId)
                                            : '')
                                        ->afterStateUpdatedJs(<<<'JS'
                                                    $set('initial_diagnostic_impression', $state.toUpperCase());
                                                JS),
                                ])->columnSpanFull(),
                            Fieldset::make('Historia clínica de seguimiento')
                                ->hidden(fn (Get $get): bool => self::isAmdFollowUpVisit($get))
                                ->schema([
                                    Textarea::make('current_illness_history')
                                        ->label('Historia de la enfermedad actual')
                                        ->helperText('Describa el curso reciente de la enfermedad, síntomas actuales y el contexto clínico de este seguimiento.')
                                        ->autosize()
                                        ->columnSpanFull()
                                        ->required(fn (): bool => self::isFollowUpConsultationContext($countCase))
                                        ->afterStateUpdatedJs(<<<'JS'
                                                    $set('current_illness_history', $state.toUpperCase());
                                                JS),
                                    Textarea::make('patient_evolution')
                                        ->label('Evolución del paciente')
                                        ->helperText('Describa cómo ha evolucionado el paciente desde la consulta previa o el último seguimiento.')
                                        ->autosize()
                                        ->columnSpanFull()
                                        ->required(fn (): bool => self::isFollowUpConsultationContext($countCase))
                                        ->afterStateUpdatedJs(<<<'JS'
                                                    $set('patient_evolution', $state.toUpperCase());
                                                JS),
                                ])->columnSpanFull(),
                            // ...Preguntas
                            Fieldset::make('Preguntas de Seguimiento')
                                ->hidden(fn (Get $get): bool => self::isAmdFollowUpVisit($get))
                                ->schema([
                                    Textarea::make('cuestion_1')
                                        ->label('1.- ¿COMO SE SIENTE EL DIA DE HOY?')
                                        ->live()
                                        ->autosize()
                                        ->afterStateUpdatedJs(<<<'JS'
                                                    $set('cuestion_1', $state.toUpperCase());
                                                JS),
                                    Textarea::make('cuestion_2')
                                        ->label('2.- ¿COMO HA RESPONDIDO AL TRATAMIENTO INDICADO?')
                                        ->autosize()
                                        ->afterStateUpdatedJs(<<<'JS'
                                                    $set('cuestion_2', $state.toUpperCase());
                                                JS),
                                    Textarea::make('cuestion_3')
                                        ->label('3. ¿SIENTE QUE HAN MEJORADO LOS SÍNTOMAS?')
                                        ->autosize()
                                        ->afterStateUpdatedJs(<<<'JS'
                                                    $set('cuestion_3', $state.toUpperCase());
                                                JS),
                                    Textarea::make('cuestion_4')
                                        ->label('4. ¿SE REALIZO LOS ESTUDIOS SOLICITADOS?')
                                        ->autosize()
                                        ->afterStateUpdatedJs(<<<'JS'
                                                    $set('cuestion_4', $state.toUpperCase());
                                                JS),
                                    Textarea::make('cuestion_5')
                                        ->label('5. EN VISTA DE QUE SUS RESULTADOS DE LABORATORIO ESTÁN ALTERADOS, SE MODIFICAN LAS INDICACIONES MEDICAS.')
                                        ->autosize()
                                        ->afterStateUpdatedJs(<<<'JS'
                                                    $set('cuestion_5', $state.toUpperCase());
                                                JS),
                                ])->columnSpanFull()->columns(2),

                            Section::make('Estatus del caso')
                                ->description('Indica si esta consulta cierra el seguimiento con alta médica o si el paciente continúa con asignación de servicio y complementos.')
                                ->icon(Heroicon::OutlinedFlag)
                                ->iconColor('warning')
                                ->schema([
                                    ToggleButtons::make('feedbackOne')
                                        ->label('¿Dar de alta al paciente en esta sesión?')
                                        ->helperText(
                                            $openServicesNotice
                                                ?? 'Alta médica: cierra el seguimiento del caso. Continuar: podrás definir el siguiente paso asistencial.'
                                        )
                                        ->boolean(
                                            trueLabel: 'Sí — alta médica',
                                            falseLabel: 'No — asignar servicio',
                                        )
                                        ->default(false)
                                        ->grouped()
                                        ->inline(true)
                                        ->live()
                                        ->afterStateUpdated(function (mixed $state) use ($openServicesNotice): void {
                                            if ($state == true && $openServicesNotice !== null) {
                                                Notification::make()
                                                    ->title('El caso tiene servicios abiertos')
                                                    ->body($openServicesNotice)
                                                    ->info()
                                                    ->send();
                                            }
                                        })
                                        ->colors([
                                            1 => 'success',
                                            0 => 'primary',
                                        ])
                                        ->icons([
                                            1 => Heroicon::OutlinedCheckCircle,
                                            0 => Heroicon::OutlinedArrowPath,
                                        ])
                                        ->columnSpanFull(),
                                ])
                                ->columns(1)
                                ->columnSpanFull()
                                ->extraAttributes([
                                    'class' => 'fi-telemedicine-case-status-section',
                                ]),

                            // ...Asignación de Servicio
                            Fieldset::make('Asignación de Servicio y Actualización de Prioridad')
                                ->visible(function (Get $get) {
                                    if ($get('feedbackOne') == true) {
                                        return false;
                                    }

                                    return true;
                                })
                                ->schema([
                                    Select::make('telemedicine_service_list_id')
                                        ->label('Tipo de Servicio')
                                        ->live()
                                        ->default($defaultTelemedicineServiceListId)
                                        ->disabled($isTelemedicineServiceListIdLocked)
                                        ->dehydrated(true)
                                        ->options(fn (): array => TelemedicineConsultationClinicalUi::type1Options())
                                        ->rules([
                                            fn (Component $livewire): \Closure => ClinicalQuotaFormGuard::rule($livewire, ClinicalServiceChannel::Type1),
                                        ])
                                        ->helperText(function (Get $get, Component $livewire) {
                                            $state = $get('telemedicine_service_list_id');
                                            $blocked = ClinicalQuotaFormGuard::helperText(
                                                $livewire,
                                                ClinicalServiceChannel::Type1,
                                                filled($state) ? (int) $state : null,
                                            );

                                            if ($blocked !== null) {
                                                return $blocked;
                                            }

                                            $banner = TelemedicineConsultationClinicalUi::bannerMessage();
                                            if (filled($banner)) {
                                                return $banner;
                                            }
                                            $state = $get('telemedicine_service_list_id');
                                            $cupo = TelemedicineConsultationClinicalUi::type1Helper(filled($state) ? (int) $state : null);
                                            if (! filled($state)) {
                                                return $cupo ?? 'Seleccione un servicio incluido en el plan del afiliado.';
                                            }
                                            $service = TelemedicineServiceList::find($state);

                                            return trim(($service?->description ?? '').' · '.($cupo ?? ''));
                                        })
                                        ->afterStateUpdated(function (Set $set, $state, Get $get, Component $livewire): void {
                                            self::syncServiceListSideEffects($set, $get, $state);

                                            ClinicalQuotaFormGuard::notifyIfBlocked(
                                                $livewire,
                                                ClinicalServiceChannel::Type1,
                                                filled($state) ? (int) $state : null,
                                            );
                                        })
                                        ->searchable()
                                        ->required(fn (): bool => TelemedicineConsultationClinicalUi::type1Options() !== []),
                                    Select::make('telemedicine_service_list_drift_id')
                                        ->label('Tipo de Servicio de Deriva')
                                        ->live()
                                        ->options(fn (Get $get): array => TelemedicineConsultationClinicalUi::type1DriftOptions(
                                            filled($get('telemedicine_service_list_id')) ? (int) $get('telemedicine_service_list_id') : null
                                        ))
                                        ->helperText(fn (Get $get): ?string => TelemedicineConsultationClinicalUi::type1DriftOptions(
                                            filled($get('telemedicine_service_list_id')) ? (int) $get('telemedicine_service_list_id') : null
                                        ) === []
                                            ? 'Este plan no tiene otro servicio tipo 1 distinto para derivar.'
                                            : 'El seguimiento siempre está disponible: un seguimiento puede derivar a otro seguimiento.')
                                        ->nullable()
                                        ->searchable(),
                                    self::generalServiceSelect(),
                                    self::complementsCheckboxList(),
                                    self::informAmdTrigger(),
                                ])->columnSpanFull()->columns(3),

                            Fieldset::make('Observaciones')
                                ->visible(function (Get $get) {
                                    if ($get('feedbackOne') == true) {
                                        return false;
                                    }

                                    return true;
                                })
                                ->schema([
                                    Grid::make(4)
                                        ->schema([
                                            Select::make('priorityMonitoring')
                                                ->label('Próximo Seguimiento')
                                                ->required()
                                                ->options([
                                                    30 => '30 minutos',
                                                    60 => '60 minutos',
                                                    90 => '90 minutos',
                                                    120 => '120 minutos',
                                                    150 => '150 minutos',
                                                    180 => '180 minutos',
                                                    24 => '24 horas',
                                                    48 => '48 horas',
                                                    72 => '72 horas',
                                                ]),
                                        ]),
                                    Textarea::make('observations')
                                        ->label('Observaciones')
                                        ->autosize(),
                                ])->columnSpanFull()->columns(1),

                            self::medicalSuppliesFieldset($case),
                        ]),

                    Step::make('Medicamentos e Indicaciones')
                        ->key(TelemedicineConsultationWizardSteps::MEDICATIONS, isInheritable: false)
                        ->description(match (true) {
                            $medicationUncoveredOnly => 'Cupo cubierto: solo medicamentos no cubiertos.',
                            $providerCoverage => $coveredColumnLabel.' o no cubierto.',
                            default => 'Inventario TDC (cubierto) o no cubierto. Si no está en la lista, escríbalo y elija «Agregar».',
                        })
                        ->icon(Heroicon::OutlinedBeaker)
                        ->hidden(fn (Get $get) => $get('feedbackOne') == true || ! in_array(1, $get('complements')))
                        ->schema([
                            self::returnToReviewBar(),
                            LivewireField::make('medicamentos_step_modal_trigger')
                                ->component(\App\Livewire\Forms\MedicamentosStepModalTrigger::class)
                                ->dehydrated(false)
                                ->hiddenLabel()
                                ->columnSpanFull(),
                            Placeholder::make('medication_uncovered_only_notice')
                                ->hiddenLabel()
                                ->content($medicationUncoveredNotice)
                                ->visible($medicationUncoveredOnly)
                                ->columnSpanFull(),
                            ...(! $usesFarmadocBranch ? [] : [
                                Select::make('farmadoc_branch_id')
                                    ->label('¿Desde qué sucursal se entregarán los medicamentos?')
                                    ->placeholder('Elija la sucursal donde está ubicado')
                                    ->helperText('Primero indique la sucursal: la lista muestra el inventario de esa sucursal y Operaciones descontará de ahí al entregar.')
                                    ->prefixIcon(Heroicon::OutlinedBuildingStorefront)
                                    ->options(fn (): array => TelemedicineFarmadocMedicationPicker::branchOptions())
                                    ->required($branchRequired)
                                    ->in(fn (): array => array_keys(TelemedicineFarmadocMedicationPicker::branchOptions()))
                                    ->validationAttribute('sucursal')
                                    ->validationMessages(['required' => 'Indique la sucursal desde la que se entregarán los medicamentos.'])
                                    ->dehydrated(false)
                                    ->live()
                                    ->afterStateUpdated(function (Get $get, Set $set) use ($syncDirectDeliveries): void {
                                        $rows = $get('medications');

                                        if (! is_array($rows)) {
                                            return;
                                        }

                                        $cleared = 0;

                                        foreach ($rows as $key => $row) {
                                            if (! is_array($row)) {
                                                continue;
                                            }

                                            $rows[$key][TelemedicineDirectMedicationDelivery::ROW_FLAG] = false;

                                            foreach (['operation_inventory_id', 'medicines'] as $field) {
                                                if (TelemedicineMedicationCoverage::farmadocPickFromValue($row[$field] ?? null) !== null) {
                                                    $rows[$key][$field] = null;
                                                    $cleared++;
                                                }
                                            }
                                        }

                                        $set('medications', $rows);
                                        $syncDirectDeliveries($get, $set, '');

                                        if ($cleared > 0) {

                                            Notification::make()
                                                ->title('Cambió la sucursal')
                                                ->body('Se quitaron '.$cleared.' medicamento(s) elegidos de la sucursal anterior. Vuelva a elegirlos de la lista de esta sucursal.')
                                                ->warning()
                                                ->send();
                                        }
                                    })
                                    ->columnSpanFull(),
                                Placeholder::make('farmadoc_inventory_notice')
                                    ->hiddenLabel()
                                    ->content(fn (Get $get): ?string => TelemedicineFarmadocMedicationPicker::notice($get('farmadoc_branch_id')))
                                    ->visible(fn (Get $get): bool => TelemedicineFarmadocMedicationPicker::notice($get('farmadoc_branch_id')) !== null)
                                    ->columnSpanFull(),
                            ]),
                            Placeholder::make('medication_inventory_shortage_notice')
                                ->hiddenLabel()
                                ->content(fn (Get $get): HtmlString => new HtmlString(
                                    '<span class="text-sm text-gray-600 dark:text-gray-300">'
                                    .($usesFarmadocBranch && $branchRequired() && blank($get('farmadoc_branch_id'))
                                        ? '<strong>Primero elija la sucursal</strong> para ver su inventario. '
                                        : '')
                                    .'Busque el medicamento por su nombre. Si no está en la lista, escríbalo completo y elija <strong>«➕ Agregar»</strong>. '
                                    .($usesFarmadocBranch || $medicationWarehouse !== null
                                        ? 'Los agregados a mano y los que están sin existencia se pueden recetar y quedan registrados en <strong>Fallas de inventario</strong>.'
                                        : 'Los agregados a mano quedan registrados en <strong>Fallas de inventario</strong>.')
                                    .'</span>'
                                ))
                                ->columnSpanFull(),
                            Repeater::make('medications')
                                ->table(array_values(array_filter([
                                    $showMedicationInventory ? TableColumn::make('Inventario TDC (cubierto)')->width('26%') : null,
                                    $showCoveredText ? TableColumn::make($coveredColumnLabel)->width('22%') : null,
                                    TableColumn::make('No cubierto')
                                        ->width(match (true) {
                                            $medicationUncoveredOnly => '36%',
                                            $providerCoverage => '22%',
                                            default => '26%',
                                        })
                                        ->markAsRequired($medicationUncoveredOnly),
                                    TableColumn::make('Indicaciones y Duración en días')
                                        ->width(match (true) {
                                            $medicationUncoveredOnly => '42%',
                                            $providerCoverage => '44%',
                                            $showMedicationInventory => '28%',
                                            default => '36%',
                                        })
                                        ->markAsRequired(),
                                    TableColumn::make('Cantidad')->width($showMedicationInventory ? '10%' : '12%'),
                                    $usesFarmadocBranch ? TableColumn::make('Gestión directa')->width('10%') : null,
                                ])))
                                ->rules([
                                    function (Get $get) use ($providerCoverage, $coveredColumnLabel, $medicationUncoveredOnly, $usesFarmadocBranch): \Closure {
                                        $branchId = $usesFarmadocBranch ? $get('farmadoc_branch_id') : null;

                                        return function (string $attribute, mixed $value, \Closure $fail) use ($providerCoverage, $coveredColumnLabel, $medicationUncoveredOnly, $branchId): void {
                                            if (! is_array($value)) {
                                                return;
                                            }
                                            $rowNumber = 1;
                                            foreach ($value as $row) {
                                                if (is_array($row)) {
                                                    if ($medicationUncoveredOnly && TelemedicineMedicationCoverage::rowIsCovered($row)) {
                                                        $fail("En la fila {$rowNumber}: el cupo de medicamentos del plan está cubierto, solo puede indicar medicamentos no cubiertos.");
                                                    }

                                                    $exclusiveError = TelemedicineMedicationCoverage::exclusiveSourceError($row, $rowNumber);
                                                    if ($exclusiveError !== null) {
                                                        $fail($exclusiveError);
                                                    }

                                                    if ($providerCoverage && TelemedicineMedicationCoverage::rowHasInventory($row)) {
                                                        $fail(TelemedicineMedicationCoverage::providerInventoryError($rowNumber, $coveredColumnLabel));
                                                    }

                                                    if ($branchId !== null && ($branchError = TelemedicineFarmadocMedicationPicker::rowBranchError($row, $branchId, $rowNumber)) !== null) {
                                                        $fail($branchError);
                                                    }

                                                    $hasInventory = TelemedicineMedicationCoverage::rowHasInventory($row)
                                                        || TelemedicineMedicationCoverage::farmadocPickFromValue($row['operation_inventory_id'] ?? null) !== null;
                                                    if ($hasInventory && (! filled($row['quantity'] ?? null) || (int) $row['quantity'] < 1)) {
                                                        $fail(__('En la fila :n debe indicar la cantidad a entregar (mínimo 1) cuando selecciona inventario TDC.', ['n' => $rowNumber]));
                                                    }
                                                }
                                                $rowNumber++;
                                            }
                                        };
                                    },
                                ])
                                // Al quitar una fila, su comprobante de gestión directa también sale.
                                ->afterStateUpdated(fn (Get $get, Set $set) => $syncDirectDeliveries($get, $set, ''))
                                ->schema([
                                    ...(! $showMedicationInventory ? [] : [
                                        Select::make('operation_inventory_id')
                                            ->placeholder(fn (Get $get): string => $rowLocked($get) ? 'Primero elija la sucursal' : 'Buscar en el inventario…')
                                            ->disabled($rowLocked)
                                            ->options(fn (Get $get): array => TelemedicineFarmadocMedicationPicker::coveredOptions($rowBranch($get)))
                                            ->getSearchResultsUsing(fn (string $search, Get $get): array => TelemedicineFarmadocMedicationPicker::coveredSearch($rowBranch($get), $search))
                                            ->getOptionLabelUsing(fn (mixed $value, Get $get): ?string => TelemedicineFarmadocMedicationPicker::label($rowBranch($get), $value))
                                            ->searchable()
                                            ->preload()
                                            ->searchPrompt('Escriba el nombre o el principio activo')
                                            ->noSearchResultsMessage('Escriba al menos 3 letras para agregarlo a mano.')
                                            ->validationAttribute('medicamento del inventario')
                                            ->live(onBlur: false)
                                            ->afterStateUpdated(function ($state, Get $get, Set $set) use ($syncDirectDeliveries): void {
                                                if (filled($state)) {
                                                    $set('covered_medicines', null);
                                                    $set('medicines', null);
                                                    $set('quantity', 1);
                                                }

                                                $set(TelemedicineDirectMedicationDelivery::ROW_FLAG, false);
                                                $syncDirectDeliveries($get, $set, '../../');
                                            }),
                                    ]),
                                    ...(! $showCoveredText ? [] : [
                                        TextInput::make('covered_medicines')
                                            ->placeholder($coveredColumnLabel)
                                            ->maxLength(TelemedicineMedicationCoverage::MANUAL_NAME_MAX_LENGTH)
                                            ->live(onBlur: false)
                                            ->afterStateUpdated(function ($state, Set $set): void {
                                                if (filled($state)) {
                                                    $set('operation_inventory_id', null);
                                                    $set('medicines', null);
                                                }
                                            })
                                            ->afterStateUpdatedJs(<<<'JS'
                                            $set('covered_medicines', $state.toUpperCase());
                                        JS),
                                    ]),
                                    Select::make('medicines')
                                        ->placeholder(fn (Get $get): string => $usesFarmadocBranch && $rowLocked($get) ? 'Primero elija la sucursal' : 'Buscar no cubierto…')
                                        ->disabled(fn (Get $get): bool => $usesFarmadocBranch && $rowLocked($get))
                                        ->options(fn (Get $get): array => $usesFarmadocBranch
                                            ? TelemedicineFarmadocMedicationPicker::uncoveredOptions($rowBranch($get))
                                            : TelemedicineMedicationPicker::uncoveredOptions($medicationWarehouse))
                                        ->getSearchResultsUsing(fn (string $search, Get $get): array => $usesFarmadocBranch
                                            ? TelemedicineFarmadocMedicationPicker::uncoveredSearch($rowBranch($get), $search)
                                            : TelemedicineMedicationPicker::uncoveredSearch($medicationWarehouse, $search))
                                        ->getOptionLabelUsing(fn (mixed $value, Get $get): ?string => $usesFarmadocBranch
                                            ? TelemedicineFarmadocMedicationPicker::label($rowBranch($get), $value)
                                            : TelemedicineMedicationPicker::uncoveredLabel($medicationWarehouse, $value))
                                        ->searchable()
                                        ->preload()
                                        ->searchPrompt('Escriba el nombre o el principio activo')
                                        ->noSearchResultsMessage('Escriba al menos 3 letras para agregarlo a mano.')
                                        ->required($medicationUncoveredOnly)
                                        ->validationAttribute('medicamento no cubierto')
                                        ->rule('max:'.TelemedicineMedicationCoverage::MANUAL_NAME_MAX_LENGTH)
                                        ->live(onBlur: false)
                                        ->afterStateUpdated(function ($state, Get $get, Set $set) use ($syncDirectDeliveries): void {
                                            if (filled($state)) {
                                                $set('operation_inventory_id', null);
                                                $set('covered_medicines', null);
                                            }

                                            $set(TelemedicineDirectMedicationDelivery::ROW_FLAG, false);
                                            $syncDirectDeliveries($get, $set, '../../');
                                        }),
                                    TextInput::make('indications')
                                        ->placeholder('Ej.: 1 TABLETA CADA 8 HORAS POR 5 DÍAS')
                                        ->required()
                                        ->maxLength(2000)
                                        ->validationAttribute('indicaciones y duración')
                                        ->afterStateUpdatedJs(<<<'JS'
                                        $set('indications', $state.toUpperCase());
                                    JS),
                                    TextInput::make('quantity')
                                        ->numeric()
                                        ->integer()
                                        ->minValue(1)
                                        ->maxValue(9999)
                                        ->default(1)
                                        ->live(onBlur: true)
                                        ->required(fn (Get $get): bool => TelemedicineMedicationCoverage::rowHasInventory(['operation_inventory_id' => $get('operation_inventory_id')])
                                            || TelemedicineMedicationCoverage::farmadocPickFromValue($get('operation_inventory_id')) !== null)
                                        ->validationAttribute('cantidad')
                                        // Si supera la existencia se permite: queda como falla de inventario al guardar.
                                        ->rule(function (Get $get): \Closure {
                                            return function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                                                if (! TelemedicineMedicationCoverage::rowHasInventory(['operation_inventory_id' => $get('operation_inventory_id')])
                                                    && TelemedicineMedicationCoverage::farmadocPickFromValue($get('operation_inventory_id')) === null) {
                                                    return;
                                                }

                                                if ((int) $value < 1) {
                                                    $fail('Debe indicar la cantidad a entregar (mínimo 1).');
                                                }
                                            };
                                        })
                                        ->afterStateUpdated(fn (Get $get, Set $set) => $syncDirectDeliveries($get, $set, '../../')),
                                    ...(! $usesFarmadocBranch ? [] : [
                                        Checkbox::make(TelemedicineDirectMedicationDelivery::ROW_FLAG)
                                            ->label('Entregar ahora')
                                            ->default(false)
                                            ->visible(fn (Get $get): bool => TelemedicineDirectMedicationDelivery::rowIsEligible(
                                                ['operation_inventory_id' => $get('operation_inventory_id'), 'medicines' => $get('medicines')],
                                                $get('../../farmadoc_branch_id'),
                                                $corporatePayerAvailable(),
                                            ))
                                            ->extraFieldWrapperAttributes(['title' => 'Márquelo si usted entrega el medicamento al paciente ahora. Deberá cargar el comprobante y el ítem queda finalizado al registrar la consulta.'])
                                            ->live()
                                            ->afterStateUpdated(fn (Get $get, Set $set) => $syncDirectDeliveries($get, $set, '../../')),
                                    ]),
                                ]),
                            ...(! $usesFarmadocBranch ? [] : [
                                Placeholder::make('direct_delivery_corporate_notice')
                                    ->hiddenLabel()
                                    ->content(new HtmlString('<span class="text-sm text-amber-700 dark:text-amber-300">Paciente sin grupo corporativo: los no cubiertos los gestiona Operaciones (no aplica la gestión directa).</span>'))
                                    ->visible(function (Get $get) use ($corporatePayerAvailable): bool {
                                        $rows = $get('medications');

                                        if (! is_array($rows) || $corporatePayerAvailable()) {
                                            return false;
                                        }

                                        foreach ($rows as $row) {
                                            if (is_array($row) && TelemedicineDirectMedicationDelivery::rowNeedsCorporatePayer($row, $get('farmadoc_branch_id'), false)) {
                                                return true;
                                            }
                                        }

                                        return false;
                                    })
                                    ->columnSpanFull(),
                                Repeater::make(TelemedicineDirectMedicationDelivery::FORM_FIELD)
                                    ->label('Comprobante de gestión directa')
                                    ->helperText('Por cada medicamento marcado en «Gestión directa»: cargue ahora la foto del comprobante o elija «Enviar link» para que la cargue otra persona (enfermera, secretaria) desde su teléfono. Al registrar se generan la cotización y la orden con TU DOCTOR EN CASA, C.A. (los no cubiertos, con factura al grupo corporativo) y se descuenta de la sucursal; la orden se finaliza en cuanto llega el comprobante.')
                                    ->addable(false)
                                    ->deletable(false)
                                    ->reorderable(false)
                                    ->defaultItems(0)
                                    ->visible(fn (Get $get): bool => filled($get(TelemedicineDirectMedicationDelivery::FORM_FIELD)))
                                    ->itemLabel(fn (array $state): string => (string) ($state['medicine'] ?? 'Medicamento'))
                                    ->schema([
                                        Hidden::make('row_key'),
                                        Hidden::make('medicine'),
                                        Hidden::make('covered'),
                                        Hidden::make('quantity'),
                                        Hidden::make('available'),
                                        Placeholder::make('direct_delivery_summary')
                                            ->hiddenLabel()
                                            ->content(function (Get $get): HtmlString {
                                                $quantity = max(1, (int) $get('quantity'));
                                                $available = $get('available');
                                                $delivered = is_numeric($available) ? min($quantity, (int) $available) : $quantity;
                                                $text = 'Entrega ahora: <strong>'.$delivered.'</strong>'.(is_numeric($available) ? ' (existencia en la sucursal: '.(int) $available.')' : '').'.';

                                                if ($delivered < $quantity) {
                                                    $text .= ' Los <strong>'.($quantity - $delivered).'</strong> restantes quedan pendientes para que Operaciones los gestione.';
                                                }

                                                if ($get('covered') === false || $get('covered') === '0' || $get('covered') === 0) {
                                                    $text .= ' No cubierto: se factura al grupo corporativo del paciente.';
                                                }

                                                return new HtmlString('<span class="text-sm text-gray-600 dark:text-gray-300">'.$text.'</span>');
                                            })
                                            ->columnSpanFull(),
                                        ToggleButtons::make('receipt_mode')
                                            ->label('Comprobante')
                                            ->options([
                                                TelemedicineDirectMedicationDelivery::MODE_NOW => 'Cargar ahora',
                                                TelemedicineDirectMedicationDelivery::MODE_LINK => 'Enviar link',
                                            ])
                                            ->icons([
                                                TelemedicineDirectMedicationDelivery::MODE_NOW => Heroicon::OutlinedCamera,
                                                TelemedicineDirectMedicationDelivery::MODE_LINK => Heroicon::OutlinedPaperAirplane,
                                            ])
                                            ->colors([
                                                TelemedicineDirectMedicationDelivery::MODE_NOW => 'primary',
                                                TelemedicineDirectMedicationDelivery::MODE_LINK => 'warning',
                                            ])
                                            ->default(TelemedicineDirectMedicationDelivery::MODE_NOW)
                                            ->inline()
                                            ->live()
                                            ->helperText(fn (Get $get): string => $get('receipt_mode') === TelemedicineDirectMedicationDelivery::MODE_LINK
                                                ? 'Se envía un link por WhatsApp o correo: la persona toma la foto con el teléfono y la orden se finaliza sola. El registro no se detiene.'
                                                : 'Cargue la foto o el PDF del comprobante ahora.')
                                            ->columnSpanFull(),
                                        Select::make('document_type_ids')
                                            ->label('Tipo(s) de documento')
                                            ->helperText('Seleccione uno o varios tipos según la información del archivo.')
                                            ->options(fn (): array => OperationDocumentList::query()->orderBy('name')->pluck('name', 'id')->all())
                                            ->multiple()
                                            ->searchable()
                                            ->preload()
                                            ->visible(fn (Get $get): bool => $get('receipt_mode') !== TelemedicineDirectMedicationDelivery::MODE_LINK)
                                            ->required(fn (Get $get): bool => $get('receipt_mode') !== TelemedicineDirectMedicationDelivery::MODE_LINK)
                                            ->validationMessages(['required' => 'Indique al menos un tipo de documento.']),
                                        FileUpload::make('document_file')
                                            ->label('Imagen o documento')
                                            ->disk('public')
                                            ->directory(TelemedicineDirectMedicationDelivery::DIRECTORY.'/'.now()->format('Y/m'))
                                            ->acceptedFileTypes(['image/*', 'application/pdf'])
                                            ->maxSize(TelemedicineDirectMedicationDelivery::MAX_FILE_KB)
                                            ->visible(fn (Get $get): bool => $get('receipt_mode') !== TelemedicineDirectMedicationDelivery::MODE_LINK)
                                            ->required(fn (Get $get): bool => $get('receipt_mode') !== TelemedicineDirectMedicationDelivery::MODE_LINK)
                                            ->helperText('Foto o PDF del comprobante. Máximo 10 MB.')
                                            ->validationMessages([
                                                'required' => 'Cargue la imagen o el documento de la entrega.',
                                                'max' => 'El archivo no puede superar los 10 MB.',
                                            ]),
                                    ])
                                    ->columns(2)
                                    ->columnSpanFull(),
                                Section::make('¿A quién se envía el link del comprobante?')
                                    ->description('La persona recibe el link por WhatsApp y/o correo, toma la foto con el teléfono y la orden se finaliza sola. El link vence en '.TelemedicineReceiptUploadLinks::VALIDITY_HOURS.' horas; si no la cargan, Operaciones la carga como siempre.')
                                    ->icon(Heroicon::OutlinedPaperAirplane)
                                    ->statePath(TelemedicineReceiptUploadLinks::FORM_FIELD)
                                    ->visible(function (Get $get): bool {
                                        foreach ((array) $get(TelemedicineDirectMedicationDelivery::FORM_FIELD) as $entry) {
                                            if (is_array($entry) && ($entry['receipt_mode'] ?? null) === TelemedicineDirectMedicationDelivery::MODE_LINK) {
                                                return true;
                                            }
                                        }

                                        return false;
                                    })
                                    ->schema([
                                        Select::make('contact_id')
                                            ->label('Persona guardada')
                                            ->placeholder('Otra persona (escribir sus datos)')
                                            ->options(fn (): array => TelemedicineReceiptUploadLinks::contactOptions(Auth::user() instanceof User ? Auth::user() : null))
                                            ->helperText('Las personas a las que ya envió el link quedan guardadas: elíjala y listo.')
                                            ->native(false)
                                            ->live()
                                            ->columnSpanFull(),
                                        TextInput::make('name')
                                            ->label('Nombre')
                                            ->placeholder('Ej.: Enf. María Pérez')
                                            ->maxLength(150)
                                            ->visible(fn (Get $get): bool => blank($get('contact_id'))),
                                        TextInput::make('phone')
                                            ->label('WhatsApp')
                                            ->placeholder('0414-1234567')
                                            ->tel()
                                            ->maxLength(30)
                                            ->visible(fn (Get $get): bool => blank($get('contact_id')))
                                            ->helperText('Celular con WhatsApp.'),
                                        TextInput::make('email')
                                            ->label('Correo')
                                            ->placeholder('nombre@correo.com')
                                            ->email()
                                            ->maxLength(150)
                                            ->visible(fn (Get $get): bool => blank($get('contact_id')))
                                            ->helperText('Indique WhatsApp, correo o ambos.'),
                                    ])
                                    ->columns(3)
                                    ->columnSpanFull(),
                            ]),
                        ]),

                    Step::make('Laboratorios y Estudios de Imagenología')
                        ->key(TelemedicineConsultationWizardSteps::LABS, isInheritable: false)
                        ->description('Laboratorios e imagenología cubiertos y no cubiertos.')
                        ->icon(Heroicon::OutlinedPhoto)
                        ->hidden(fn (Get $get) => $get('feedbackOne') == true || ! in_array(2, $get('complements')))
                        ->schema([
                            self::returnToReviewBar(),
                            // ...
                            Grid::make()
                                ->schema([
                                    Fieldset::make('Exámenes Laboratorios')
                                        ->schema([
                                            Select::make('labs')
                                                ->label('Laboratorios (CUBIERTOS)')
                                                ->options(TelemedicineListLaboratory::where('type', 'CUBIERTO')->get()->pluck('name', 'name'))
                                                ->visible(fn (Component $livewire): bool => TelemedicineConsultationClinicalUi::channelIsContemplated(ClinicalServiceChannel::Laboratory)
                                                    && ! ClinicalQuotaFormGuard::coveredIsHidden($livewire, ClinicalServiceChannel::Laboratory))
                                                ->multiple()
                                                ->live(onBlur: true)
                                                ->helperText(fn (): string => TelemedicineConsultationClinicalUi::channelHelper(ClinicalServiceChannel::Laboratory)
                                                    ?? 'Seleccione el/los exámenes de Laboratorio que requiera el paciente'),
                                            Select::make('other_labs')
                                                ->label('Otros Laboratorio (NO CUBIERTOS)')
                                                ->options(TelemedicineListLaboratory::where('type', 'NO CUBIERTO')->get()->pluck('name', 'name'))
                                                ->multiple()
                                                ->live(onBlur: true)
                                                ->helperText(fn (Component $livewire): string => ClinicalQuotaFormGuard::uncoveredOnlyNotice($livewire, ClinicalServiceChannel::Laboratory)
                                                    ?? 'No cubiertos por el plan: se registran y no consumen cupo de laboratorio.'),
                                        ])->columns(1),
                                    Fieldset::make('Imagenología')
                                        ->schema([
                                            Select::make('studies')
                                                ->label('Estudios de Imágenes (CUBIERTOS)')
                                                ->live()
                                                ->options(TelemedicineListStudy::where('type', 'CUBIERTO')->get()->pluck('name', 'name'))
                                                ->visible(fn (Component $livewire): bool => TelemedicineConsultationClinicalUi::channelIsContemplated(ClinicalServiceChannel::Imaging)
                                                    && ! ClinicalQuotaFormGuard::coveredIsHidden($livewire, ClinicalServiceChannel::Imaging))
                                                ->multiple()
                                                ->live(onBlur: true)
                                                ->helperText(fn (): string => TelemedicineConsultationClinicalUi::channelHelper(ClinicalServiceChannel::Imaging)
                                                    ?? 'Seleccione el/los estudios de Imágenes que requiera el paciente'),
                                            Select::make('other_studies')
                                                ->label(' Otros Estudios de Imágenes (NO CUBIERTOS)')
                                                ->live()
                                                ->options(TelemedicineListStudy::where('type', 'NO CUBIERTO')->get()->pluck('name', 'name'))
                                                ->multiple()
                                                ->live(onBlur: true)
                                                ->helperText(fn (Component $livewire): string => ClinicalQuotaFormGuard::uncoveredOnlyNotice($livewire, ClinicalServiceChannel::Imaging)
                                                    ?? 'No cubiertos por el plan: se registran y no consumen cupo de imagenología.'),
                                        ])->columnSpan(2)->columns(1),
                                    // ...
                                ])->columns(3),
                        ]),

                    Step::make('Interconsulta con Especialista')
                        ->key(TelemedicineConsultationWizardSteps::SPECIALIST, isInheritable: false)
                        ->description('Selecciona especialistas según corresponda.')
                        ->icon(Heroicon::OutlinedUserGroup)
                        ->hidden(fn (Get $get) => $get('feedbackOne') == true || ! in_array(3, $get('complements')))
                        ->schema([
                            self::returnToReviewBar(),
                            Placeholder::make('specialist_clinical_usage_notice')
                                ->hiddenLabel()
                                ->content(TelemedicineConsultationClinicalUi::SPECIALIST_NOT_CONTEMPLATED_MESSAGE)
                                ->visible(fn (): bool => ! TelemedicineConsultationClinicalUi::specialistIsContemplated())
                                ->columnSpanFull(),
                            Fieldset::make()
                                ->schema([
                                    Select::make('consult_specialist')
                                        ->label('Interconsultas Especialistas para Patologías Agudas')
                                        ->options(TelemedicineListSpecialist::where('type', 'CUBIERTO')->get()->pluck('name', 'name'))
                                        ->visible(fn (Component $livewire): bool => TelemedicineConsultationClinicalUi::specialistIsContemplated()
                                            && ! ClinicalQuotaFormGuard::coveredIsHidden($livewire, ClinicalServiceChannel::Specialist))
                                        ->multiple()
                                        ->live(onBlur: true)
                                        ->helperText(fn (): string => TelemedicineConsultationClinicalUi::channelHelper(ClinicalServiceChannel::Specialist)
                                            ?? 'Interconsultas cubiertas por el plan.'),
                                    Select::make('other_specialist')
                                        ->label('Otros Especialistas') // BVA
                                        ->options(fn () => TelemedicineListSpecialist::uncoveredNames())
                                        ->multiple()
                                        ->live(onBlur: true)
                                        ->helperText(fn (Component $livewire): string => ClinicalQuotaFormGuard::uncoveredOnlyNotice($livewire, ClinicalServiceChannel::Specialist)
                                            ?? 'Especialistas no cubiertos por el plan: se registran y no consumen cupo de especialista.'),
                                ])->columnSpanFull()->columns(2),
                        ]),

                    // Obligatorio: el botón «Registrar consulta» sólo existe en este último paso.
                    Step::make('Revisar y registrar')
                        ->key(TelemedicineConsultationWizardSteps::REVIEW, isInheritable: false)
                        ->description('Verifique todo antes de guardar.')
                        ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                        ->schema([
                            View::make('filament.telemedicina.consultations.review.step')
                                ->columnSpanFull(),
                        ]),
                ])
                    ->previousAction(fn (Action $action): Action => $action
                        ->color('gray')
                        ->extraAttributes([
                            'class' => FilamentIosButton::extraClassForFilamentColor('gray'),
                        ]))
                    ->nextAction(fn (Action $action): Action => $action
                        ->color('primary')
                        ->extraAttributes([
                            'class' => FilamentIosButton::extraClassForFilamentColor('primary'),
                        ]))
                    ->extraAttributes([
                        'class' => self::WIZARD_IOS_CLASS,
                    ])
                    ->submitAction(new HtmlString(Blade::render(<<<'BLADE'
                    <button
                        type="submit"
                        wire:loading.attr="disabled"
                        wire:target="create,save"
                        class="fi-btn fi-size-lg aviso-btn-ios-success !rounded-full px-8 py-3 text-base font-semibold tracking-tight shadow-md transition-all duration-200 active:scale-[0.98] disabled:cursor-not-allowed disabled:opacity-70"
                    >
                        <span
                            wire:loading.remove
                            wire:target="create,save"
                            class="inline-flex items-center justify-center"
                        >
                            Registrar consulta
                        </span>
                        <span
                            wire:loading.flex
                            wire:target="create,save"
                            class="hidden items-center justify-center gap-2"
                        >
                            <svg class="h-5 w-5 shrink-0 animate-spin" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                            </svg>
                            <span>Registrando…</span>
                        </span>
                    </button>
                BLADE)))
                    ->hidden(fn () => session()->get('redCode'))
                    ->columnSpanFull(),
            ]);
    }
}
