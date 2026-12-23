<?php

declare(strict_types=1);

namespace App\Filament\Business\Pages;

use App\Models\User;
use App\Support\CrmInbox\Audit\CrmAnalystPerformance;
use App\Support\CrmInbox\Audit\CrmAuditCase;
use App\Support\CrmInbox\Audit\CrmAuditReconciler;
use App\Support\CrmInbox\Audit\CrmGestionExport;
use App\Support\Filament\BusinessPanelNavigationGroups;
use App\Support\SecurityAudit;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use UnitEnum;

/**
 * Gestión de analistas de Atención WhatsApp (todas las bandejas): casos atendidos, derivados,
 * traspasados, finalizados, reacción a los avisos, tiempos y horas por estado, más la línea de
 * tiempo de cada analista. Sale de la bitácora sellada y del historial de estados. Solo lee.
 *
 * Acceso: el mismo de Auditoría WhatsApp (permiso «Auditar Atención WhatsApp» o SUPERADMIN).
 * Quien audita no se ve a sí mismo.
 */
class GestionAnalistasWhatsapp extends Page
{
    protected static ?string $navigationLabel = 'Gestión de analistas';

    protected static ?string $title = 'Gestión de analistas';

    protected static ?string $slug = 'gestion-analistas-whatsapp';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar-square';

    protected static string|UnitEnum|null $navigationGroup = BusinessPanelNavigationGroups::ARM_CRM;

    protected static ?int $navigationSort = 5;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected string $view = 'filament.crm.pages.gestion-analistas-whatsapp';

    #[Url(as: 'desde')]
    public string $from = '';

    #[Url(as: 'hasta')]
    public string $to = '';

    #[Url(as: 'bandeja')]
    public string $inbox = '';

    #[Url(as: 'analista')]
    public ?int $analyst = null;

    public int $timelineLimit = 150;

