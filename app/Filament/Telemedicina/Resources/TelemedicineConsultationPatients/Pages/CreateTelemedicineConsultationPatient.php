<?php

namespace App\Filament\Telemedicina\Resources\TelemedicineConsultationPatients\Pages;

use App\Enums\ClinicalServiceChannel;
use App\Filament\Telemedicina\Resources\TelemedicineCases\TelemedicineCaseResource;
use App\Filament\Telemedicina\Resources\TelemedicineConsultationPatients\Concerns\HasAmdPhysicalExamModal;
use App\Filament\Telemedicina\Resources\TelemedicineConsultationPatients\Concerns\HasConsultationReviewStep;
use App\Filament\Telemedicina\Resources\TelemedicineConsultationPatients\Concerns\HasInformAmdModal;
use App\Filament\Telemedicina\Resources\TelemedicineConsultationPatients\Concerns\HasMedicamentosStepInfoModal;
use App\Filament\Telemedicina\Resources\TelemedicineConsultationPatients\TelemedicineConsultationPatientResource;
use App\Filament\Telemedicina\Resources\TelemedicineHistoryPatients\TelemedicineHistoryPatientResource;
use App\Http\Controllers\OperationCoordinationServiceController;
use App\Http\Controllers\TelemedicineMedicalReportController;
use App\Jobs\GeneratePdfEspecialista;
use App\Jobs\GeneratePdfImagenologia;
use App\Jobs\GeneratePdfInformeMedicoLargo;
use App\Jobs\GeneratePdfLaboratorio;
use App\Jobs\GeneratePdfMedicamentos;
use App\Jobs\SendTelemedicineConsultationDocuments;
use App\Models\ClinicalServiceOverrideChallenge;
use App\Models\ObservationCase;
use App\Models\OperationCoordinationService;
use App\Models\TelemedicineCase;
use App\Models\TelemedicineConsultationPatient;
use App\Models\TelemedicineDoctor;
use App\Models\TelemedicineHistoryPatient;
use App\Models\TelemedicinePatient;
use App\Models\TelemedicinePatientLab;
use App\Models\TelemedicinePatientMedications;
use App\Models\TelemedicinePatientSpecialty;
use App\Models\TelemedicinePatientStudy;
use App\Models\User;
use App\Services\NotificationTelemedicinaService;
use App\Services\TelemedicineSupplyConsumptionRecorder;
use App\Support\ClinicalEntitlements\AffiliateClinicalEntitlementResolver;
use App\Support\ClinicalEntitlements\ClinicalConsultationConsumption;
use App\Support\ClinicalEntitlements\ClinicalEntitlement;
use App\Support\ClinicalEntitlements\ClinicalEntitlementException;
use App\Support\ClinicalEntitlements\ClinicalServiceOverrideOtp;
use App\Support\ClinicalEntitlements\TelemedicineConsultationClinicalUi;
use App\Support\Filament\FilamentIosActionsMenu;
use App\Support\Filament\FilamentIosButton;
use App\Support\Operations\LabImagingResultsFollowUpRegistrar;
use App\Support\Operations\NonCoveredMedicationAlerts;
use App\Support\Telemedicine\ConsultationClinicalSelections;
use App\Support\Telemedicine\ConsultationCreateRoute;
use App\Support\Telemedicine\ConsultationCreateWizardDefaults;
use App\Support\Telemedicine\ConsultationFormContext;
use App\Support\Telemedicine\ProvidesConsultationFormContext;
use App\Support\Telemedicine\TelemedicineAmdFileRegistrar;
use App\Support\Telemedicine\TelemedicineAmdFollowUpVisit;
use App\Support\Telemedicine\TelemedicineAmdInformRegistrar;
use App\Support\Telemedicine\TelemedicineAmdPhysicalExamRegistrar;
use App\Support\Telemedicine\TelemedicineCaseAttachmentRegistrar;
use App\Support\Telemedicine\TelemedicineCaseDischargeGuard;
use App\Support\Telemedicine\TelemedicineCaseDocumentRegenerationService;
use App\Support\Telemedicine\TelemedicineCaseTdgReassignmentCoordination;
use App\Support\Telemedicine\TelemedicineConsultationFormErrors;
use App\Support\Telemedicine\TelemedicineConsultationReference;
use App\Support\Telemedicine\TelemedicineConsultationSigningDoctor;
use App\Support\Telemedicine\TelemedicineFollowUpReportDocument;
use App\Support\Telemedicine\TelemedicineInitialDiagnosisUpdater;
use App\Support\Telemedicine\TelemedicineMedicalTeam;
use App\Support\Telemedicine\TelemedicineMedicationCoverage;
use App\Support\Telemedicine\TelemedicineMedicationInventoryOptions;
use App\Support\Telemedicine\TelemedicineDirectMedicationDelivery;
use App\Models\TelemedicineReceiptUploadLink;
use App\Support\Telemedicine\TelemedicineReceiptUploadLinks;
use App\Support\Telemedicine\TelemedicineFarmadocMedicationPicker;
use App\Support\Telemedicine\TelemedicineInventoryShortageRecorder;
use App\Support\Telemedicine\TelemedicineMedicationsPdfRows;
use App\Support\Telemedicine\TelemedicinePatientCareHistory;
use App\Support\Telemedicine\TelemedicinePatientDeliveryEmail;
use App\Support\Telemedicine\TelemedicinePatientDisplayName;
use App\Support\Telemedicine\TelemedicinePatientHistorySummary;
use App\Support\Telemedicine\TelemedicinePatientIdentity;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class CreateTelemedicineConsultationPatient extends CreateRecord implements ProvidesConsultationFormContext
{
    use HasAmdPhysicalExamModal;
    use HasConsultationReviewStep;
    use HasInformAmdModal;
    use HasMedicamentosStepInfoModal;

    protected static string $resource = TelemedicineConsultationPatientResource::class;

    /**
     * IDs persistidos por Livewire entre requests (las props protegidas no sobreviven al submit).
     */
    #[Locked]
    public ?int $telemedicineCaseId = null;

    #[Locked]
    public ?int $telemedicinePatientId = null;

    #[Locked]
    public ?int $telemedicineConsultationId = null;

    /**
     * @var array<string, int>
     */
    #[Locked]
    public array $verifiedClinicalOverrideIds = [];

    #[Locked]
    public ?string $pendingClinicalOverridePublicId = null;

    protected ?TelemedicinePatient $patient = null;

    protected ?TelemedicineCase $case = null;

    /**
     * Última consulta del caso, cuando el asistente se abre para actualizarla.
     */
    protected ?TelemedicineConsultationPatient $contextConsultation = null;

    /**
     * Recetas y órdenes del formulario, de `mutateFormDataBeforeCreate` a
     * `afterCreate`. Vive en la petición, no en la sesión: ver
     * {@see ConsultationClinicalSelections}.
     */
    protected ?ConsultationClinicalSelections $clinicalSelections = null;

    /**
     * Sucursal del Inventario TDG (Farmadoc) que indicó el médico, validada contra las sucursales
     * habilitadas. Se guarda en cada medicamento recetado.
     *
     * @var array{id: int, name: string}|null
     */
    protected ?array $farmadocBranch = null;

    /**
     * Gestión directa: comprobante por posición de la fila de medicamentos.
     *
     * @var array<int, array{document_file: string, document_type_ids: list<int>}>
     */
    protected array $directDeliveryPlan = [];

    /**
     * Gestión directa: comprobante por id del medicamento guardado.
     *
     * @var array<int, array{document_file: string, document_type_ids: list<int>}>
     */
    protected array $directDeliveryByMedication = [];

    /**
     * Persona que cargará el comprobante desde el link (si algún medicamento se marcó «Enviar link»).
     *
     * @var array{name: string|null, phone: string|null, email: string|null}|null
     */
    protected ?array $receiptLinkRecipient = null;

    public function consultationFormContext(): ConsultationFormContext
    {
        $this->resolveConsultationContext();

        $action = session()->get('action');
        $status = session()->get('status');

        return new ConsultationFormContext(
            case: $this->case,
            patient: $this->patient,
            consultation: $this->contextConsultation,
            action: is_string($action) ? $action : null,
            status: is_string($status) ? $status : null,
        );
    }

    public function mount(): void
    {
        // 1. Caso, paciente y consulta previa salen de la URL —que es de esta
        //    pestaña— antes de inicializar el formulario. Ver ConsultationCreateRoute.
        $this->resolveConsultationContextFromRequest();

        if (! $this->patient instanceof TelemedicinePatient || ! $this->case instanceof TelemedicineCase) {
            Notification::make()
                ->title('Error: no se pudo abrir la consulta.')
                ->body('No se encontró el paciente o el caso. Vuelva a abrir el caso desde el tablero de telemedicina.')
                ->danger()
                ->send();

            $this->redirect($this->getResource()::getUrl('index'));

            return;
        }

        // El paciente siempre se toma del caso: es la identidad que se valida al guardar.
        $freshPatient = TelemedicinePatient::query()->find($this->case->telemedicine_patient_id ?? $this->patient->id);
        if ($freshPatient === null) {
            Notification::make()
                ->title('Error: paciente no encontrado.')
                ->body('No se pudo refrescar el paciente vinculado al caso.')
                ->danger()
                ->send();

            $this->redirect($this->getResource()::getUrl('index'));

            return;
        }

        $this->patient = $freshPatient;
        $this->rememberConsultationContextIds();

        // 2. Llama al mount original de Filament cuando la sesión está lista.
        parent::mount();

        if ($this->case !== null) {
            $countCase = TelemedicineConsultationPatient::query()
                ->where('telemedicine_case_id', $this->case->id)
                ->count();

            $formState = ConsultationCreateWizardDefaults::formStatePatientStepFromCaseAndPatient(
                $this->case,
                $this->patient,
                (int) Auth::user()->id,
                $countCase,
            );

            $lastConsultation = TelemedicineConsultationPatient::query()
                ->where('telemedicine_case_id', $this->case->id)
                ->orderByDesc('id')
                ->first();

            if ($lastConsultation !== null) {
                $formState = array_merge(
                    $formState,
                    ConsultationCreateWizardDefaults::formStatePrefillFromLastConsultation($lastConsultation),
                );
            }

            if ($countCase >= 1) {
                $formState = array_merge(
                    $formState,
                    TelemedicineInitialDiagnosisUpdater::formStateForCase((int) $this->case->id),
                );
            }

            $this->form->fill($formState);
        }

        // 3. Verificar si el paciente NO tiene historia clínica
        $hasHistory = TelemedicineHistoryPatient::query()
            ->where('telemedicine_patient_id', $this->patient->id)
            ->exists();

        // Si NO tiene historia, muestra el modal (o redirige)
        if (! $hasHistory) {
            // Lógica para mostrar el modal:
            // Opción A: Usar una notificación/alerta clara con un enlace para crear la historia.

            // Creo la variable de session que va a manejar la respuesta
            session()->put('redCode', true);

            Notification::make()
                ->title('¡Atención: Historia Clínica Pendiente! ⚠️')
                ->body('El paciente no tiene un registro de historia clínica. Debe crearlo antes de continuar con la consulta. Si es un paciente crítico o de emergencia ingresa por clave roja.')
                ->actions([
                    // Este es el Action que se mostrará dentro de la Notificación
                    Action::make('create_history')
                        ->label('Historia Clínica')
                        ->button()
                        ->url(
                            TelemedicineHistoryPatientResource::getUrl('create', [
                                'patientId' => $this->patient->id, // Pasa el ID del paciente
                            ])
                        )
                        ->close(),
                    Action::make('halt')
                        ->label('Clave Roja')
                        ->icon('heroicon-c-finger-print')
                        ->color('critico')
                        ->button()
                        ->dispatch('undoEditingPost')
                        ->hidden(function () {
                            $consultation = TelemedicineConsultationPatient::where('telemedicine_case_id', $this->case->id)
                                ->where('telemedicine_case_code', $this->case->code)
                                ->where('status', 'CONSULTA INICIAL')
                                ->count();
                            if ($consultation > 0) {
                                return true;
                            }

                            return false;
                        })
                        ->close(),
                ])
                ->icon('heroicon-s-exclamation-triangle')
                ->iconColor('critico')
                ->color('critico') // Usa un color que llame la atención
                ->persistent() // Mantiene la notificación hasta que se cierre o actúe
                ->send();

            // Opcional: Redirigir inmediatamente a la creación de la historia para forzar el flujo.
            // Esto elimina la necesidad de que el usuario haga clic en el botón de la notificación.
            // return $this->redirect(\App\Filament\Telemedicina\Resources\TelemedicineHistoryPatientResource::getUrl('create', ['patientId' => $this->patient->id]));
        }

        // Si SÍ tiene historia clínica, el mount() continúa y carga el formulario normalmente.
    }

    /**
     * Define los eventos de Livewire que este componente debe escuchar.
     */
    protected function getListeners(): array
    {
        return [
            // 'evento' => 'metodo_a_ejecutar'
            'undoEditingPost' => 'handleUndoEditingPost',
            'open-medicamentos-step-info-modal' => 'openMedicamentosStepInfoModal',
        ];
    }

    /**
     * Método que se ejecuta cuando se dispara el evento 'undoEditingPost'.
     *
     * @param  array  $params  (Opcional: recibe los datos pasados por el evento)
     */
    public function handleUndoEditingPost(): void
    {

        // EJEMPLO: Resetear el formulario
        session()->put('redCode', false);

        // EJEMPLO: Mostrar una notificación
        Notification::make()
            ->title('¡Alerta de Clave Roja recibida! 🚨')
            ->body('El formulario ha recibido la señal de "Clave Roja".')
            ->icon('heroicon-c-finger-print')
            ->color('urgencia') // Usa un color que llame la atención()
            ->send();
    }

    /**
     * Texto plano para la pestaña del navegador; el encabezado visual va en getHeading().
     */
    public function getTitle(): string|Htmlable
    {
        $patient = $this->headerPatient();

        if (! $patient instanceof TelemedicinePatient) {
            return 'Registrar consulta';
        }

        return collect([
            'Consulta',
            filled($this->case?->code) ? 'Caso '.$this->case->code : null,
            $patient->full_name,
        ])->filter()->implode(' · ');
    }

    /**
     * Encabezado con los datos del paciente y el número del caso de ESTA pestaña
     * (no de la sesión global, que puede pertenecer a otra pestaña abierta).
     */
    public function getHeading(): string|Htmlable
    {
        $patient = $this->headerPatient();

        if (! $patient instanceof TelemedicinePatient) {
            return 'Registrar consulta';
        }

        return new HtmlString(view('filament.telemedicina.consultations.patient-header', [
            'patientName' => $patient->full_name,
            'document' => self::formatPatientDocument($patient->nro_identificacion),
            'age' => \App\Support\PatientAge::labelOrNull($patient->birth_date, $patient->age),
            'sex' => filled($patient->sex) ? (string) $patient->sex : null,
            'caseCode' => $this->case?->code,
            'caseStatus' => $this->case?->status,
            'managedBy' => $this->case?->managed_by,
        ])->render());
    }

    private function headerPatient(): ?TelemedicinePatient
    {
        if ($this->patient instanceof TelemedicinePatient) {
            return $this->patient;
        }

        $sessionPatient = session()->get('patient');

        return $sessionPatient instanceof TelemedicinePatient ? $sessionPatient : null;
    }

    /**
     * Antes se anteponía «V-» siempre: una cédula ya guardada con prefijo (V-, E-, J-, P-) salía «V-V-…».
     */
    public static function formatPatientDocument(mixed $document): ?string
    {
        $value = trim((string) $document);

        if ($value === '') {
            return null;
        }

        return preg_match('/^[VEJPG]-?\d/i', $value) === 1 ? mb_strtoupper($value) : 'V-'.$value;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back_dashboard')
                ->label('Dashboard')
                ->icon('heroicon-s-arrow-left')
                ->color('estandar')
                ->url(route('filament.telemedicina.pages.dashboard'))
                ->extraAttributes([
                    'class' => FilamentIosButton::extraClassForFilamentColor('estandar'),
                ]),
            FilamentIosActionsMenu::make([
                Action::make('upload_case_attachment')
                    ->label('Cargar documento')
                    ->icon('heroicon-o-paper-clip')
                    ->color('primary')
                    ->visible(fn (): bool => ($this->telemedicineCaseId ?? 0) > 0)
                    ->modalHeading('Cargar documento al caso')
                    ->modalDescription(fn (): HtmlString => new HtmlString(
                        'Se guardará en la bitácora del caso como <strong>'.e($this->caseAttachmentStageLabel()).'</strong>. '
                        .'No hace falta terminar la consulta: el archivo queda registrado al pulsar «Cargar».'
                    ))
                    ->modalWidth(Width::Large)
                    ->modalSubmitActionLabel('Cargar')
                    ->closeModalByClickingAway(false)
                    ->form([
                        \Filament\Forms\Components\FileUpload::make('files')
                            ->label('Documentos o imágenes')
                            ->helperText('PDF, imágenes (JPG, PNG, WEBP, HEIC), Word o Excel. Hasta '.TelemedicineCaseAttachmentRegistrar::MAX_FILES.' archivos de 10 MB cada uno.')
                            ->disk(TelemedicineCaseAttachmentRegistrar::DISK)
                            ->directory(fn (): string => TelemedicineCaseAttachmentRegistrar::directoryForCase((int) $this->telemedicineCaseId))
                            ->visibility('public')
                            ->multiple()
                            ->maxFiles(TelemedicineCaseAttachmentRegistrar::MAX_FILES)
                            ->maxSize(TelemedicineCaseAttachmentRegistrar::MAX_SIZE_KB)
                            ->acceptedFileTypes(TelemedicineCaseAttachmentRegistrar::ACCEPTED_MIME_TYPES)
                            ->storeFileNamesIn('original_names')
                            ->openable()
                            ->downloadable()
                            ->required()
                            ->validationMessages([
                                'required' => 'Seleccione al menos un archivo.',
                            ]),
                        \Filament\Forms\Components\Textarea::make('description')
                            ->label('Descripción (opcional)')
                            ->placeholder('Ej.: Resultado de hematología traído por el paciente')
                            ->rows(2)
                            ->maxLength(500),
                    ])
                    ->action(function (array $data, Action $action): void {
                        $this->handleCaseAttachmentUpload($data, $action);
                    }),

                Action::make('preview_lab_imaging_results')
                    ->label(function (): string {
                        $count = count($this->labImagingResultPreviewDocuments());

                        return $count > 1 ? 'Ver resultados ('.$count.')' : 'Ver resultados';
                    })
                    ->icon('heroicon-o-document-magnifying-glass')
                    ->color('info')
                    ->visible(fn (): bool => $this->labImagingResultPreviewDocuments() !== [])
                    ->modalHeading('Resultados de laboratorio e imagenología')
                    ->modalDescription('Todos los archivos que Operaciones cargó para este caso. Ábralos aquí o en una pestaña nueva mientras completa la lectura.')
                    ->modalWidth(Width::SevenExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalContent(fn (): \Illuminate\Contracts\View\View => view(
                        'filament.telemedicina.consultations.lab-imaging-results-preview',
                        [
                            'documents' => $this->labImagingResultPreviewDocuments(),
                            'embeddedInModal' => true,
                        ],
                    )),

                Action::make('autorizar_fuera_de_limite')
                    ->label('Autorizar servicio extra (OTP)')
                    ->icon('heroicon-o-key')
                    ->color('warning')
                    ->visible(fn (): bool => ClinicalServiceOverrideOtp::userMayOverride(Auth::user() instanceof User ? Auth::user() : null)
                        && ($this->exhaustedChannelOptions() !== [] || filled($this->pendingClinicalOverridePublicId)))
                    ->modalHeading('Servicio fuera de límite')
                    ->modalDescription('El cupo del plan está cubierto. Se enviará una clave de 6 dígitos (5 minutos) por WhatsApp y correo a los contactos del centro de notificaciones. Ellos se la dictan al médico. Un OTP autoriza un solo servicio extra. Puede reenviar a los 2 minutos.')
                    ->modalSubmitActionLabel(fn (): string => filled($this->pendingClinicalOverridePublicId) ? 'Confirmar clave' : 'Enviar clave')
                    ->closeModalByClickingAway(false)
                    ->form([
                        \Filament\Forms\Components\Textarea::make('reason')
                            ->label('Motivo clínico')
                            ->required()
                            ->minLength(10)
                            ->rows(3)
                            ->helperText('Explique por qué este afiliado necesita un uso adicional (mínimo 10 caracteres).'),
                        \Filament\Forms\Components\Select::make('benefit_id')
                            ->label('Servicio a autorizar')
                            ->options(fn (): array => $this->exhaustedChannelOptions())
                            ->required()
                            ->native(false)
                            ->helperText('Cada beneficio agotado aparece una sola vez. Un OTP cubre ese servicio extra.'),
                        \Filament\Forms\Components\Placeholder::make('otp_status')
                            ->label('Estado de la clave')
                            ->content(fn (): string => $this->clinicalOtpStatusMessage())
                            ->visible(fn (): bool => filled($this->pendingClinicalOverridePublicId)),
                        \Filament\Forms\Components\Toggle::make('use_own_code')
                            ->label('Usar la clave que yo solicité')
                            ->helperText('Su usuario tiene permiso para autorizar este servicio sin esperar a que le dicten la clave. Queda registrado y se avisa a los autorizadores.')
                            ->live()
                            ->visible(fn (): bool => $this->canUseOwnClinicalOverrideCode())
                            ->dehydrated(fn (): bool => $this->canUseOwnClinicalOverrideCode()),
                        \Filament\Forms\Components\Textarea::make('own_code_reason')
                            ->label('¿Por qué usa su propia clave?')
                            ->placeholder('Ej.: El autorizador no respondió y el paciente necesita el servicio ahora.')
                            ->rows(2)
                            ->visible(fn (\Filament\Schemas\Components\Utilities\Get $get): bool => $this->canUseOwnClinicalOverrideCode() && (bool) $get('use_own_code'))
                            ->required(fn (\Filament\Schemas\Components\Utilities\Get $get): bool => $this->canUseOwnClinicalOverrideCode() && (bool) $get('use_own_code'))
                            ->minLength(\App\Support\Otp\SelfAuthorizedOtp::REASON_MIN_LENGTH)
                            ->maxLength(1000),
                        \App\Filament\Forms\Components\OtpBoxesInput::make('otp_code')
                            ->label('Clave de 6 dígitos')
                            ->length(6)
                            ->autofocus()
                            ->visible(fn (\Filament\Schemas\Components\Utilities\Get $get): bool => filled($this->pendingClinicalOverridePublicId) && ! ($this->canUseOwnClinicalOverrideCode() && (bool) $get('use_own_code')))
                            ->helperText('Un dígito por casilla. Puede pegar la clave completa. Pídala a quien recibió el WhatsApp o el correo.'),
                    ])
                    ->extraModalFooterActions([
                        Action::make('resendClinicalOtp')
                            ->label(fn (): string => ($wait = $this->secondsUntilClinicalOtpResend()) > 0
                                ? 'Reenviar clave ('.$wait.' s)'
                                : 'Reenviar clave')
                            ->icon('heroicon-o-arrow-path')
                            ->color('gray')
                            ->visible(fn (): bool => filled($this->pendingClinicalOverridePublicId))
                            ->disabled(fn (): bool => $this->secondsUntilClinicalOtpResend() > 0)
                            ->action(function (Action $action): void {
                                $this->resendPendingClinicalOverride();
                                $action->halt();
                            }),
                    ])
                    ->action(function (array $data, Action $action): void {
                        $this->handleClinicalOverrideModal($data, $action);
                    }),

                Action::make('create_history')
                    ->label('Registrar Historia Clínica')
                    ->slideOver()
                    ->icon('healthicons-f-health-worker-form')
                    ->color('urgencia')
                    ->action(function () {
                        $patient = session()->get('patient');

                        return redirect(TelemedicineHistoryPatientResource::getUrl('create', ['record' => $patient->id]));
                    })
                    ->hidden(function () {
                        $patient = session()->get('patient');

                        return $patient?->telemedicinePatientHistory()->exists();
                    }),

                Action::make('edit_history')
                    ->label('Editar Historia Clínica')
                    ->slideOver()
                    ->icon('healthicons-f-health-worker-form')
                    ->color('urgencia')
                    ->action(function () {
                        $patient = session()->get('patient');
                        $record = $patient?->telemedicinePatientHistory()->first();

                        return redirect(TelemedicineHistoryPatientResource::getUrl('edit', ['record' => $record->id]));
                    })
                    ->hidden(function () {
                        $patient = session()->get('patient');

                        return ! $patient?->telemedicinePatientHistory()->exists();
                    }),

                Action::make('view_history')
                    ->label('Resumen Historia Clínica')
                    ->slideOver()
                    ->icon('healthicons-f-health-worker-form')
                    ->color('primary')
                    ->modalHeading('Resumen de historia clínica')
                    ->modalDescription('Alergias, enfermedades y medicación habitual primero; debajo, cada grupo de antecedentes.')
                    ->modalWidth(Width::FourExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalContent(function (): \Illuminate\Contracts\View\View {
                        $patient = $this->currentHistoryPatient();

                        return view('filament.telemedicina.consultations.modals.clinical-history-summary', [
                            'summary' => TelemedicinePatientHistorySummary::summarize($patient?->telemedicinePatientHistory()->first()),
                            'patient' => [
                                'name' => (string) ($patient?->full_name ?? 'Paciente'),
                                'age' => \App\Support\PatientAge::labelOrNull($patient?->birth_date, $patient?->age),
                                'sex' => filled($patient?->sex) ? (string) $patient->sex : null,
                            ],
                        ]);
                    })
                    ->hidden(function () {
                        $patient = session()->get('patient');

                        return ! $patient?->telemedicinePatientHistory()->exists();
                    }),

                Action::make('consultation_history')
                    ->label('Histórico del Caso')
                    ->icon('heroicon-s-clipboard-document-list')
                    ->color('primary')
                    ->slideOver()
                    ->modalHeading('Consultas anteriores del paciente')
                    ->modalDescription('Cada caso con su consulta inicial, seguimientos y alta, y lo que se indicó en cada consulta.')
                    ->modalWidth(Width::FourExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalContent(function (): \Illuminate\Contracts\View\View {
                        $patient = $this->currentHistoryPatient();

                        return view('filament.telemedicina.consultations.modals.previous-consultations', [
                            'cases' => $patient instanceof TelemedicinePatient
                                ? TelemedicinePatientCareHistory::consultationsByCase($patient, $this->currentHistoryCaseId())
                                : [],
                        ]);
                    })
                    ->hidden(function () {
                        $patient = session()->get('patient');

                        return ! $patient?->telemedicineConsultationPatients()->exists();
                    }),

                Action::make('consultation_history_case')
                    ->label('Últimos Casos')
                    ->icon('heroicon-s-clipboard-document-list')
                    ->color('primary')
                    ->slideOver()
                    ->modalHeading('Casos del paciente')
                    ->modalDescription('Todos los casos abiertos para este paciente. Abra uno para ver su detalle completo.')
                    ->modalWidth(Width::ThreeExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalContent(function (): \Illuminate\Contracts\View\View {
                        $patient = $this->currentHistoryPatient();

                        return view('filament.telemedicina.consultations.modals.previous-cases', [
                            'cases' => $patient instanceof TelemedicinePatient
                                ? TelemedicinePatientCareHistory::cases($patient, $this->currentHistoryCaseId())
                                : [],
                        ]);
                    })
                    ->hidden(function () {
                        $patient = session()->get('patient');

                        return ! $patient?->telemedicineCases()->exists();
                    }),
            ]),
        ];
    }

    protected function getTelemedicineCaseTable() {}

    /**
     * @return array{stage: \App\Enums\TelemedicineCaseAttachmentStage, follow_up_number: int|null}
     */
    private function caseAttachmentStage(): array
    {
        $context = $this->consultationFormContext();

        return TelemedicineCaseAttachmentRegistrar::resolveStage(
            (int) $this->telemedicineCaseId,
            $context->isEditingInitialConsultation(),
            $context->action === 'edit',
        );
    }

    private function caseAttachmentStageLabel(): string
    {
        $stage = $this->caseAttachmentStage();

        return $stage['stage']->labelWithNumber($stage['follow_up_number']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function handleCaseAttachmentUpload(array $data, Action $action): void
    {
        $files = is_array($data['files'] ?? null) ? array_values($data['files']) : [];
        $originalNames = is_array($data['original_names'] ?? null) ? $data['original_names'] : [];

        $this->resolveConsultationContext();
        $case = $this->case;

        if (! $case instanceof TelemedicineCase
            || ($this->telemedicinePatientId !== null && (int) $case->telemedicine_patient_id !== (int) $this->telemedicinePatientId)) {
            TelemedicineCaseAttachmentRegistrar::deleteFiles(array_map('strval', $files));

            Notification::make()
                ->title('No se pudo cargar el documento')
                ->body('No se encontró el caso de esta consulta. Vuelva a abrirlo desde el tablero de telemedicina.')
                ->danger()
                ->send();

            $action->halt();

            return;
        }

        $stage = $this->caseAttachmentStage();
        $consultationId = $this->consultationFormContext()->action === 'edit'
            ? $this->telemedicineConsultationId
            : null;

        try {
            $attachments = TelemedicineCaseAttachmentRegistrar::register(
                case: $case,
                storedPaths: $files,
                originalNames: $originalNames,
                description: is_string($data['description'] ?? null) ? $data['description'] : null,
                stage: $stage['stage'],
                followUpNumber: $stage['follow_up_number'],
                consultationId: $consultationId,
                doctorId: TelemedicineConsultationSigningDoctor::idForUser(Auth::user()),
                userId: Auth::id() !== null ? (int) Auth::id() : null,
            );
        } catch (\InvalidArgumentException $exception) {
            Notification::make()
                ->title('No se pudo cargar el documento')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            $action->halt();

            return;
        } catch (\Throwable $exception) {
            Log::error('Error al cargar documento del médico en el caso de telemedicina.', [
                'telemedicine_case_id' => $case->id,
                'user_id' => Auth::id(),
                'exception' => $exception->getMessage(),
            ]);

            Notification::make()
                ->title('No se pudo cargar el documento')
                ->body('Ocurrió un error al guardar. Intente de nuevo; si persiste, avise a soporte.')
                ->danger()
                ->send();

            $action->halt();

            return;
        }

        $count = count($attachments);

        Notification::make()
            ->title($count === 1 ? 'Documento cargado' : $count.' documentos cargados')
            ->body('Quedó en la bitácora del caso como «'.$stage['stage']->labelWithNumber($stage['follow_up_number']).'».')
            ->success()
            ->send();
    }

    /**
     * Abre un caso anterior del paciente desde «Casos del paciente». Deja la
     * marca de sesión que muestra «Volver a Consulta» en la vista del caso.
     */
    public function openPreviousCase(int $caseId): void
    {
        $patient = $this->currentHistoryPatient();

        $case = $patient instanceof TelemedicinePatient
            ? $patient->telemedicineCases()->whereKey($caseId)->first()
            : null;

        if (! $case instanceof TelemedicineCase) {
            Notification::make()
                ->title('Caso no disponible')
                ->body('El caso no pertenece a este paciente o ya no existe.')
                ->danger()
                ->send();

            return;
        }

        session()->put('historyCasesToDetails', $case);

        $this->redirect(TelemedicineCaseResource::getUrl('view', ['record' => $case->id]));
    }

    private function currentHistoryPatient(): ?TelemedicinePatient
    {
        $this->resolveConsultationContext();

        $patient = $this->patient ?? session('patient');

        return $patient instanceof TelemedicinePatient ? $patient : null;
    }

    private function currentHistoryCaseId(): ?int
    {
        $caseId = (int) ($this->case?->id ?? $this->telemedicineCaseId ?? 0);

        return $caseId > 0 ? $caseId : null;
    }

    protected function getFormActions(): array
    {
        return [];
    }

    public function hydrate(): void
    {
        $this->resolveConsultationContext();
    }

    protected function rememberConsultationContextIds(): void
    {
        $this->telemedicineCaseId = $this->case instanceof TelemedicineCase
            ? (int) $this->case->id
            : null;
        $this->telemedicinePatientId = $this->patient instanceof TelemedicinePatient
            ? (int) $this->patient->id
            : null;
        $this->telemedicineConsultationId = $this->contextConsultation instanceof TelemedicineConsultationPatient
            ? (int) $this->contextConsultation->id
            : $this->telemedicineConsultationId;
    }

    /**
     * Primera carga: el contexto clínico viene de la URL de esta pestaña.
     * La sesión solo se usa como respaldo de enlaces antiguos (sin caseId).
     */
    protected function resolveConsultationContextFromRequest(): void
    {
        $request = request();
        $patientId = ConsultationCreateRoute::patientIdFromRequest($request);
        $caseId = ConsultationCreateRoute::caseIdFromRequest($request);
        $consultationId = ConsultationCreateRoute::consultationIdFromRequest($request);

        if ($caseId === null) {
            $sessionCase = session()->get('case');
            if ($sessionCase instanceof TelemedicineCase) {
                $caseId = (int) $sessionCase->id;
            } elseif (is_object($sessionCase) && isset($sessionCase->id)) {
                $caseId = (int) $sessionCase->id;
            }
        }

        if ($patientId === null) {
            $sessionPatient = session()->get('patient');
            if ($sessionPatient instanceof TelemedicinePatient) {
                $patientId = (int) $sessionPatient->id;
            } elseif (is_object($sessionPatient) && isset($sessionPatient->id)) {
                $patientId = (int) $sessionPatient->id;
            }
        }

        if ($consultationId === null) {
            $sessionConsultation = session()->get('consultation');
            if ($sessionConsultation instanceof TelemedicineConsultationPatient) {
                $consultationId = (int) $sessionConsultation->id;
            } elseif (is_object($sessionConsultation) && isset($sessionConsultation->id)) {
                $consultationId = (int) $sessionConsultation->id;
            }
        }

        if ($consultationId !== null && $consultationId > 0) {
            $this->contextConsultation = TelemedicineConsultationPatient::query()->find($consultationId);
            $this->telemedicineConsultationId = $this->contextConsultation instanceof TelemedicineConsultationPatient
                ? (int) $this->contextConsultation->id
                : null;

            if ($this->contextConsultation instanceof TelemedicineConsultationPatient && ($caseId === null || $caseId < 1)) {
                $caseId = (int) $this->contextConsultation->telemedicine_case_id;
            }

            if ($this->contextConsultation instanceof TelemedicineConsultationPatient && ($patientId === null || $patientId < 1)) {
                $patientId = (int) $this->contextConsultation->telemedicine_patient_id;
            }
        }

        if ($caseId !== null && $caseId > 0) {
            $this->case = TelemedicineCase::query()->find($caseId);
            $this->telemedicineCaseId = $this->case instanceof TelemedicineCase
                ? (int) $this->case->id
                : null;
        }

        if ($patientId !== null && $patientId > 0) {
            $this->patient = TelemedicinePatient::query()->find($patientId);
            $this->telemedicinePatientId = $this->patient instanceof TelemedicinePatient
                ? (int) $this->patient->id
                : null;
        }

        if ((! $this->patient instanceof TelemedicinePatient) && $this->case instanceof TelemedicineCase) {
            $linkedPatientId = (int) ($this->case->telemedicine_patient_id ?? 0);
            if ($linkedPatientId > 0) {
                $this->patient = TelemedicinePatient::query()->find($linkedPatientId);
                $this->telemedicinePatientId = $this->patient instanceof TelemedicinePatient
                    ? (int) $this->patient->id
                    : null;
            }
        }

        // Respaldo para pantallas de historia clínica que aún regresan por sesión.
        if ($this->case instanceof TelemedicineCase) {
            session(['case' => $this->case]);
        }
        if ($this->patient instanceof TelemedicinePatient) {
            session(['patient' => $this->patient]);
        }
        if ($this->contextConsultation instanceof TelemedicineConsultationPatient) {
            session(['consultation' => $this->contextConsultation]);
        }

        $this->rememberConsultationContextIds();
    }

    /**
     * Rehidrata caso/paciente en cada request Livewire desde los IDs Locked
     * (por pestaña). No reescribe la sesión global: eso contaminaba otras pestañas.
     */
    protected function resolveConsultationContext(): void
    {
        $caseId = $this->telemedicineCaseId;
        if ($caseId !== null && $caseId > 0) {
            $this->case = TelemedicineCase::query()->find($caseId);
            if ($this->case instanceof TelemedicineCase) {
                $this->telemedicineCaseId = (int) $this->case->id;
            }
        }

        $consultationId = $this->telemedicineConsultationId;
        if ($consultationId !== null && $consultationId > 0) {
            $this->contextConsultation = TelemedicineConsultationPatient::query()->find($consultationId);
            if ($this->contextConsultation instanceof TelemedicineConsultationPatient) {
                $this->telemedicineConsultationId = (int) $this->contextConsultation->id;
            }
        }

        $patientId = $this->telemedicinePatientId
            ?? (int) ($this->case?->telemedicine_patient_id ?? 0);

        if ($patientId > 0) {
            $this->patient = TelemedicinePatient::query()->find($patientId);
            if ($this->patient instanceof TelemedicinePatient) {
                $this->telemedicinePatientId = (int) $this->patient->id;
            }
        }
    }

    protected function failConsultationIdentity(string $message): never
    {
        Notification::make()
            ->title('No se pudo registrar la consulta')
            ->body($message)
            ->danger()
            ->persistent()
            ->send();

        throw ValidationException::withMessages([
            'data.telemedicine_patient_id' => [$message],
        ]);
    }

    protected function failConsultationSigningDoctor(): never
    {
        Notification::make()
            ->title('No se pudo registrar la consulta')
            ->body(TelemedicineConsultationSigningDoctor::MISSING_DOCTOR_MESSAGE)
            ->danger()
            ->persistent()
            ->send();

        throw ValidationException::withMessages([
            'data.telemedicine_doctor_id' => [TelemedicineConsultationSigningDoctor::MISSING_DOCTOR_MESSAGE],
        ]);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->resolveConsultationContext();

        // El sello del documento no se toma del caso ni del campo oculto del
        // formulario —el primero es el médico ASIGNADO y el segundo puede llegar
        // desfasado o manipulado—: se resuelve aquí, del médico en sesión, para
        // que informe, receta y órdenes lleven la firma de quien atendió. De este
        // id cuelga además la autoría que se persiste en los registros hijos.
        $signingDoctorId = TelemedicineConsultationSigningDoctor::idForUser(Auth::user());

        if ($signingDoctorId === null) {
            $this->failConsultationSigningDoctor();
        }

        $data['telemedicine_doctor_id'] = $signingDoctorId;
        $data['code_reference'] = TelemedicineConsultationReference::ensureUnique($data['code_reference'] ?? null);

        $casePatientId = (int) ($this->case?->telemedicine_patient_id ?? 0);
        $formPatientId = (int) ($data['telemedicine_patient_id'] ?? 0);
        $sessionPatientId = (int) ($this->patient?->id ?? 0);

        if ($casePatientId < 1) {
            $this->failConsultationIdentity('El caso no tiene un paciente vinculado. Vuelva a abrir la consulta desde el caso.');
        }

        if (($formPatientId > 0 && $formPatientId !== $casePatientId)
            || ($sessionPatientId > 0 && $sessionPatientId !== $casePatientId)) {
            $this->failConsultationIdentity('La identidad de la consulta no coincide con el paciente del caso. Vuelva a abrir la consulta desde el caso.');
        }

        $patient = TelemedicinePatient::query()->find($casePatientId);

        if ($patient === null) {
            $this->failConsultationIdentity('No se encontró el paciente vinculado al caso. Vuelva a abrir la consulta desde el caso.');
        }

        $this->patient = $patient;
        $this->rememberConsultationContextIds();
        $data = TelemedicinePatientIdentity::enforceConsultationIdentity($data, $patient);

        if (isset($data['feedbackOne']) && $data['feedbackOne'] == true) {
            /** El alta ya no se bloquea por servicios abiertos: quedan como están (ver afterCreate). */
            $consult = TelemedicineConsultationPatient::where('telemedicine_case_id', $data['telemedicine_case_id'])->latest()->first();
            $data['telemedicine_service_list_id'] = $consult->telemedicine_service_list_drift_id;
        }

        // El campo no se deshidrata: se toma del estado del formulario y se valida contra Farmadoc.
        $this->farmadocBranch = TelemedicineFarmadocMedicationPicker::branch($this->data['farmadoc_branch_id'] ?? null);

        // Gestión directa: el comprobante es obligatorio por cada cubierto marcado.
        $this->directDeliveryPlan = [];

        if (! ($data['feedbackOne'] ?? false)) {
            $this->runBusinessCheckVisibly(function () use ($data): void {
                $this->directDeliveryPlan = TelemedicineDirectMedicationDelivery::planFromFormData(
                    $data,
                    $this->farmadocBranch,
                    TelemedicineDirectMedicationDelivery::rowKeys($this->data['medications'] ?? null),
                    TelemedicineDirectMedicationDelivery::corporatePayerAvailable($this->patient instanceof TelemedicinePatient ? (int) $this->patient->getKey() : null),
                );

                // «Enviar link»: hace falta a quién (WhatsApp o correo). Se valida antes de guardar nada.
                $this->receiptLinkRecipient = TelemedicineDirectMedicationDelivery::planNeedsLink($this->directDeliveryPlan)
                    ? TelemedicineReceiptUploadLinks::recipientFromFormData($this->data, Auth::user() instanceof User ? Auth::user() : null)
                    : null;
            });
        }

        unset($data[TelemedicineDirectMedicationDelivery::FORM_FIELD], $data[TelemedicineReceiptUploadLinks::FORM_FIELD]);

        // Recetas y órdenes viven en la petición (no en sesión global entre pestañas).
        $this->clinicalSelections = ConsultationClinicalSelections::fromFormData($data)
            ->withoutUncontemplatedCovered(
                static fn (ClinicalServiceChannel $channel): bool => TelemedicineConsultationClinicalUi::channelIsContemplated($channel),
            );
        session()->forget([
            'medications',
            'labs',
            'other_labs',
            'studies',
            'other_studies',
            'consult_specialist',
            'other_specialist',
            'feedbackOne',
        ]);

        if (! ($data['feedbackOne'] ?? false)) {
            $overrides = $this->resolvedClinicalOverrides();
            $caseId = $this->case?->id;

            $this->runBusinessCheckVisibly(static fn () => ClinicalConsultationConsumption::assertCanSave(
                $patient,
                $data,
                $caseId,
                $overrides,
            ));
        }

        $data = $this->attachLabImagingResultDocuments($data);

        return TelemedicineInitialDiagnosisUpdater::mergeIntoConsultationFormData($data);
    }

    /**
     * Corre una regla de negocio del guardado y, si la frena, se asegura de que
     * el médico lo vea: el error va al campo del formulario (`data.…`) y además
     * como aviso, porque el campo puede estar en otro paso del asistente. Ver
     * {@see TelemedicineConsultationFormErrors}.
     *
     * @param  callable(): mixed  $check
     */
    private function runBusinessCheckVisibly(callable $check): void
    {
        try {
            $check();
        } catch (ValidationException $exception) {
            Notification::make()
                ->title('No se pudo registrar la consulta')
                ->body(TelemedicineConsultationFormErrors::summary($exception))
                ->danger()
                ->persistent()
                ->send();

            throw TelemedicineConsultationFormErrors::visible($exception);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attachLabImagingResultDocuments(array $data): array
    {
        $serviceId = (int) ($data['telemedicine_service_list_id'] ?? 0);
        $caseId = (int) ($this->case?->id ?? $data['telemedicine_case_id'] ?? 0);

        if ($caseId < 1 || ! LabImagingResultsFollowUpRegistrar::isReadingResultsServiceListId($serviceId)) {
            return $data;
        }

        $documents = LabImagingResultsFollowUpRegistrar::previewDocumentsForCase($caseId);

        if ($documents !== []) {
            $data['uploaded_documents'] = $documents;
        }

        return $data;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function labImagingResultPreviewDocuments(): array
    {
        $this->resolveConsultationContext();

        $caseId = (int) ($this->case?->id ?? $this->telemedicineCaseId ?? 0);

        return LabImagingResultsFollowUpRegistrar::previewDocumentsForCase($caseId);
    }

    /**
     * Solo Servicios Macro se autoriza con OTP: en los demás canales la consulta
     * sigue con lo no cubierto.
     *
     * @return array<string, string>
     */
    private function exhaustedChannelOptions(): array
    {
        $patient = $this->patient ?? session('patient');
        if (! $patient instanceof TelemedicinePatient) {
            return [];
        }

        $snapshot = AffiliateClinicalEntitlementResolver::forPatient($patient);
        $out = [];
        foreach ($snapshot->entitlements as $entitlement) {
            if (! $entitlement->exhausted || ! $entitlement->channel->requiresOverrideWhenExhausted()) {
                continue;
            }
            $out[(string) $entitlement->benefitId] = $entitlement->benefitLabel.' · '.$entitlement->channel->shortLabel().' · agotado';
        }

        return $out;
    }

    private function canUseOwnClinicalOverrideCode(): bool
    {
        $user = Auth::user();

        return filled($this->pendingClinicalOverridePublicId)
            && $user instanceof User
            && \App\Support\Otp\SelfAuthorizedOtp::userCan($user, \App\Enums\SystemOtpCodeKind::ClinicalLimitOverride);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function handleClinicalOverrideModal(array $data, Action $action): void
    {
        $patient = $this->patient ?? session('patient');
        $user = Auth::user();
        if (! $patient instanceof TelemedicinePatient || ! $user instanceof User) {
            Notification::make()->title('No hay paciente o médico en sesión.')->danger()->send();

            return;
        }

        $entitlement = $this->resolveOverrideEntitlement($patient, $data);
        if ($entitlement === null) {
            Notification::make()->title('Seleccione un servicio agotado incluido en el plan.')->danger()->send();

            return;
        }

        $useOwn = (bool) ($data['use_own_code'] ?? false) && $this->canUseOwnClinicalOverrideCode();
        $challenge = $useOwn ? $this->pendingClinicalChallenge($user) : null;

        try {
            $code = $useOwn && $challenge !== null
                ? \App\Support\Otp\SelfAuthorizedOtp::resolveCode($challenge, $user, \App\Enums\SystemOtpCodeKind::ClinicalLimitOverride, true, $data['own_code_reason'] ?? null, null)
                : (string) ($data['otp_code'] ?? '');
        } catch (\RuntimeException $exception) {
            Notification::make()->title('No se pudo usar su clave')->body($exception->getMessage())->danger()->send();
            $action->halt();

            return;
        }

        $code = preg_replace('/\D+/', '', $code) ?? '';

        if ($code === '') {
            $this->sendOrResendClinicalOverride($user, $patient, $entitlement, (string) ($data['reason'] ?? ''));
            $action->halt();

            return;
        }

        $challenge = $this->pendingClinicalChallenge($user);
        if ($challenge === null || ! ClinicalServiceOverrideOtp::verify($challenge, $code, (int) $user->id)) {
            Notification::make()
                ->title('Clave incorrecta o vencida')
                ->body('Revise los 6 dígitos. Tras 3 intentos fallidos debe solicitar una clave nueva.')
                ->danger()
                ->send();
            $action->halt();

            return;
        }

        $this->verifiedClinicalOverrideIds[$entitlement->channel->value] = (int) $challenge->id;
        $this->pendingClinicalOverridePublicId = null;

        if ($useOwn) {
            [$emails, $phones] = ClinicalServiceOverrideOtp::recipientContacts();

            try {
                \App\Support\Otp\SelfAuthorizedOtp::recordUse(\App\Enums\SystemOtpCodeKind::ClinicalLimitOverride, $challenge, $user, (string) ($data['own_code_reason'] ?? ''), 'Paciente: '.($patient->full_name ?? '#'.$patient->id).' · '.$entitlement->channel->shortLabel(), $emails, $phones);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
        Notification::make()
            ->title('Autorización lista')
            ->body('Puede guardar la consulta. Esta clave cubre un solo servicio extra ('.$entitlement->channel->shortLabel().').')
            ->success()
            ->send();
    }

    private function resendPendingClinicalOverride(): void
    {
        $patient = $this->patient ?? session('patient');
        $user = Auth::user();
        if (! $patient instanceof TelemedicinePatient || ! $user instanceof User) {
            return;
        }

        $challenge = $this->pendingClinicalChallenge($user);
        if ($challenge === null) {
            Notification::make()->title('No hay una clave pendiente para reenviar.')->danger()->send();

            return;
        }

        $snapshot = AffiliateClinicalEntitlementResolver::forPatient($patient);
        $entitlement = $snapshot->forBenefit((int) $challenge->benefit_id);
        if ($entitlement === null) {
            Notification::make()->title('Ese servicio ya no está en el plan.')->danger()->send();

            return;
        }

        try {
            $issued = ClinicalServiceOverrideOtp::resend($challenge, $user, $patient, $entitlement);
        } catch (ClinicalEntitlementException $exception) {
            Notification::make()->title('No se pudo reenviar')->body($exception->getMessage())->danger()->send();

            return;
        }

        $this->pendingClinicalOverridePublicId = $issued['challenge']->public_id;
        Notification::make()
            ->title('Clave reenviada')
            ->body('WhatsApp: '.$issued['phones'].' · Correo: '.$issued['emails'].'. Vence en 5 minutos.')
            ->success()
            ->send();
    }

    private function sendOrResendClinicalOverride(
        User $user,
        TelemedicinePatient $patient,
        ClinicalEntitlement $entitlement,
        string $reason,
    ): void {
        $pending = $this->pendingClinicalChallenge($user);
        if ($pending instanceof ClinicalServiceOverrideChallenge
            && (int) $pending->benefit_id === $entitlement->benefitId
            && $pending->isActive()) {
            try {
                $issued = ClinicalServiceOverrideOtp::resend($pending, $user, $patient, $entitlement);
            } catch (ClinicalEntitlementException $exception) {
                Notification::make()->title('Clave ya enviada')->body($exception->getMessage())->warning()->send();

                return;
            }

            $this->pendingClinicalOverridePublicId = $issued['challenge']->public_id;
            Notification::make()
                ->title('Clave reenviada')
                ->body('WhatsApp: '.$issued['phones'].' · Correo: '.$issued['emails'].'. Ingrese los 6 dígitos aquí mismo.')
                ->success()
                ->send();

            return;
        }

        try {
            $issued = ClinicalServiceOverrideOtp::issue(
                $user,
                $patient,
                $entitlement,
                $reason,
                $this->case?->id,
            );
        } catch (ClinicalEntitlementException $exception) {
            Notification::make()->title('No se pudo enviar la clave')->body($exception->getMessage())->danger()->send();

            return;
        }

        $this->pendingClinicalOverridePublicId = $issued['challenge']->public_id;

        if (! ($issued['delivered'] ?? true)) {
            Notification::make()
                ->title('La clave no se pudo entregar')
                ->body('No llegó a ningún autorizador. Como tiene permiso, marque «Usar la clave que yo solicité» para continuar.')
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        Notification::make()
            ->title('Clave enviada')
            ->body('WhatsApp: '.$issued['phones'].' · Correo: '.$issued['emails'].'. Tiene 5 minutos. Ingrese los 6 dígitos en esta misma ventana.')
            ->success()
            ->send();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveOverrideEntitlement(TelemedicinePatient $patient, array $data): ?ClinicalEntitlement
    {
        $snapshot = AffiliateClinicalEntitlementResolver::forPatient($patient);
        $benefitId = (int) ($data['benefit_id'] ?? 0);
        if ($benefitId > 0) {
            $entitlement = $snapshot->forBenefit($benefitId);

            return $entitlement?->channel->requiresOverrideWhenExhausted() ? $entitlement : null;
        }

        $channel = ClinicalServiceChannel::fromStored($data['channel'] ?? null);
        if ($channel === null || ! $channel->requiresOverrideWhenExhausted()) {
            return null;
        }

        return $channel === ClinicalServiceChannel::Type1
            ? $snapshot->forType1(filled($this->data['telemedicine_service_list_id'] ?? null) ? (int) $this->data['telemedicine_service_list_id'] : null)
            : $snapshot->forChannel($channel);
    }

    private function pendingClinicalChallenge(?User $user): ?ClinicalServiceOverrideChallenge
    {
        if ($user === null || ! filled($this->pendingClinicalOverridePublicId)) {
            return null;
        }

        return ClinicalServiceOverrideChallenge::query()
            ->where('public_id', $this->pendingClinicalOverridePublicId)
            ->where('user_id', $user->id)
            ->latest('id')
            ->first();
    }

    private function secondsUntilClinicalOtpResend(): int
    {
        $user = Auth::user();
        $challenge = $this->pendingClinicalChallenge($user instanceof User ? $user : null);

        return $challenge?->secondsUntilResend() ?? 0;
    }

    private function clinicalOtpStatusMessage(): string
    {
        $user = Auth::user();
        $challenge = $this->pendingClinicalChallenge($user instanceof User ? $user : null);
        if ($challenge === null) {
            return 'Aún no hay una clave pendiente.';
        }

        $wait = $challenge->secondsUntilResend();
        $expires = $challenge->expires_at?->format('H:i') ?? '—';

        return 'Clave enviada (correo: '.(int) $challenge->emails_sent.' · WhatsApp: '.(int) $challenge->phones_sent.'). Vence a las '.$expires.'.'
            .($wait > 0 ? ' Reenvío disponible en '.$wait.' segundos.' : ' Ya puede reenviar si no llegó.');
    }

    /**
     * @return array<string, ClinicalServiceOverrideChallenge>
     */
    private function resolvedClinicalOverrides(): array
    {
        if ($this->verifiedClinicalOverrideIds === []) {
            return [];
        }

        $rows = ClinicalServiceOverrideChallenge::query()
            ->whereIn('id', array_values($this->verifiedClinicalOverrideIds))
            ->get()
            ->keyBy(fn (ClinicalServiceOverrideChallenge $row): string => $row->channel instanceof ClinicalServiceChannel
                ? $row->channel->value
                : (string) $row->channel);

        return $rows->all();
    }

    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data): Model {
            $record = parent::handleRecordCreation($data);

            if (($data['feedbackOne'] ?? false) || ! $this->patient instanceof TelemedicinePatient) {
                return $record;
            }

            try {
                ClinicalConsultationConsumption::record(
                    $record instanceof TelemedicineConsultationPatient
                        ? $record
                        : TelemedicineConsultationPatient::query()->findOrFail($record->getKey()),
                    $this->patient,
                    $data,
                    $this->resolvedClinicalOverrides(),
                );
            } catch (ClinicalEntitlementException $exception) {
                throw ValidationException::withMessages([
                    'data.telemedicine_service_list_id' => [$exception->getMessage()],
                ]);
            }

            return $record;
        });
    }

    /**
     * Creamos el registro de los medicamentos
     * asignados por el medico en la consulta
     *
     * @author TuDrEnCasa
     *
     * @since 1.0
     *
     * @version 1.0
     *
     * @param  array  $data,  array $medications
     * @return void
     */
    protected function afterCreate()
    {
        try {

            $record = $this->getRecord()->toArray();

            $consultationForSupplies = $this->getRecord();

            if ($consultationForSupplies instanceof TelemedicineConsultationPatient) {
                app(TelemedicineSupplyConsumptionRecorder::class)
                    ->recordAndNotify($consultationForSupplies, $this->data['medical_supplies'] ?? []);
                LabImagingResultsFollowUpRegistrar::discardPlaceholderIfReplaced($consultationForSupplies);
            }

            if (($record['status'] ?? '') !== TelemedicineInitialDiagnosisUpdater::INITIAL_STATUS) {
                try {
                    TelemedicineInitialDiagnosisUpdater::syncFromFollowUp(
                        (int) ($record['telemedicine_case_id'] ?? 0),
                        TelemedicineAmdFollowUpVisit::diagnosisToSync($record['diagnostic_impression'] ?? null, $this->data),
                        Auth::user() instanceof User ? Auth::user() : null,
                        isset($record['code_reference']) ? (string) $record['code_reference'] : null,
                    );
                } catch (\Throwable $diagnosisException) {
                    Log::error('Error al actualizar el diagnóstico principal de la consulta inicial: '.$diagnosisException->getMessage(), [
                        'telemedicine_case_id' => $record['telemedicine_case_id'] ?? null,
                        'telemedicine_consultation_id' => $record['id'] ?? null,
                        'exception' => $diagnosisException,
                    ]);

                    Notification::make()
                        ->title('No se pudo actualizar el diagnóstico principal')
                        ->body('La consulta de seguimiento se guardó, pero el diagnóstico de la consulta inicial no se actualizó. Revise la bitácora e intente de nuevo.')
                        ->danger()
                        ->send();
                }
            }

            if ((int) ($record['telemedicine_service_list_id'] ?? 0) === TelemedicineCaseTdgReassignmentCoordination::AMD_SERVICE_LIST_ID) {
                $consultation = TelemedicineConsultationPatient::query()->find($record['id']);

                if ($consultation) {
                    // Primero el examen: al vincular el informe, su PDF lo incluye.
                    TelemedicineAmdPhysicalExamRegistrar::attachPendingToConsultation(
                        $consultation,
                        session()->get(TelemedicineAmdPhysicalExamRegistrar::SESSION_PENDING_EXAM_ID)
                            ?? $this->pendingAmdPhysicalExamId,
                    );

                    TelemedicineAmdInformRegistrar::attachPendingToConsultation(
                        $consultation,
                        session()->get(TelemedicineAmdInformRegistrar::SESSION_PENDING_INFORM_ID)
                            ?? $this->pendingAmdInformId,
                    );

                    TelemedicineAmdFileRegistrar::attachPendingToConsultation($consultation);
                }
            }

            $doctor = TelemedicineDoctor::where('id', $record['telemedicine_doctor_id'])->first()->toArray();

            $patientModel = TelemedicinePatient::query()->find($record['telemedicine_patient_id']);
            $patient = $patientModel?->toArray() ?? [];
            $patientDisplayName = TelemedicinePatientDisplayName::fromPatientOrFallback(
                $patientModel,
                $this->data['full_name'] ?? $record['full_name'] ?? null,
            );

            // Envuelve el codigo en un try catch y una transaccion para que si hay un error se pueda revertir el cambio
            DB::transaction(function () use ($record, $doctor, $patient, $patientDisplayName) {

                try {

                    // LIsta de Variables para generar los reportes
                    $dataMedicamentos = [];
                    $dataLaboratorios = [];
                    $dataEstudios = [];
                    $dataEspecialistas = [];

                    $selections = $this->clinicalSelections ?? ConsultationClinicalSelections::empty();
                    $feedbackOne = $selections->discharge;

                    $medicationsArr = TelemedicineMedicationsPdfRows::normalize($selections->medications);
                    // dd($medicationsArr);
                    $labsArr = $selections->labs;
                    $otherLabsArr = $selections->otherLabs;
                    $studiesArr = $selections->studies;
                    $otherStudiesArr = $selections->otherStudies;
                    $consultSpecialistArr = $selections->consultSpecialist;
                    $otherSpecialistArr = $selections->otherSpecialist;

                    if ($feedbackOne != true) {
                        // Cada ítem lleva la cobertura del campo donde se eligió (ver ConsultationClinicalSelections::typed).
                        $finalArrLabs = $selections->typedLabs();
                        $finalArrStudies = $selections->typedStudies();
                        $finalArrSpecialist = $selections->typedSpecialists();
                    }

                    // dd($finalArrLabs, $finalArrStudies, $finalArrSpecialist);

                    // Arreglo de medicamento
                    // if (! empty($medicationsArr) && $medicationsArr[0]['medicines'] != null || $medicationsArr[0]['operation_inventory_id'] != null) {
                    if (! empty($medicationsArr)) {
                        // dd($medicationsArr);
                        $doctorModel = TelemedicineDoctor::query()->find($record['telemedicine_doctor_id']);

                        // ...Segunda barrera: el médico de un proveedor no usa el inventario TDC (la validación del formulario ya lo impide).
                        if (TelemedicineMedicationInventoryOptions::prescriberUsesProviderCoverage($doctorModel)) {
                            $rowNumber = 1;
                            foreach ($medicationsArr as $medicationRow) {
                                if (is_array($medicationRow) && TelemedicineMedicationCoverage::rowHasInventory($medicationRow)) {
                                    throw ValidationException::withMessages([
                                        'data.medications' => TelemedicineMedicationCoverage::providerInventoryError(
                                            $rowNumber,
                                            TelemedicineMedicationInventoryOptions::providerCoverageLabel($doctorModel),
                                        ),
                                    ]);
                                }
                                $rowNumber++;
                            }
                        }

                        $medicationIdsByRow = [];

                        for ($i = 0; $i < count($medicationsArr); $i++) {
                            if (! is_array($medicationsArr[$i] ?? null)) {
                                continue;
                            }

                            $payload = TelemedicineMedicationCoverage::persistPayloadFromRow($medicationsArr[$i]);
                            if ($payload === null) {
                                continue;
                            }

                            $inventoryId = $payload['operation_inventory_id'];
                            $medications = new TelemedicinePatientMedications;
                            $medications->telemedicine_consultation_patient_id = $record['id'];
                            $medications->telemedicine_patient_id = $record['telemedicine_patient_id'];
                            $medications->telemedicine_case_id = $record['telemedicine_case_id'];
                            $medications->telemedicine_doctor_id = $record['telemedicine_doctor_id'];
                            $medications->medicine = $payload['medicine'];
                            $medications->indications = $medicationsArr[$i]['indications'];
                            $medications->duration = filled($medicationsArr[$i]['duration'] ?? null) ? (int) $medicationsArr[$i]['duration'] : null;
                            $medications->quantity = TelemedicineMedicationsPdfRows::quantityFromRow($medicationsArr[$i]);
                            $medications->telemedicine_priority_id = $record['telemedicine_priority_id'];
                            $medications->operation_inventory_id = $inventoryId;
                            $medications->is_covered = $payload['is_covered'];
                            $medications->farmadoc_branch_id = $this->farmadocBranch['id'] ?? null;
                            $medications->farmadoc_branch_name = $this->farmadocBranch['name'] ?? null;
                            $farmadocIds = TelemedicineMedicationCoverage::farmadocIdsFromRow($medicationsArr[$i]);
                            $medications->farmadoc_inventory_id = $this->farmadocBranch !== null ? $farmadocIds['farmadoc_inventory_id'] : null;
                            $medications->farmadoc_product_id = $this->farmadocBranch !== null ? $farmadocIds['farmadoc_product_id'] : null;
                            $medications->assigned_by = Auth::user()->id;
                            // El stock no sale al recetar: Operaciones lo descuenta al entregar (ServiceOrderMedicationInventory).
                            $medications->save();
                            $medicationIdsByRow[$i] = (int) $medications->id;

                            if (isset($this->directDeliveryPlan[$i]) && $medications->farmadoc_inventory_id !== null) {
                                $this->directDeliveryByMedication[(int) $medications->id] = $this->directDeliveryPlan[$i];
                            }
                        }

                        // Agregados a mano y sin existencia: quedan en «Fallas de inventario» con la consulta.
                        TelemedicineInventoryShortageRecorder::recordForConsultation(
                            consultationId: (int) $record['id'],
                            case: TelemedicineCase::query()->with('telemedicineDoctor')->find($record['telemedicine_case_id']),
                            doctor: $doctorModel,
                            patient: TelemedicinePatient::query()->find($record['telemedicine_patient_id']),
                            // Lo de gestión directa no es falla al recetar: lo que no alcance lo gestiona Operaciones.
                            rows: array_map(
                                fn (mixed $row, int $index): mixed => isset($this->directDeliveryPlan[$index]) ? null : $row,
                                $medicationsArr,
                                array_keys($medicationsArr),
                            ),
                            medicationIdsByRow: $medicationIdsByRow,
                            patientName: $patientDisplayName,
                            patientIdentification: filled($record['nro_identificacion'] ?? null) ? (string) $record['nro_identificacion'] : null,
                            farmadocBranch: $this->farmadocBranch,
                        );

                        /**
                         * Informacion para el pdf
                         * -------------------------------------------------------------------------------------------
                         *
                         * @typeDoc = Tipo de documento a generar
                         *
                         * @doctor = Informacion del doctor
                         *
                         * @recod = Informacion de la consulta
                         */
                        $typeDoc = 'medicamentos';

                        $dataMedicamentos = [
                            'fecha' => now()->format('d/m/Y'),
                            'code_reference' => $record['code_reference'],
                            'name_patiente' => $patientDisplayName,
                            'ci_patiente' => $record['nro_identificacion'],
                            'age_patiente' => $patient['age'],
                            'medicationsArr' => $medicationsArr,
                            'doctor_name' => $doctor['full_name'] ?? null,
                            'code_cm' => $doctor['code_cm'],
                            'code_mpps' => $doctor['code_mpps'],
                            'signature' => $doctor['signature'],
                            'telemedicine_case_id' => $record['telemedicine_case_id'],
                            'telemedicine_consultation_id' => $record['id'],
                            'telemedicine_patient_id' => $record['telemedicine_patient_id'],
                            'signature' => $doctor['signature'],
                        ];

                        // GeneratePdfMedicamentos::dispatch($dataMedicamentos, Auth::user(), $typeDoc)->onQueue('telemedicina');
                    }

                    // Arreglo de Laboratorios
                    if (! empty($finalArrLabs)) {
                        // Log::info('Lab: ' . json_encode($medicationsArr));
                        for ($i = 0; $i < count($finalArrLabs); $i++) {
                            $labs = new TelemedicinePatientLab;
                            $labs->telemedicine_consultation_patient_id = $record['id'];
                            $labs->telemedicine_patient_id = $record['telemedicine_patient_id'];
                            $labs->telemedicine_case_id = $record['telemedicine_case_id'];
                            $labs->telemedicine_doctor_id = $record['telemedicine_doctor_id'];
                            $labs->laboratory = $finalArrLabs[$i]['name'];
                            $labs->type = $finalArrLabs[$i]['type'];
                            $labs->assigned_by = Auth::user()->id;
                            $labs->save();
                        }

                        /**
                         * Informacion para el pdf
                         * -------------------------------------------------------------------------------------------
                         *
                         * @typeDoc = Tipo de documento a generar
                         *
                         * @doctor = Informacion del doctor
                         *
                         * @recod = Informacion de la consulta
                         */
                        $typeDoc = 'laboratorios';

                        $dataLaboratorios = [
                            'fecha' => now()->format('d/m/Y'),
                            'consultation_status' => $record['status'] ?? null,
                            'code_reference' => $record['code_reference'],
                            'name_patiente' => $patientDisplayName,
                            'ci_patiente' => $record['nro_identificacion'],
                            'age_patiente' => $patient['age'],
                            'labs' => $labsArr,
                            'other_labs' => $otherLabsArr,
                            'doctor_name' => $doctor['full_name'] ?? null,
                            'code_cm' => $doctor['code_cm'],
                            'code_mpps' => $doctor['code_mpps'],
                            'signature' => $doctor['signature'],
                            'telemedicine_case_id' => $record['telemedicine_case_id'],
                            'telemedicine_consultation_id' => $record['id'],
                            'telemedicine_patient_id' => $record['telemedicine_patient_id'],
                            'signature' => $doctor['signature'],
                        ];

                        // GeneratePdfLaboratorio::dispatch($dataLaboratorios, Auth::user(), $typeDoc)->onQueue('telemedicina');
                    }

                    // Arreglo de Estudios
                    if (! empty($finalArrStudies)) {
                        // Log::info('Estudios: ' . json_encode($medicationsArr));
                        for ($i = 0; $i < count($finalArrStudies); $i++) {
                            $study = new TelemedicinePatientStudy;
                            $study->telemedicine_consultation_patient_id = $record['id'];
                            $study->telemedicine_patient_id = $record['telemedicine_patient_id'];
                            $study->telemedicine_case_id = $record['telemedicine_case_id'];
                            $study->telemedicine_doctor_id = $record['telemedicine_doctor_id'];
                            $study->study = $finalArrStudies[$i]['name'];
                            $study->assigned_by = Auth::user()->id;
                            $study->type = $finalArrStudies[$i]['type'];
                            $study->save();
                        }

                        /**
                         * Informacion para el pdf
                         * -------------------------------------------------------------------------------------------
                         *
                         * @typeDoc = Tipo de documento a generar
                         *
                         * @doctor = Informacion del doctor
                         *
                         * @recod = Informacion de la consulta
                         */
                        $typeDoc = 'imagenologia';

                        $dataEstudios = [
                            'fecha' => now()->format('d/m/Y'),
                            'consultation_status' => $record['status'] ?? null,
                            'code_reference' => $record['code_reference'],
                            'name_patiente' => $patientDisplayName,
                            'ci_patiente' => $record['nro_identificacion'],
                            'age_patiente' => $patient['age'],
                            'studies' => $studiesArr,
                            'other_studies' => $otherStudiesArr,
                            'doctor_name' => $doctor['full_name'] ?? null,
                            'code_cm' => $doctor['code_cm'],
                            'code_mpps' => $doctor['code_mpps'],
                            'signature' => $doctor['signature'],
                            'telemedicine_case_id' => $record['telemedicine_case_id'],
                            'telemedicine_consultation_id' => $record['id'],
                            'telemedicine_patient_id' => $record['telemedicine_patient_id'],
                            'phone' => $patient['phone'],
                            'signature' => $doctor['signature'],
                        ];

                        // Bus::chain([

                        //     new GeneratePdfImagenologia($data, Auth::user(), $typeDoc),

                        //     new SendTelemedicinaDocument($data['telemedicine_patient_id'], $data['telemedicine_case_id'], Auth::user(), $patient['phone'], $typeDoc),

                        // ])->onQueue('telemedicina')->dispatch();

                        // GeneratePdfImagenologia::dispatch($dataEstudios, Auth::user(), $typeDoc)->onQueue('telemedicina');

                    }

                    // Arreglo Especialistas
                    if (! empty($finalArrSpecialist)) {
                        // Log::info('Especialista: ' . json_encode($medicationsArr));
                        for ($i = 0; $i < count($finalArrSpecialist); $i++) {
                            $specialist = new TelemedicinePatientSpecialty;
                            $specialist->telemedicine_consultation_patient_id = $record['id'];
                            $specialist->telemedicine_patient_id = $record['telemedicine_patient_id'];
                            $specialist->telemedicine_case_id = $record['telemedicine_case_id'];
                            $specialist->telemedicine_doctor_id = $record['telemedicine_doctor_id'];
                            $specialist->specialty = $finalArrSpecialist[$i]['name'];
                            $specialist->assigned_by = Auth::user()->id;
                            $specialist->type = $finalArrSpecialist[$i]['type'];
                            $specialist->save();
                        }

                        /**
                         * Informacion para el pdf
                         * -------------------------------------------------------------------------------------------
                         *
                         * @typeDoc = Tipo de documento a generar
                         *
                         * @doctor = Informacion del doctor
                         *
                         * @recod = Informacion de la consulta
                         */
                        $typeDoc = 'especialista';

                        $dataEspecialistas = [
                            'fecha' => now()->format('d/m/Y'),
                            'consultation_status' => $record['status'] ?? null,
                            'code_reference' => $record['code_reference'],
                            'name_patiente' => $patientDisplayName,
                            'ci_patiente' => $record['nro_identificacion'],
                            'age_patiente' => $patient['age'],
                            'consultSpecialistArr' => $consultSpecialistArr,
                            'other_specialist' => $otherSpecialistArr,
                            'doctor_name' => $doctor['full_name'] ?? null,
                            'code_cm' => $doctor['code_cm'],
                            'code_mpps' => $doctor['code_mpps'],
                            'signature' => $doctor['signature'],
                            'telemedicine_case_id' => $record['telemedicine_case_id'],
                            'telemedicine_consultation_id' => $record['id'],
                            'telemedicine_patient_id' => $record['telemedicine_patient_id'],
                            'signature' => $doctor['signature'],
                        ];
                        // dd($data);

                        // GeneratePdfEspecialista::dispatch($dataEspecialistas, Auth::user(), $typeDoc)->onQueue('telemedicina');
                    }

                    // ...Limpio la variable de sesion
                    session()->forget('medications');
                    session()->forget('labs');
                    session()->forget('other_labs');
                    session()->forget('studies');
                    session()->forget('other_studies');
                    session()->forget('consult_specialist');
                    session()->forget('other_specialist');

                    // ...Activacion de la clave roja
                    session()->forget('redCode');

                    // ...Limpio la variable de sesion que se generar al momento acceder al caso para la primera consulta
                    session()->forget('case');
                    session()->forget('patient');
                    session()->forget('redCode');

                    // ...Limpio la variable de sesion que se crea cuando asociamos algun antecedente de la lista
                    session()->forget('patologicalHistorySelected');

                    // Actualizo el estatus del

                    if (isset($feedbackOne) && $feedbackOne == true) {
                        $caseId = (int) $record['telemedicine_case_id'];

                        /**
                         * El alta se da aunque haya servicios en PENDIENTE o EN GESTIÓN:
                         * quedan como están y Operaciones los sigue gestionando. Solo se
                         * deja constancia en la bitácora del caso.
                         */
                        $openServicesCount = TelemedicineCaseDischargeGuard::openAssociatedServicesCount($caseId);

                        // Actualizamos la informacion en la tabla de casos
                        $case = TelemedicineCase::where('id', $caseId)->first();
                        $case->telemedicine_priority_id = isset($record['telemedicine_priority_id']) ? $record['telemedicine_priority_id'] : null;
                        $case->updated_at = now();
                        TelemedicineMedicalTeam::applyUpdatingDoctor($case, (int) $record['telemedicine_doctor_id']);
                        $case->status = 'ALTA MEDICA';
                        $case->save();

                        // Actualizamos la informacion en la tabla de consultas
                        $consult = TelemedicineConsultationPatient::where('telemedicine_case_id', $caseId)->latest()->first();
                        $consult->updated_at = now();
                        $consult->status = 'ALTA MEDICA';
                        $consult->save();

                        if ($openServicesCount > 0) {
                            ObservationCase::query()->create([
                                'telemedicine_case_id' => $caseId,
                                'description' => TelemedicineCaseDischargeGuard::dischargeBitacoraNote(
                                    $openServicesCount,
                                    (string) ($doctor['full_name'] ?? Auth::user()?->name ?? 'SISTEMA'),
                                ),
                                'created_by' => Auth::id() !== null ? (string) Auth::id() : 'SISTEMA',
                            ]);
                        }

                        session()->forget('feedbackOne');

                    } else {
                        $case = TelemedicineCase::where('id', $record['telemedicine_case_id'])->first();
                        $case->telemedicine_priority_id = isset($record['telemedicine_priority_id']) ? $record['telemedicine_priority_id'] : null;
                        $case->updated_at = now();
                        TelemedicineMedicalTeam::applyUpdatingDoctor($case, (int) $record['telemedicine_doctor_id']);
                        $case->status = 'EN SEGUIMIENTO';
                        $case->save();
                    }

                    // Notificion al usuario de que los documentos estan siendo generados y qye luego los recibira via WP
                    $this->sendNotifications();

                    $pdfJobs = [];

                    if ($record['status'] == 'CONSULTA INICIAL') {

                        $dataInformeLargo = [
                            'fecha' => now()->format('d/m/Y'),
                            'code_reference' => $this->data['code_reference'],
                            'name_patient' => $patientDisplayName,
                            'ci_patient' => $this->data['nro_identificacion'],
                            'age_patient' => $this->data['age'],
                            'reason' => $this->data['reason_consultation'],
                            'actual_phatology' => $this->data['actual_phatology'],
                            'background' => $this->data['background'],
                            'diagnostic_impression' => $this->data['diagnostic_impression'],
                            'observations' => $this->data['observations'] ?? $record['observations'] ?? null,
                            'peso' => $this->data['peso'],
                            'estatura' => $this->data['estatura'],
                            'imc' => $this->data['imc'],
                            'phone' => $this->data['phone_ppal'],
                            'consultSpecialistArr' => $consultSpecialistArr,
                            'medicationsArr' => $medicationsArr ?? [],
                            'labsArr' => $labsArr ?? [],
                            'otherLabsArr' => $otherLabsArr ?? [],
                            'studiesArr' => $studiesArr ?? [],
                            'otherStudiesArr' => $otherStudiesArr ?? [],
                            'consultSpecialistArr' => $consultSpecialistArr ?? [],
                            'otherSpecialistArr' => $otherSpecialistArr ?? [],
                            'doctor_name' => $doctor['full_name'] ?? null,
                            'code_cm' => $doctor['code_cm'],
                            'code_mpps' => $doctor['code_mpps'],
                            'signature' => $doctor['signature'],
                            'telemedicine_case_id' => $record['telemedicine_case_id'],
                            'telemedicine_consultation_id' => $record['id'],
                            'telemedicine_patient_id' => $record['telemedicine_patient_id'],
                            'pa' => $this->data['pa'],
                            'fc' => $this->data['fc'],
                            'fr' => $this->data['fr'],
                            'temp' => $this->data['temp'],
                            'saturacion' => $this->data['saturacion'],
                        ];

                        $pdfJobs[] = new GeneratePdfInformeMedicoLargo(
                            $dataInformeLargo,
                            Auth::user(),
                            TelemedicineCaseDocumentRegenerationService::DOCUMENT_INFORME_MEDICO,
                        );
                    } elseif (TelemedicineFollowUpReportDocument::appliesTo((string) ($record['status'] ?? ''))) {
                        $pdfJobs[] = TelemedicineFollowUpReportDocument::makeJob(
                            TelemedicineFollowUpReportDocument::payloadFromCreateData(
                                $record,
                                $this->data,
                                $doctor,
                                $patientDisplayName,
                                [
                                    'medicationsArr' => $medicationsArr ?? [],
                                    'labsArr' => $labsArr ?? [],
                                    'otherLabsArr' => $otherLabsArr ?? [],
                                    'studiesArr' => $studiesArr ?? [],
                                    'otherStudiesArr' => $otherStudiesArr ?? [],
                                    'consultSpecialistArr' => $consultSpecialistArr ?? [],
                                    'otherSpecialistArr' => $otherSpecialistArr ?? [],
                                ],
                            ),
                            Auth::user(),
                        );
                    }

                    /**
                     * Ejecucion de Jobs para crear los documentos PDF
                     * ----------------------------------------------------------------------------------------------------
                     *
                     * $dataMedicamentos type array
                     * $dataLaboratorios type array
                     * $dataEstudios type array
                     * $dataEspecialistas type array
                     */
                    if ($dataMedicamentos != []) {

                        $pdfJobs[] = new GeneratePdfMedicamentos($dataMedicamentos, Auth::user(), 'medicamentos');

                        // Genero el servicio de coordinacion
                        $registeredOperationCoordinationService = OperationCoordinationServiceController::createMedicineService($record, $doctor, $patient);

                    }

                    if ($dataLaboratorios != []) {

                        $pdfJobs[] = new GeneratePdfLaboratorio($dataLaboratorios, Auth::user(), 'laboratorios');

                        $registeredOperationCoordinationService = OperationCoordinationServiceController::createLaboratoryService($record, $doctor, $patient);

                    }

                    if ($dataEstudios != []) {

                        $pdfJobs[] = new GeneratePdfImagenologia($dataEstudios, Auth::user(), 'imagenologia');

                        $registeredOperationCoordinationService = OperationCoordinationServiceController::createStudyService($record, $doctor, $patient);

                    }

                    if ($dataEspecialistas != []) {

                        $pdfJobs[] = new GeneratePdfEspecialista($dataEspecialistas, Auth::user(), 'especialista');

                        $registeredOperationCoordinationService = OperationCoordinationServiceController::createSpecialistService($record, $doctor, $patient);

                    }

                    if ($pdfJobs !== []) {
                        $consultationId = (int) $record['id'];
                        $userId = (int) Auth::id();
                        $patientPhone = (string) ($patient['phone'] ?? $this->data['phone_ppal'] ?? '');
                        $patientEmail = (string) TelemedicinePatientDeliveryEmail::for($patient);
                        $patientName = (string) ($patient['full_name'] ?? $record['full_name']);

                        Bus::batch($pdfJobs)
                            ->name('telemedicina-consultation-docs-'.$consultationId)
                            ->then(function () use ($consultationId, $patientPhone, $patientEmail, $patientName, $userId): void {
                                SendTelemedicineConsultationDocuments::dispatch(
                                    $consultationId,
                                    $patientPhone,
                                    $patientEmail !== '' ? $patientEmail : null,
                                    $patientName,
                                    $userId,
                                );
                            })
                            ->dispatch();
                    }

                    /**
                     * Creacion del servicio de coordinacion
                     * ----------------------------------------------------------------------------------------------------
                     *
                     * @record = Informacion de la consulta
                     *
                     * @doctor = Informacion del doctor
                     *
                     * @patient = Informacion del paciente
                     *
                     * * @version 1.0
                     */
                    $serviceListDriftId = (int) (
                        $record['telemedicine_service_list_drift_id']
                        ?? $this->data['telemedicine_service_list_drift_id']
                        ?? 0
                    );

                    /** TRASLADO EN AMBULANCIA */
                    if ($serviceListDriftId === 3) {
                        $registeredOperationCoordinationService = OperationCoordinationServiceController::createServiceTransportAmbulance($record, $doctor, $patient);
                    }

                    /** INGRESO A CLINICA */
                    if ($serviceListDriftId === 8) {
                        $registeredOperationCoordinationService = OperationCoordinationServiceController::createServiceEnterClinic($record, $doctor, $patient);
                    }

                    /**
                     * Creacion del informe medico
                     * ----------------------------------------------------------------------------------------------------
                     *
                     * @record = Informacion de la consulta
                     *
                     * * @version 1.0
                     */
                    TelemedicineMedicalReportController::create($record);

                    Notification::make()
                        ->title('Telemedicina creada exitosamente')
                        ->success()
                        ->send();

                } catch (\Throwable $th) {
                    Log::error('Error al crear la telemedicina: '.$th->getMessage());
                    Notification::make()
                        ->title('Error al crear la telemedicina')
                        ->body($th->getMessage())
                        ->danger()
                        ->send();
                    throw $th;
                }
            });

            $registeredOperationCoordinationService = OperationCoordinationService::query()
                ->where('telemedicine_consultation_patient_id', $record['id'])
                ->where('status', 'PENDIENTE')
                ->latest()
                ->get();

            if ($registeredOperationCoordinationService->isNotEmpty()) {
                foreach ($registeredOperationCoordinationService as $operationCoordinationService) {
                    if ($operationCoordinationService->specific_service == 'MEDICAMENTOS') {
                        $medications = TelemedicinePatientMedications::query()
                            ->where('telemedicine_consultation_patient_id', $record['id'])
                            ->latest()
                            ->get();
                        foreach ($medications as $medication) {
                            $medication->operation_coordination_service_id = $operationCoordinationService->id;
                            $medication->save();
                        }

                        NonCoveredMedicationAlerts::registerForCoordination($operationCoordinationService);

                        // Después de confirmar la consulta, en su propia transacción corta: la consulta nunca
                        // queda bloqueada esperando la cotización, la orden o a Farmadoc.
                        $coordinationForDelivery = $operationCoordinationService;
                        DB::afterCommit(fn () => $this->applyDirectMedicationDeliveries($coordinationForDelivery));
                    }
                    if ($operationCoordinationService->specific_service == 'LABORATORIOS') {
                        $labs = TelemedicinePatientLab::query()
                            ->where('telemedicine_consultation_patient_id', $record['id'])
                            ->latest()
                            ->get();
                        foreach ($labs as $lab) {
                            $lab->operation_coordination_service_id = $operationCoordinationService->id;
                            $lab->save();
                        }
                    }
                    if ($operationCoordinationService->specific_service == 'IMAGENOLOGIA') {
                        $studies = TelemedicinePatientStudy::query()
                            ->where('telemedicine_consultation_patient_id', $record['id'])
                            ->latest()
                            ->get();
                        foreach ($studies as $study) {
                            $study->operation_coordination_service_id = $operationCoordinationService->id;
                            $study->save();
                        }
                    }
                    if ($operationCoordinationService->specific_service == 'ESPECIALISTA') {
                        $specialists = TelemedicinePatientSpecialty::query()
                            ->where('telemedicine_consultation_patient_id', $record['id'])
                            ->latest()
                            ->get();
                        foreach ($specialists as $specialist) {
                            $specialist->operation_coordination_service_id = $operationCoordinationService->id;
                            $specialist->save();
                        }
                    }
                }
            }

            session()->forget('consultation');

        } catch (\Throwable $th) {
            Log::error('Error en afterCreate (telemedicina): '.$th->getMessage(), [
                'exception' => $th,
            ]);
            Notification::make()
                ->title('Error al crear la consulta de telemedicina')
                ->body($th->getMessage())
                ->danger()
                ->send();
            throw $th;
        }

    }

    /**
     * Gestión directa del médico: finaliza lo entregado y lo descuenta de la sucursal. Si falla, la
     * consulta se guarda igual y esos medicamentos quedan pendientes para Operaciones.
     */
    private function applyDirectMedicationDeliveries(OperationCoordinationService $coordination): void
    {
        $deliveries = $this->directDeliveryByMedication;
        $this->directDeliveryByMedication = [];

        if ($deliveries === [] || $this->farmadocBranch === null) {
            return;
        }

        $consultation = $this->getRecord();

        if (! $consultation instanceof TelemedicineConsultationPatient) {
            return;
        }

        $actor = Auth::user();

        if (! $actor instanceof User) {
            return;
        }

        $summary = TelemedicineDirectMedicationDelivery::apply(
            $consultation,
            $coordination,
            $deliveries,
            $this->farmadocBranch,
            $actor,
            (string) (TelemedicineDoctor::query()->whereKey($consultation->telemedicine_doctor_id)->value('full_name') ?: $actor->name ?: 'Médico'),
            $this->receiptLinkRecipient,
        );

        if ($summary['error'] !== null) {
            Notification::make()
                ->title('La gestión directa no se pudo registrar')
                ->body('La consulta se guardó. Los medicamentos marcados quedaron pendientes para que Operaciones los gestione y sus comprobantes están en el servicio. Detalle: '.$summary['error'])
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        $lines = [];

        if ($summary['delivered'] !== []) {
            $lines[] = 'Entregado y finalizado: '.implode(', ', $summary['delivered']).'.';
        }

        if ($summary['orders'] !== []) {
            $lines[] = 'Cotización(es) '.implode(', ', $summary['quotes']).' aprobada(s) y orden(es) '.implode(', ', $summary['orders']).' finalizada(s).';
        }

        if ($summary['awaiting'] !== []) {
            $lines[] = 'Entregado, esperando la foto por link: '.implode(', ', $summary['awaiting']).' (orden '.implode(', ', $summary['awaiting_orders']).').';
        }

        if ($summary['invoices'] !== []) {
            $lines[] = 'Factura de los no cubiertos: '.implode(', ', $summary['invoices']).'.';
        }

        if ($summary['pending'] !== []) {
            $lines[] = 'Pendiente para Operaciones (no alcanzó la existencia): '.implode(', ', $summary['pending']).'.';
        }

        if ($summary['without_stock'] !== []) {
            $lines[] = 'Sin existencia al guardar, queda para Operaciones: '.implode(', ', $summary['without_stock']).'.';
        }

        Notification::make()
            ->title('Gestión directa registrada')
            ->body(implode(' ', $lines))
            ->color($summary['pending'] === [] && $summary['without_stock'] === [] ? 'success' : 'warning')
            ->icon(Heroicon::OutlinedCheckBadge)
            ->persistent()
            ->send();

        if ($summary['link_url'] !== null && $summary['link'] instanceof TelemedicineReceiptUploadLink) {
            TelemedicineReceiptUploadLinks::linkNotification($summary['link_url'], $summary['link'])->send();
        }
    }

    private function sendNotifications()
    {
        $record = $this->getRecord()->toArray();

        $patient = TelemedicinePatient::where('id', $record['telemedicine_patient_id'])->first()->toArray();

        $masiveNotification = new NotificationTelemedicinaService;
        $masiveNotification->sendPreviewNotification($patient['phone']);
    }

    public function getRedirectUrl(): string
    {
        // redirect to dashboard
        return URL::route('filament.telemedicina.pages.dashboard');
    }
}
