<?php

declare(strict_types=1);

namespace App\Filament\Business\Pages;

use UnitEnum;
use App\Support\Filament\BusinessPanelNavigationGroups;
use App\Models\User;
use App\Support\CrmInbox\CrmBotMetrics;
use App\Support\CrmInbox\CrmChannelHealth;
use App\Support\CrmInbox\CrmChannelHeartbeat;
use App\Support\CrmInbox\CrmHandoffForceClose;
use App\Support\CrmInbox\CrmInboxAreas;
use App\Support\CrmInbox\CrmInboxDashboard;
use App\Support\CrmInbox\CrmInboxQueue;
use App\Support\CrmInbox\CrmInboxSupervisor;
use App\Support\CrmInbox\CrmSupervisionExport;
use App\Support\CrmInbox\CrmSupervisionInsights;
use App\Support\CrmInbox\CrmWhatsappLid;
use App\Support\Filament\UserNavigationAccess;
use App\Models\CrmHandoffEnvelope;
use App\Support\SecurityAudit;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Centro de control de Atención WhatsApp: la bandeja (casos, tiempos, analistas), el bot Sol
 * (conversaciones, embudo, derivaciones, errores), hallazgos para decidir y, solo para
 * SUPERADMIN, la salud en vivo de WhatsApp (Evolution), n8n, el bot y la bandeja.
 * Solo lee; los relevos se hacen desde la bandeja. La única escritura es el cierre forzado
 * (SUPERADMIN, pestaña Salud) para conversaciones pegadas cuando falla WhatsApp.
 */
class SupervisionWhatsapp extends Page
{
    protected static ?string $navigationLabel = 'Supervisión WhatsApp';

    protected static ?string $title = 'Supervisión WhatsApp';

    protected static ?string $slug = 'supervision-whatsapp';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static string|UnitEnum|null $navigationGroup = BusinessPanelNavigationGroups::ARM_CRM;

    protected static ?int $navigationSort = 2;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected string $view = 'filament.crm.pages.supervision-whatsapp';

    /**
     * @var array<string, string>
     */
    public const TABS = [
        'resumen' => 'Resumen',
        'bot' => 'Bot Sol',
        'analistas' => 'Analistas',
        'hallazgos' => 'Hallazgos',
        'salud' => 'Salud en vivo',
    ];

    #[Url(as: 'rango')]
    public string $range = 'hoy';

    #[Url(as: 'vista')]
    public string $tab = 'resumen';

    /**
     * Casos marcados para el cierre forzado.
     *
     * @var list<int|string>
     */
    public array $forceIds = [];

    public string $forceReason = '';

    /**
     * Cuántos casos abiertos se listan para el cierre forzado.
     */
    public const FORCE_LIST_LIMIT = 200;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && CrmInboxSupervisor::can($user, static::panelKey());
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    /**
     * La salud técnica (Evolution, n8n, colas) es solo para SUPERADMIN.
     */
    public static function canSeeHealth(): bool
    {
        $user = Auth::user();

        return $user instanceof User && UserNavigationAccess::isSuperAdmin($user);
    }