    public static function canAccess(): bool
    {
        return AuditoriaWhatsapp::canAccess();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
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
        if (! $this->validDate($this->from) || ! $this->validDate($this->to)) {
            $this->preset('hoy');
        }

        $this->normalize();

        try {
            CrmAuditReconciler::runThrottled();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function preset(string $preset): void
    {
        $today = Carbon::now(CrmAuditCase::TIMEZONE);

        [$from, $to] = match ($preset) {
            'hoy' => [$today->copy(), $today->copy()],
            'ayer' => [$today->copy()->subDay(), $today->copy()->subDay()],
            '30d' => [$today->copy()->subDays(29), $today->copy()],
            'mes' => [$today->copy()->startOfMonth(), $today->copy()],
            'mes_anterior' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()],
            default => [$today->copy()->subDays(6), $today->copy()],
        };

        $this->from = $from->format('Y-m-d');
        $this->to = $to->format('Y-m-d');
        $this->timelineLimit = 150;
    }

    public function updatedFrom(): void
    {
        $this->normalize();
    }

    public function updatedTo(): void
    {
        $this->normalize();
    }

    public function updatedInbox(): void
    {
        if (! isset(CrmAnalystPerformance::INBOXES[$this->inbox])) {
            $this->inbox = '';
        }
    }

    public function selectAnalyst(?int $userId): void
    {
        $this->analyst = $userId !== null && $userId !== $this->viewerId() ? $userId : null;
        $this->timelineLimit = 150;
    }

    public function moreTimeline(): void
    {
        $this->timelineLimit = min(2000, $this->timelineLimit + 300);
    }

    public function exportXlsx(): ?StreamedResponse
    {
        try {
            $report = $this->report();
            $bytes = CrmGestionExport::xlsx($report, $this->periodLabel(), CrmAnalystPerformance::INBOXES[$this->inbox] ?? 'Todas las bandejas');

            SecurityAudit::log('AUDIT_CRM_PERFORMANCE_EXPORTED', 'business.gestion-analistas-whatsapp.xlsx', ['from' => $this->from, 'to' => $this->to, 'inbox' => $this->inbox]);

            return response()->streamDownload(fn () => print ($bytes), 'gestion-analistas-'.$this->from.'-'.$this->to.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->title('No se pudo generar el Excel')->body('Intente de nuevo en unos segundos.')->danger()->send();

            return null;
        }
    }

    public function exportAnalystPdf(): ?StreamedResponse
    {
        if ($this->analyst === null || $this->analyst === $this->viewerId()) {
            return null;
        }

        try {
            $report = $this->report();
            $analyst = $report['analysts'][$this->analyst] ?? null;

            if ($analyst === null) {
                Notification::make()->title('Sin actividad')->body('Este analista no tiene actividad en el periodo.')->warning()->send();

                return null;
            }

            [$from, $to] = $this->range();
            $timeline = CrmAnalystPerformance::timeline($this->analyst, $from, $to, 1000);
            $bytes = CrmGestionExport::analystPdf($analyst, $report['team'], $timeline, $this->periodLabel(), CrmAnalystPerformance::INBOXES[$this->inbox] ?? 'Todas las bandejas', (string) Auth::user()?->name);

            SecurityAudit::log('AUDIT_CRM_PERFORMANCE_ANALYST_EXPORTED', 'business.gestion-analistas-whatsapp.pdf', ['analyst' => $this->analyst, 'from' => $this->from, 'to' => $this->to]);

            return response()->streamDownload(fn () => print ($bytes), 'gestion-'.str($analyst['name'])->slug().'-'.$this->from.'-'.$this->to.'.pdf', ['Content-Type' => 'application/pdf']);
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->title('No se pudo generar el PDF')->body('Intente de nuevo en unos segundos.')->danger()->send();

            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $report = $this->report();
        $selected = $this->analyst !== null ? ($report['analysts'][$this->analyst] ?? null) : null;
        $timeline = ['items' => [], 'more' => false];

        if ($selected !== null) {
            [$from, $to] = $this->range();
            $timeline = CrmAnalystPerformance::timeline($this->analyst, $from, $to, $this->timelineLimit);
        }

        return [
            'report' => $report,
            'selected' => $selected,
            'timeline' => $timeline,
            'inboxes' => CrmAnalystPerformance::INBOXES,
            'period' => $this->periodLabel(),
            'auditUrl' => AuditoriaWhatsapp::getUrl(),
        ];
    }

    public static function duration(?int $seconds): string
    {
        return CrmAuditCase::duration($seconds);
    }

    public static function hours(int $seconds): string
    {
        if ($seconds <= 0) {
            return '—';
        }

        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $hours > 0 ? $hours.' h '.str_pad((string) $minutes, 2, '0', STR_PAD_LEFT).' min' : $minutes.' min';
    }

    /**
     * @return array<string, mixed>
     */
    private function report(): array
    {
        [$from, $to] = $this->range();
        $viewer = $this->viewerId();
        $key = 'crm-gestion:'.md5((string) json_encode([$this->from, $this->to, $this->inbox, $viewer]));
        $ttl = $to->isPast() ? 600 : 60;

        try {
            return Cache::remember($key, $ttl, fn (): array => CrmAnalystPerformance::build($from, $to, $this->inbox, $viewer));
        } catch (Throwable $exception) {
            report($exception);

            return CrmAnalystPerformance::build($from, $to, $this->inbox, $viewer);
        }
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function range(): array
    {
        return [
            Carbon::parse($this->from, CrmAuditCase::TIMEZONE)->startOfDay(),
            Carbon::parse($this->to, CrmAuditCase::TIMEZONE)->endOfDay(),
        ];
    }

    private function periodLabel(): string
    {
        [$from, $to] = $this->range();

        return $from->isSameDay($to) ? $from->format('d/m/Y') : $from->format('d/m/Y').' al '.$to->format('d/m/Y');
    }

    private function normalize(): void
    {
        if (! $this->validDate($this->from) || ! $this->validDate($this->to)) {
            $this->preset('hoy');

            return;
        }

        $from = Carbon::parse($this->from, CrmAuditCase::TIMEZONE);
        $to = Carbon::parse($this->to, CrmAuditCase::TIMEZONE);

        if ($to->lessThan($from)) {
            [$from, $to] = [$to, $from];
        }

        if ($from->diffInDays($to) >= CrmAnalystPerformance::MAX_DAYS) {
            $from = $to->copy()->subDays(CrmAnalystPerformance::MAX_DAYS - 1);
        }

        $this->from = $from->format('Y-m-d');
        $this->to = $to->format('Y-m-d');
    }

    private function validDate(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false;
    }

    private function viewerId(): ?int
    {
        $user = Auth::user();

        return $user instanceof User ? (int) $user->getKey() : null;
    }
}
