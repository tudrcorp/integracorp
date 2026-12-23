<?php

namespace App\Providers;

use App\Filament\Administration\Resources\Helpdesks\Widgets\HelpdeskStatusWeeklyChart as AdministrationHelpdeskStatusWeeklyChart;
use App\Filament\Administration\Resources\Helpdesks\Widgets\StatsOverviewHelpdesk as AdministrationStatsOverviewHelpdesk;
use App\Filament\Business\Resources\Agencies\Widgets\ControlActividadInteraccion as AgenciesControlActividadInteraccion;
use App\Filament\Business\Resources\Agents\Widgets\ControlActividadInteraccion;
use App\Filament\Business\Resources\CorporateQuoteRequests\Widgets\CorporateQuoteRequestChannelChart;
use App\Filament\Business\Resources\CorporateQuoteRequests\Widgets\CorporateQuoteRequestsByAgencyTable;
use App\Filament\Business\Resources\CorporateQuoteRequests\Widgets\CorporateQuoteRequestsByAgentTable;
use App\Filament\Business\Resources\CorporateQuoteRequests\Widgets\StatsOverviewTotalCorporateQuoteRequest;
use App\Filament\Business\Resources\CorporateQuotes\Widgets\CorporateQuotesByAgencyTable;
use App\Filament\Business\Resources\CorporateQuotes\Widgets\CorporateQuotesByAgentTable;
use App\Filament\Business\Resources\Helpdesks\Widgets\HelpdeskStatusWeeklyChart;
use App\Filament\Business\Resources\Helpdesks\Widgets\StatsOverviewHelpdesk;
use App\Filament\Business\Resources\ProspectAgents\Widgets\ProspectAgentTasksByUserChart;
use App\Filament\Marketing\Resources\BirthdayNotifications\RelationManagers\BirthdayNotificationDeliveriesRelationManager;
use App\Filament\Marketing\Resources\Helpdesks\Widgets\HelpdeskStatusWeeklyChart as MarketingHelpdeskStatusWeeklyChart;
use App\Filament\Marketing\Resources\Helpdesks\Widgets\StatsOverviewHelpdesk as MarketingStatsOverviewHelpdesk;
use App\Filament\Operations\Resources\Helpdesks\Widgets\HelpdeskStatusWeeklyChart as OperationsHelpdeskStatusWeeklyChart;
use App\Filament\Operations\Resources\Helpdesks\Widgets\StatsOverviewHelpdesk as OperationsStatsOverviewHelpdesk;
use App\Filament\Operations\Resources\IndicadoresDeDesempeno\Widgets\ColaboradorActivitiesSpeedometerWidget;
use App\Filament\Operations\Resources\IndicadoresDeDesempeno\Widgets\ColaboradoresHelpdeskTicketsChart;
use App\Filament\Operations\Resources\IndicadoresDeDesempeno\Widgets\IndicadoresDeDesempenoChartsTabsWidget;
use App\Filament\Operations\Resources\IndicadoresDeDesempeno\Widgets\SupplierAcceptanceLettersChart;
use App\Filament\Operations\Resources\IndicadoresDeDesempeno\Widgets\SupplierNewProviderCreationChart;
use App\Filament\Operations\Resources\IndicadoresDeDesempeno\Widgets\SupplierObservationsChart;
use App\Filament\Operations\Resources\IndicadoresDeDesempeno\Widgets\SupplierProviderSystemUpdateChart;
use App\Filament\Shared\Renovations\Widgets\CorporateRenovationKpisWidget;
use App\Filament\Shared\Renovations\Widgets\IndividualRenovationKpisWidget;
use App\Listeners\LogFilamentImportActivity;
use App\Listeners\StampPlanGeneratorPopulationImport;
use App\Models\ObservationCommercialStructure;
use App\Models\PlanGenerator;
use App\Models\RrhhCargo;
use App\Models\RrhhColaborador;
use App\Models\RrhhDepartamento;
use App\Models\Supplier;
use App\Observers\ObservationCommercialStructureObserver;
use App\Observers\OrgStructureRrhhObserver;
use App\Observers\PlanGeneratorObserver;
use App\Observers\ProspectAgentTravelAgencyObserver;
use App\Observers\SupplierReportPdfObserver;
use App\Support\CrmInbox\CrmInboxNotices;
use App\Support\CrmInbox\CrmPresenceOnLogin;
use App\Support\CrmInbox\CrmPushSubscriptions;
use App\Support\Filesystem\WindowsSafeFilesystem;
use App\Support\LivePresence\LivePresenceRecorder;
use App\Support\LivePresence\QueueActivityRecorder;
use App\Support\LivePresence\SecurityAuthListener;
use App\Support\NotificationCenter\OutboundMailListener;
use App\Support\Operations\CoordinationServiceTabCounts;
use App\Support\Telemedicine\PanelLog\TelemedicinePanelLivewireMonitor;
use App\Support\Telemedicine\PanelLog\TelemedicinePanelLog;
use App\Support\Theme\IntegracorpTheme;
use App\Support\UserSessionAuditTracker;
use Filament\Actions\Imports\Events\ImportChunkProcessed;
use Filament\Actions\Imports\Events\ImportCompleted;
use Filament\Actions\Imports\Events\ImportStarted;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\View\TablesRenderHook;
use Filament\View\PanelsRenderHook;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Validated;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\HtmlString;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->app->singleton('files', fn (): Filesystem => new WindowsSafeFilesystem);
        }

        /** Bitácora del panel de Telemedicina: una instancia por petición. */
        $this->app->scoped(TelemedicinePanelLog::class);

        foreach (['backup', 'scheduled-exports', 'scheduled-notifications'] as $configName) {
            $path = config_path("{$configName}.php");

            if (! is_file($path)) {
                continue;
            }

            $this->app->make('config')->set($configName, require $path);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Créditos pendientes de bajas (sin aviso donde descontarlos): se aplican al aviso que se emita.
        \App\Models\Collection::created(static function (\App\Models\Collection $collection): void {
            static $ready = null;
            $ready ??= \Illuminate\Support\Facades\Schema::hasTable('affiliate_movements');

            if ($ready) {
                \App\Support\Affiliations\Movements\AffiliateMovements::applyPendingCredits($collection);
            }
        });

        /** Bitácora del panel de Telemedicina (Operaciones → Bitácora del panel). */
        TelemedicinePanelLivewireMonitor::register();

        /** Personas duplicadas: el bloqueo se muestra como notificación en los paneles. */
        \App\Support\Affiliations\PersonIdentity\DuplicatePersonLivewireNotifier::register();

        /** Tema Integracorp: capa opcional sobre los paneles internos; el administrador la activa en «Tema». */
        FilamentView::registerRenderHook(PanelsRenderHook::HEAD_END, fn (): HtmlString => IntegracorpTheme::stylesheet());
        FilamentView::registerRenderHook(PanelsRenderHook::BODY_START, fn (): HtmlString => IntegracorpTheme::previewBanner());
        // Menú lateral en acordeón en todos los paneles: cerrado al iniciar sesión, un grupo abierto a la vez.
        FilamentView::registerRenderHook(PanelsRenderHook::SIDEBAR_NAV_END, fn (): string => view('filament.panels.partials.sidebar-navigation-accordion-script')->render());

        /** Toggle lista / vista previa junto al buscador en Zona de descarga (todos los paneles). */
        FilamentView::registerRenderHook(
            TablesRenderHook::TOOLBAR_SEARCH_BEFORE,
            fn (): \Illuminate\Contracts\View\View => view('filament.hooks.download-zone-documents-view-toggle'),
            scopes: [
                \App\Filament\Business\Resources\DownloadZones\Pages\ListDownloadZones::class,
                \App\Filament\Marketing\Resources\DownloadZones\Pages\ListDownloadZones::class,
                \App\Filament\Operations\Resources\DownloadZones\Pages\ListDownloadZones::class,
                \App\Filament\Administration\Resources\DownloadZones\Pages\ListDownloadZones::class,
                \App\Filament\Agents\Resources\DownloadZones\Pages\ListDownloadZones::class,
                \App\Filament\Master\Resources\DownloadZones\Pages\ListDownloadZones::class,
                \App\Filament\General\Resources\DownloadZones\Pages\ListDownloadZones::class,
            ],
        );

        if (config('live-presence.enabled', true)) {
            /** Contador de consultas por petición para el monitor en vivo. */
            DB::listen(static function (): void {
                LivePresenceRecorder::$queries++;
            });

            /** Latido del navegador en todos los paneles; la vista no imprime nada sin sesión. */
            FilamentView::registerRenderHook(PanelsRenderHook::BODY_END, fn (): string => view('live-presence.beacon')->render());

            /**
             * Almuerzo y reuniones para quien tiene jornada (internos y médicos): las
             * acciones van en el menú de usuario; antes del menú, el estado y un
             * indicador mientras corren. El resto no ve nada.
             */
            FilamentView::registerRenderHook(PanelsRenderHook::USER_MENU_BEFORE, fn (): string => view('filament.hooks.work-break-toggle')->render());

            /**
             * Celular y tablet: los óvalos de accesos rápidos (internal-quick-nav) como desplegable justo antes
             * de la foto del usuario. Solo imprime algo en paneles internos y por debajo de 1024 px.
             */
            FilamentView::registerRenderHook(PanelsRenderHook::USER_MENU_BEFORE, fn (): string => view('filament.panels.internal-quick-nav-mobile')->render());
            FilamentView::registerRenderHook(PanelsRenderHook::USER_MENU_PROFILE_AFTER, fn (): string => view('filament.hooks.work-break-menu-items')->render());

            /** Seguridad: bloqueo temporal de cuentas atacadas, lista negra y detección de ataques. */
            Event::listen(Attempting::class, [SecurityAuthListener::class, 'onAttempting']);
            Event::listen(Failed::class, [SecurityAuthListener::class, 'onFailed']);
            Event::listen(Validated::class, [SecurityAuthListener::class, 'onValidated']);
            Event::listen(Login::class, [SecurityAuthListener::class, 'onLogin']);
            Event::listen(Authenticated::class, [SecurityAuthListener::class, 'onAuthenticated']);

            /** Colas: latido de los workers, rendimiento por cola y contexto de errores dentro de un trabajo. */
            Event::listen(Looping::class, [QueueActivityRecorder::class, 'onLooping']);
            Event::listen(JobProcessing::class, [QueueActivityRecorder::class, 'onProcessing']);
            Event::listen(JobProcessed::class, [QueueActivityRecorder::class, 'onProcessed']);
            Event::listen(JobFailed::class, [QueueActivityRecorder::class, 'onFailed']);
        }

        Event::listen(Login::class, [UserSessionAuditTracker::class, 'onLogin']);
        Event::listen(Login::class, [CrmPresenceOnLogin::class, 'onLogin']);
        Event::listen(Logout::class, [UserSessionAuditTracker::class, 'onLogout']);
        Event::listen(Logout::class, [CrmPushSubscriptions::class, 'onLogout']);

        Filament::serving(function (): void {
            CrmInboxNotices::flashUnread();
        });

        /** Centro de notificaciones: cada correo pasa por el guardián (puede detenerlo) y queda en la bitácora. */
        Event::listen(MessageSending::class, [OutboundMailListener::class, 'onSending']);
        Event::listen(MessageSent::class, [OutboundMailListener::class, 'onSent']);

        Event::listen(ImportStarted::class, [LogFilamentImportActivity::class, 'handleStarted']);
        Event::listen(ImportStarted::class, [StampPlanGeneratorPopulationImport::class, 'handle']);
        Event::listen(ImportChunkProcessed::class, [LogFilamentImportActivity::class, 'handleChunkProcessed']);
        Event::listen(ImportCompleted::class, [LogFilamentImportActivity::class, 'handleCompleted']);
        Event::listen(JobFailed::class, [LogFilamentImportActivity::class, 'handleJobFailed']);

        // Registro explícito para evitar fallos de auto-descubrimiento en Livewire (widgets fuera de rutas discoverWidgets).
        Livewire::component('app.filament.business.resources.agents.widgets.control-actividad-interaccion', ControlActividadInteraccion::class);
        /** Bitácora de afiliaciones: se carga diferida dentro de la ficha, así que Livewire debe poder resolverla por nombre. */
        Livewire::component('app.filament.shared.affiliation-log.affiliation-log-relation-manager', \App\Filament\Shared\AffiliationLog\AffiliationLogRelationManager::class);
        Livewire::component('app.filament.business.resources.agencies.widgets.control-actividad-interaccion', AgenciesControlActividadInteraccion::class);
        Livewire::component('app.filament.business.resources.corporate-quotes.widgets.corporate-quotes-by-agency-table', CorporateQuotesByAgencyTable::class);
        Livewire::component('app.filament.business.resources.corporate-quotes.widgets.corporate-quotes-by-agent-table', CorporateQuotesByAgentTable::class);
        Livewire::component('app.filament.business.resources.prospect-agents.widgets.prospect-agent-tasks-by-user-chart', ProspectAgentTasksByUserChart::class);
        Livewire::component('app.filament.business.resources.corporate-quote-requests.widgets.stats-overview-total-corporate-quote-request', StatsOverviewTotalCorporateQuoteRequest::class);
        Livewire::component('app.filament.business.resources.corporate-quote-requests.widgets.corporate-quote-requests-by-agency-table', CorporateQuoteRequestsByAgencyTable::class);
        Livewire::component('app.filament.business.resources.corporate-quote-requests.widgets.corporate-quote-requests-by-agent-table', CorporateQuoteRequestsByAgentTable::class);
        Livewire::component('app.filament.business.resources.corporate-quote-requests.widgets.corporate-quote-request-channel-chart', CorporateQuoteRequestChannelChart::class);

        Livewire::component('app.filament.business.resources.helpdesks.widgets.helpdesk-status-weekly-chart', HelpdeskStatusWeeklyChart::class);
        Livewire::component('app.filament.business.resources.helpdesks.widgets.stats-overview-helpdesk', StatsOverviewHelpdesk::class);
        Livewire::component('app.filament.administration.resources.helpdesks.widgets.helpdesk-status-weekly-chart', AdministrationHelpdeskStatusWeeklyChart::class);
        Livewire::component('app.filament.administration.resources.helpdesks.widgets.stats-overview-helpdesk', AdministrationStatsOverviewHelpdesk::class);
        Livewire::component('app.filament.marketing.resources.helpdesks.widgets.helpdesk-status-weekly-chart', MarketingHelpdeskStatusWeeklyChart::class);
        Livewire::component('app.filament.marketing.resources.helpdesks.widgets.stats-overview-helpdesk', MarketingStatsOverviewHelpdesk::class);
        Livewire::component('app.filament.marketing.resources.birthday-notifications.relation-managers.birthday-notification-deliveries-relation-manager', BirthdayNotificationDeliveriesRelationManager::class);
        Livewire::component('app.filament.operations.resources.helpdesks.widgets.helpdesk-status-weekly-chart', OperationsHelpdeskStatusWeeklyChart::class);
        Livewire::component('app.filament.operations.resources.helpdesks.widgets.stats-overview-helpdesk', OperationsStatsOverviewHelpdesk::class);
        Livewire::component('app.filament.operations.resources.indicadores-de-desempeno.widgets.colaborador-activities-speedometer-widget', ColaboradorActivitiesSpeedometerWidget::class);
        Livewire::component('app.filament.operations.resources.indicadores-de-desempeno.widgets.indicadores-de-desempeno-charts-tabs-widget', IndicadoresDeDesempenoChartsTabsWidget::class);
        Livewire::component('app.filament.operations.resources.indicadores-de-desempeno.widgets.colaboradores-helpdesk-tickets-chart', ColaboradoresHelpdeskTicketsChart::class);
        Livewire::component('app.filament.operations.resources.indicadores-de-desempeno.widgets.supplier-observations-chart', SupplierObservationsChart::class);
        Livewire::component('app.filament.operations.resources.indicadores-de-desempeno.widgets.supplier-provider-system-update-chart', SupplierProviderSystemUpdateChart::class);
        Livewire::component('app.filament.operations.resources.indicadores-de-desempeno.widgets.supplier-new-provider-creation-chart', SupplierNewProviderCreationChart::class);
        Livewire::component('app.filament.operations.resources.indicadores-de-desempeno.widgets.supplier-acceptance-letters-chart', SupplierAcceptanceLettersChart::class);
        Livewire::component('app.filament.shared.renovations.widgets.individual-renovation-kpis-widget', IndividualRenovationKpisWidget::class);
        Livewire::component('app.filament.shared.renovations.widgets.corporate-renovation-kpis-widget', CorporateRenovationKpisWidget::class);

        FilamentTimezone::set('America/Caracas');

        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            fn (): \Illuminate\Contracts\View\View => view('filament.hooks.session-expired-modal'),
        );

        ObservationCommercialStructure::observe(ObservationCommercialStructureObserver::class);
        PlanGenerator::observe(PlanGeneratorObserver::class);
        Supplier::observe(SupplierReportPdfObserver::class);
        \App\Models\ProspectAgent::observe(ProspectAgentTravelAgencyObserver::class);
        /** Dashboard de proveedores: quién registró/actualizó, bitácora del equipo y caché. */
        Supplier::observe(\App\Observers\ProviderActivityObserver::class);
        \App\Models\DoctorNurse::observe(\App\Observers\ProviderActivityObserver::class);
        \App\Models\CorporateAlly::observe(\App\Observers\ProviderActivityObserver::class);
        RrhhColaborador::observe(OrgStructureRrhhObserver::class);
        RrhhCargo::observe(OrgStructureRrhhObserver::class);
        RrhhDepartamento::observe(OrgStructureRrhhObserver::class);
        \App\Models\Affiliation::observe(\App\Observers\AffiliationDropoutCollectionsObserver::class);
        \App\Models\Affiliation::observe(\App\Observers\MedicalQuestionnaireLegacyObserver::class);
        \App\Models\AffiliationCorporate::observe(\App\Observers\AffiliationDropoutCollectionsObserver::class);
        \App\Models\Affiliation::observe(\App\Observers\AffiliationRenovationSyncObserver::class);
        \App\Models\AffiliationCorporate::observe(\App\Observers\AffiliationRenovationSyncObserver::class);
        /** Auditoría de cambios (Administración): antes y después de cada campo de las entidades vigiladas. */
        foreach (array_keys(\App\Support\Audit\DataChangeAuditRegistry::entities()) as $auditedModel) {
            $auditedModel::observe(\App\Observers\DataChangeAuditObserver::class);
        }

        /** En la cola, cada job es una operación propia en la auditoría. */
        \Illuminate\Support\Facades\Queue::before(function (\Illuminate\Queue\Events\JobProcessing $event): void {
            \App\Support\Audit\DataChangeAuditContext::startJob($event->job->resolveName());
        });
        /** Bitácora de afiliaciones: pagos, comprobantes, vouchers, documentos, notas y renovaciones. */
        foreach (\App\Support\AffiliationLog\AffiliationLogDescriber::MODELS as $loggedModel) {
            $loggedModel::observe(\App\Observers\AffiliationLogObserver::class);
        }

        /** Bitácora de afiliaciones: escribe en lote al terminar la petición, cada proceso en cola o comando. */
        $this->app->terminating(fn () => \App\Support\AffiliationLog\AffiliationLogger::flush());
        \Illuminate\Support\Facades\Queue::after(fn () => \App\Support\AffiliationLog\AffiliationLogger::flush());
        \Illuminate\Support\Facades\Queue::failing(fn () => \App\Support\AffiliationLog\AffiliationLogger::flush());
        \Illuminate\Support\Facades\Queue::after(fn () => \App\Support\Audit\DataChangeAuditContext::reset());

        /** Bitácora de altas y bajas con fecha (pre-facturación de capitado). */
        foreach ([\App\Models\Affiliate::class, \App\Models\AffiliateCorporate::class, \App\Models\CompanyAssociate::class, \App\Models\Affiliation::class, \App\Models\AffiliationCorporate::class] as $statusMovementModel) {
            $statusMovementModel::observe(\App\Observers\AffiliateStatusMovementObserver::class);
        }
        CoordinationServiceTabCounts::registerCacheInvalidation();

        FilamentColor::register([
            'azulOscuro' => Color::hex('#052F60'),
            'azulClaro' => Color::hex('#305B93'),
            'azul' => Color::hex('#5488AE'),
            'verdeOpaco' => Color::hex('#4A8982'),
            'verde' => Color::hex('#529471'),
            'gris' => Color::hex('#E8EBEA'),

            'no-urgente' => Color::hex('#005ca9'),
            'estandar' => Color::hex('#02976d'),
            'urgencia' => Color::hex('#eab527'),
            'emergencia' => Color::hex('#f17f29'),
            'critico' => Color::hex('#e4003b'),

            'planIncial' => Color::hex('#9ce1ff'),
            'planIdeal' => Color::hex('#25b4e7'),
            'planEspecial' => Color::hex('#2d89ca'),
            'planCorp' => Color::hex('#3b82f6'),

            'verdeApple' => Color::hex('#34c759'),
        ]);
    }

    private function registerTravelResourcesSecurityAudits(): void
    {
        TravelAgency::created(function (TravelAgency $agency): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->travelAction('TRAVEL_AGENCY_CREATED'),
                'travel-agencies.model.created',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'travel_agency_id' => $agency->id,
                    'name' => $agency->name,
                    'email' => $agency->email,
                    'status' => $agency->status,
                ]
            );
        });

        TravelAgency::updated(function (TravelAgency $agency): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->travelAction('TRAVEL_AGENCY_UPDATED'),
                'travel-agencies.model.updated',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'travel_agency_id' => $agency->id,
                    'name' => $agency->name,
                    'email' => $agency->email,
                    'changed_fields' => $this->resolveChangedFields($agency),
                ]
            );
        });

        TravelAgency::deleted(function (TravelAgency $agency): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->travelAction('TRAVEL_AGENCY_DELETED'),
                'travel-agencies.model.deleted',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'travel_agency_id' => $agency->id,
                    'name' => $agency->name,
                    'email' => $agency->email,
                ]
            );
        });

        TravelAgent::created(function (TravelAgent $agent): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->travelAction('TRAVEL_AGENT_CREATED'),
                'travel-agents.model.created',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'travel_agent_id' => $agent->id,
                    'name' => $agent->name,
                    'email' => $agent->email,
                    'travel_agency_id' => $agent->travel_agency_id,
                ]
            );
        });

        TravelAgent::updated(function (TravelAgent $agent): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->travelAction('TRAVEL_AGENT_UPDATED'),
                'travel-agents.model.updated',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'travel_agent_id' => $agent->id,
                    'name' => $agent->name,
                    'email' => $agent->email,
                    'travel_agency_id' => $agent->travel_agency_id,
                    'changed_fields' => $this->resolveChangedFields($agent),
                ]
            );
        });

        TravelAgent::deleted(function (TravelAgent $agent): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->travelAction('TRAVEL_AGENT_DELETED'),
                'travel-agents.model.deleted',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'travel_agent_id' => $agent->id,
                    'name' => $agent->name,
                    'email' => $agent->email,
                    'travel_agency_id' => $agent->travel_agency_id,
                ]
            );
        });
    }

    private function registerQuoteResourcesSecurityAudits(): void
    {
        CorporateQuoteRequest::created(function (CorporateQuoteRequest $record): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->quoteAction('COTIZADOR_CREATED'),
                'cotizador.model.created',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'cotizador_id' => $record->id,
                    'email' => $record->email,
                    'status' => $record->status,
                ]
            );
        });

        CorporateQuoteRequest::updated(function (CorporateQuoteRequest $record): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->quoteAction('COTIZADOR_UPDATED'),
                'cotizador.model.updated',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'cotizador_id' => $record->id,
                    'email' => $record->email,
                    'status' => $record->status,
                    'changed_fields' => $this->resolveChangedFields($record),
                ]
            );
        });

        CorporateQuoteRequest::deleted(function (CorporateQuoteRequest $record): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->quoteAction('COTIZADOR_DELETED'),
                'cotizador.model.deleted',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'cotizador_id' => $record->id,
                    'email' => $record->email,
                ]
            );
        });

        IndividualQuote::created(function (IndividualQuote $record): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->quoteAction('INDIVIDUAL_QUOTE_CREATED'),
                'individual-quotes.model.created',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'individual_quote_id' => $record->id,
                    'status' => $record->status,
                    'agent_id' => $record->agent_id,
                    'owner_code' => $record->owner_code,
                    'code_agency' => $record->code_agency,
                ]
            );
        });

        IndividualQuote::updated(function (IndividualQuote $record): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->quoteAction('INDIVIDUAL_QUOTE_UPDATED'),
                'individual-quotes.model.updated',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'individual_quote_id' => $record->id,
                    'status' => $record->status,
                    'agent_id' => $record->agent_id,
                    'owner_code' => $record->owner_code,
                    'code_agency' => $record->code_agency,
                    'changed_fields' => $this->resolveChangedFields($record),
                ]
            );
        });

        IndividualQuote::deleted(function (IndividualQuote $record): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->quoteAction('INDIVIDUAL_QUOTE_DELETED'),
                'individual-quotes.model.deleted',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'individual_quote_id' => $record->id,
                    'status' => $record->status,
                    'agent_id' => $record->agent_id,
                ]
            );
        });

        CorporateQuote::created(function (CorporateQuote $record): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->quoteAction('CORPORATE_QUOTE_CREATED'),
                'corporate-quotes.model.created',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'corporate_quote_id' => $record->id,
                    'status' => $record->status,
                    'agent_id' => $record->agent_id,
                    'owner_code' => $record->owner_code,
                    'code_agency' => $record->code_agency,
                ]
            );
        });

        CorporateQuote::updated(function (CorporateQuote $record): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->quoteAction('CORPORATE_QUOTE_UPDATED'),
                'corporate-quotes.model.updated',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'corporate_quote_id' => $record->id,
                    'status' => $record->status,
                    'agent_id' => $record->agent_id,
                    'owner_code' => $record->owner_code,
                    'code_agency' => $record->code_agency,
                    'changed_fields' => $this->resolveChangedFields($record),
                ]
            );
        });

        CorporateQuote::deleted(function (CorporateQuote $record): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->quoteAction('CORPORATE_QUOTE_DELETED'),
                'corporate-quotes.model.deleted',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'corporate_quote_id' => $record->id,
                    'status' => $record->status,
                    'agent_id' => $record->agent_id,
                ]
            );
        });

        DressTylorQuote::created(function (DressTylorQuote $record): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->quoteAction('DRESS_TYLOR_QUOTE_CREATED'),
                'dress-tylor-quotes.model.created',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'dress_tylor_quote_id' => $record->id,
                    'status' => $record->status,
                    'user_id' => $record->user_id,
                ]
            );
        });

        DressTylorQuote::updated(function (DressTylorQuote $record): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->quoteAction('DRESS_TYLOR_QUOTE_UPDATED'),
                'dress-tylor-quotes.model.updated',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'dress_tylor_quote_id' => $record->id,
                    'status' => $record->status,
                    'user_id' => $record->user_id,
                    'changed_fields' => $this->resolveChangedFields($record),
                ]
            );
        });

        DressTylorQuote::deleted(function (DressTylorQuote $record): void {
            if ($this->shouldSkipModelAudit()) {
                return;
            }

            SecurityAudit::log(
                $this->quoteAction('DRESS_TYLOR_QUOTE_DELETED'),
                'dress-tylor-quotes.model.deleted',
                [
                    'panel' => $this->resolvePanelFromPath(),
                    'dress_tylor_quote_id' => $record->id,
                    'status' => $record->status,
                    'user_id' => $record->user_id,
                ]
            );
        });
    }

    private function travelAction(string $suffix): string
    {
        return $this->panelAwareAuditAction($suffix, ['BUSINESS', 'MARKETING']);
    }

    private function quoteAction(string $suffix): string
    {
        return $this->panelAwareAuditAction($suffix, [
            'BUSINESS',
            'MARKETING',
            'AGENTS',
            'GENERAL',
            'MASTER',
            'ADMINISTRATION',
            'ADMIN',
            'OPERATIONS',
            'TELEMEDICINA',
        ]);
    }

    /**
     * @param  list<string>  $allowedPanels
     */
    private function panelAwareAuditAction(string $suffix, array $allowedPanels): string
    {
        $panel = strtoupper($this->resolvePanelFromPath());

        if (! in_array($panel, $allowedPanels, true)) {
            $panel = 'SYSTEM';
        }

        return 'AUDIT_'.$panel.'_'.$suffix;
    }

    private function resolvePanelFromPath(): string
    {
        $path = request()->path();
        if (! is_string($path) || $path === '') {
            return 'unknown';
        }

        return strtolower((string) explode('/', trim($path, '/'))[0]);
    }

    private function shouldSkipModelAudit(): bool
    {
        if (app()->runningInConsole()) {
            return true;
        }

        return ! app()->bound('request');
    }

    /**
     * @return array<string, array{old:mixed,new:mixed}>
     */
    private function resolveChangedFields(Model $model): array
    {
        $changes = [];

        foreach ($model->getChanges() as $field => $newValue) {
            if ($field === 'updated_at') {
                continue;
            }

            $changes[(string) $field] = [
                'old' => $model->getOriginal((string) $field),
                'new' => $newValue,
            ];
        }

        return $changes;
    }
}