    /**
     * Se revalida en cada petición de Livewire, no solo al entrar.
     */
    public function boot(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function mount(): void
    {
        $this->range = isset(CrmInboxDashboard::RANGES[$this->range]) ? $this->range : 'hoy';
        $this->tab = $this->allowedTab($this->tab);
    }

    public function setRange(string $range): void
    {
        $this->range = isset(CrmInboxDashboard::RANGES[$range]) ? $range : 'hoy';
    }

    public function setTab(string $tab): void
    {
        $this->tab = $this->allowedTab($tab);
    }

    /**
     * @return array<string, string>
     */
    public static function tabs(): array
    {
        return static::canSeeHealth() ? self::TABS : array_diff_key(self::TABS, ['salud' => true]);
    }

    private function allowedTab(string $tab): string
    {
        return isset(static::tabs()[$tab]) ? $tab : 'resumen';
    }

    /**
     * Cierre forzado de varios casos a la vez (SUPERADMIN). Se revalida todo en el servidor:
     * permiso, razón, tope y que cada caso siga abierto y pertenezca a este panel.
     */
    public function forceCloseSelected(): void
    {
        abort_unless(static::canSeeHealth(), 403);

        $user = Auth::user();
        $panel = static::panelKey();
        $result = app(CrmHandoffForceClose::class)->closeMany(
            array_values($this->forceIds),
            $user instanceof User ? $user : null,
            $this->forceReason,
            CrmInboxAreas::forPanel($panel),
            $panel === 'business',
        );

        if ($result['ok'] !== true) {
            [$title, $body] = match ($result['reason']) {
                'empty' => ['Marca al menos una conversación', 'Elige en la lista las conversaciones que quieres cerrar.'],
                'too_many' => ['Demasiadas conversaciones a la vez', 'Cierra como máximo '.CrmHandoffForceClose::BATCH_MAX.' por vez.'],
                'reason' => ['Escribe la razón del cierre forzado', 'Entre '.CrmHandoffForceClose::REASON_MIN.' y '.CrmHandoffForceClose::REASON_MAX.' caracteres. Queda en la bitácora de auditoría.'],
                default => ['No tienes permiso para el cierre forzado', 'Solo un SUPERADMIN puede hacerlo.'],
            };

            Notification::make()->title($title)->body($body)->danger()->send();

            return;
        }

        $this->forceIds = [];
        $this->forceReason = '';

        $parts = [];

        if ($result['already'] > 0) {
            $parts[] = $result['already'].' ya estaban cerradas o no son de esta bandeja';
        }

        if ($result['bot'] > 0) {
            $parts[] = 'se pidió al bot que vuelva a responder a '.$result['bot'].' cliente(s) que estaban en atención';
        }

        if ($result['failed'] > 0) {
            $parts[] = $result['failed'].' no se pudieron cerrar; inténtalo de nuevo';
        }

        Notification::make()
            ->title($result['closed'] === 1 ? '1 conversación cerrada a la fuerza' : $result['closed'].' conversaciones cerradas a la fuerza')
            ->body('Los clientes no recibieron ningún mensaje.'.($parts !== [] ? ' '.ucfirst(implode('; ', $parts)).'.' : ''))
            ->status($result['failed'] > 0 ? 'warning' : 'success')
            ->send();
    }

    /**
     * Conversaciones abiertas de este panel, las más antiguas primero (suelen ser las pegadas).
     *
     * @return array{rows: list<array{id: int, phone: string, lid: bool, name: string, area: string, taker: string|null, since: int|null, last: int|null}>, total: int}
     */
    private function openCases(): array
    {
        $panel = static::panelKey();
        $query = CrmInboxQueue::queryFor(CrmInboxAreas::forPanel($panel), $panel === 'business');
        $total = (clone $query)->count();
        $envelopes = $query->addSelect('created_at')->orderBy('id')->limit(self::FORCE_LIST_LIMIT)->get();

        $takerIds = $envelopes->pluck('taken_by')->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
        $names = $takerIds !== [] ? User::query()->whereIn('id', $takerIds)->pluck('name', 'id')->all() : [];

        $rows = $envelopes->map(function (CrmHandoffEnvelope $envelope) use ($names): array {
            $payload = is_array($envelope->payload) ? $envelope->payload : [];
            $lead = is_array($payload['lead'] ?? null) ? $payload['lead'] : [];
            $name = '';

            foreach ([$payload['name'] ?? null, $lead['nombre'] ?? null] as $candidate) {
                if (is_string($candidate) && trim($candidate) !== '') {
                    $name = trim($candidate);

                    break;
                }
            }

            return [
                'id' => (int) $envelope->id,
                'phone' => (string) $envelope->phone,
                'lid' => CrmWhatsappLid::is((string) $envelope->phone, $payload),
                'name' => $name,
                'area' => CrmInboxAreas::label($envelope->area),
                'taker' => $envelope->taken_at !== null ? (string) ($names[(int) $envelope->taken_by] ?? 'Analista') : null,
                'since' => $envelope->created_at?->getTimestamp(),
                'last' => $envelope->last_customer_at?->getTimestamp(),
            ];
        })->values()->all();

        return ['rows' => $rows, 'total' => $total];
    }

    public function exportCsv(): ?StreamedResponse
    {
        return $this->export('csv');
    }

    public function exportPdf(): ?StreamedResponse
    {
        return $this->export('pdf');
    }

    private function export(string $format): ?StreamedResponse
    {
        abort_unless(static::canAccess(), 403);

        try {
            $report = $this->report();
            $filename = CrmSupervisionExport::filename(static::panelKey(), $this->range, $format);

            SecurityAudit::log('AUDIT_CRM_SUPERVISION_EXPORTED', static::panelKey().'.supervision-whatsapp.export', [
                'format' => $format,
                'range' => $this->range,
            ]);

            return $format === 'pdf'
                ? response()->streamDownload(fn () => print (CrmSupervisionExport::pdf($report)), $filename, ['Content-Type' => 'application/pdf'])
                : response()->streamDownload(fn () => print (CrmSupervisionExport::csv($report)), $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->title('No se pudo exportar')->body('Intenta de nuevo en unos segundos.')->danger()->send();

            return null;
        }
    }

    /**
     * @return array{panel: string, range: string, range_label: string, data: array<string, mixed>, bot: array<string, mixed>|null, insights: list<array<string, string>>}
     */
    private function report(): array
    {
        $panel = static::panelKey();
        $data = CrmInboxDashboard::build($panel, CrmInboxAreas::forPanel($panel), $panel === 'business', $this->range);
        $bot = CrmBotMetrics::forRange($this->range);

        return [
            'panel' => $panel,
            'range' => $this->range,
            'range_label' => CrmInboxDashboard::RANGES[$this->range] ?? 'Hoy',
            'data' => $data,
            'bot' => $bot,
            'insights' => CrmSupervisionInsights::build($data, $bot),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $report = $this->report();
        $canSeeHealth = static::canSeeHealth();

        return [
            ...$report,
            'ranges' => CrmInboxDashboard::RANGES,
            'tabs' => static::tabs(),
            'canSeeHealth' => $canSeeHealth,
            'health' => $canSeeHealth ? CrmChannelHealth::current() : null,
            'history' => $canSeeHealth ? CrmChannelHeartbeat::history(60) : [],
            'incidents' => $canSeeHealth ? CrmChannelHeartbeat::incidents() : [],
            'uptime' => $canSeeHealth && $this->tab === 'salud' ? CrmChannelHeartbeat::uptime() : [],
            'openCases' => $canSeeHealth && $this->tab === 'salud' ? $this->openCases() : ['rows' => [], 'total' => 0],
            'forceReasonMin' => CrmHandoffForceClose::REASON_MIN,
            'forceReasonMax' => CrmHandoffForceClose::REASON_MAX,
            'forceBatchMax' => CrmHandoffForceClose::BATCH_MAX,
            'inboxUrl' => static::inboxUrl(),
            'libraryUrl' => static::libraryUrl(),
        ];
    }

    public static function panelKey(): string
    {
        return 'business';
    }

    protected static function inboxUrl(): string
    {
        return AtencionWhatsapp::getUrl(panel: static::panelKey());
    }

    protected static function libraryUrl(): string
    {
        return BibliotecaAtencion::getUrl(panel: static::panelKey());
    }
}
