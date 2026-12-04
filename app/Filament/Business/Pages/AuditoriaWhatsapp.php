<?php

declare(strict_types=1);

namespace App\Filament\Business\Pages;

use UnitEnum;
use App\Support\Filament\BusinessPanelNavigationGroups;
use App\Models\CrmAuditEvent;
use App\Models\CrmHandoffEnvelope;
use App\Models\User;
use App\Support\CrmInbox\Audit\CrmAuditCase;
use App\Support\CrmInbox\Audit\CrmAuditDocuments;
use App\Support\CrmInbox\Audit\CrmAuditExport;
use App\Support\CrmInbox\Audit\CrmAuditReconciler;
use App\Support\CrmInbox\Audit\CrmAuditSealer;
use App\Support\CrmInbox\Audit\CrmAuditStats;
use App\Support\CrmInbox\Audit\CrmAuditTrail;
use App\Support\CrmInbox\CrmInboxAreas;
use App\Support\CrmInbox\CrmInboxCase;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use App\Support\Filament\UserNavigationAccess;
use App\Support\SecurityAudit;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Auditoría de Atención WhatsApp (Negocios): expediente de cada conversación (quién la tomó, a qué
 * hora, qué se habló, cuándo terminó) y estadísticas por analista frente a sus pares, todo desde la
 * bitácora sellada. Solo lee.
 *
 * Acceso: permiso «Auditar Atención WhatsApp» (o SUPERADMIN). Quien audita nunca ve su propia
 * auditoría: no aparece en la lista de analistas ni puede abrir casos en los que participó.
 */
class AuditoriaWhatsapp extends Page
{
    protected static ?string $navigationLabel = 'Auditoría WhatsApp';

    protected static ?string $title = 'Auditoría WhatsApp';

    protected static ?string $slug = 'auditoria-whatsapp';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static string|UnitEnum|null $navigationGroup = BusinessPanelNavigationGroups::ARM_CRM;

    protected static ?int $navigationSort = 4;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected string $view = 'filament.crm.pages.auditoria-whatsapp';

    /**
     * @var array<string, string>
     */
    public const PRESETS = [
        'hoy' => 'Hoy',
        '7d' => '7 días',
        '30d' => '30 días',
        'mes' => 'Este mes',
        'mes_anterior' => 'Mes anterior',
    ];

    #[Url(as: 'desde')]
    public string $from = '';

    #[Url(as: 'hasta')]
    public string $to = '';

    #[Url(as: 'analista')]
    public ?int $analyst = null;

    #[Url(as: 'caso')]
    public ?string $caseId = null;

    public string $search = '';

    public string $verifyCode = '';

    public bool $verifyOpen = false;

    /**
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $verifyResult = null;

    public int $caseLimit = 30;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return false;
        }

        if (UserNavigationAccess::isSuperAdmin($user)) {
            return true;
        }

        try {
            return UserNavigationAccess::canPerformModuleAction($user, 'NEGOCIOS', BusinessFilamentActionPermissionRegistry::AUDIT_WHATSAPP_INBOX);
        } catch (Throwable) {
            return false;
        }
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
            $this->preset('7d');
        }

        $this->normalizeRange();

        if ($this->analyst !== null && $this->analyst === $this->viewerId()) {
            $this->analyst = null;
        }

        try {
            CrmAuditReconciler::runThrottled();
        } catch (Throwable $exception) {
            report($exception);
        }

        if ($this->caseId !== null && ! $this->canOpen($this->caseId)) {
            $this->caseId = null;
        }
    }

    public function preset(string $preset): void
    {
        $today = Carbon::now(CrmAuditCase::TIMEZONE);

        [$from, $to] = match ($preset) {
            'hoy' => [$today->copy(), $today->copy()],
            '30d' => [$today->copy()->subDays(29), $today->copy()],
            'mes' => [$today->copy()->startOfMonth(), $today->copy()],
            'mes_anterior' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()],
            default => [$today->copy()->subDays(6), $today->copy()],
        };

        $this->from = $from->format('Y-m-d');
        $this->to = $to->format('Y-m-d');
        $this->caseLimit = 30;
    }

    public function updatedFrom(): void
    {
        $this->normalizeRange();
    }

    public function updatedTo(): void
    {
        $this->normalizeRange();
    }

    public function selectAnalyst(?int $userId): void
    {
        $this->analyst = $userId !== null && $userId !== $this->viewerId() ? $userId : null;
        $this->caseLimit = 30;
    }

    public function openCase(string $handoffId): void
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,32}$/', $handoffId) || ! $this->canOpen($handoffId)) {
            Notification::make()->title('No puede abrir este expediente')->body('El caso no es de Negocios o usted participó en él: nadie audita su propio trabajo.')->warning()->send();

            return;
        }

        $this->caseId = $handoffId;

        SecurityAudit::log('AUDIT_CRM_CASE_VIEWED', 'business.auditoria-whatsapp.case', ['handoff_id' => $handoffId]);
    }

    public function closeCase(): void
    {
        $this->caseId = null;
    }

    public function showMore(): void
    {
        $this->caseLimit = min(500, $this->caseLimit + 30);
    }

    public function openVerify(): void
    {
        $this->verifyOpen = true;
        $this->verifyResult = null;
    }

    public function closeVerify(): void
    {
        $this->verifyOpen = false;
        $this->verifyResult = null;
        $this->verifyCode = '';
    }

    public function verifyDocument(): void
    {
        $code = strtoupper(trim($this->verifyCode));

        if (! preg_match('/^AW-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $code)) {
            $this->verifyResult = ['found' => false, 'message' => 'Escriba el código tal como aparece en el documento: AW-XXXX-XXXX.'];

            return;
        }

        $result = CrmAuditDocuments::verify($code, fn (array $scope): ?string => $this->recompute($scope));
        $document = $result['document'] ?? null;

        $this->verifyResult = [
            'found' => $result['found'],
            'message' => $result['message'] ?? null,
            'matches' => $result['matches'] ?? null,
            'chain_ok' => $result['chain_ok'] ?? null,
            'code' => $document?->code,
            'subject' => $document?->subject,
            'kind' => $document?->kind,
            'format' => $document?->format,
            'issued_by' => $document?->issued_by_name,
            'issued_at' => $document?->issued_at?->timezone(CrmAuditCase::TIMEZONE)->format('d/m/Y h:i a'),
            'file_hash' => $document?->file_hash,
        ];

        SecurityAudit::log('AUDIT_CRM_DOCUMENT_VERIFIED', 'business.auditoria-whatsapp.verify', ['code' => $code, 'found' => $result['found'], 'matches' => $result['matches'] ?? null]);
    }

    public function verifyChain(): void
    {
        try {
            CrmAuditSealer::seal();
            $result = CrmAuditSealer::verify();
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->title('No se pudo verificar')->body('Intente de nuevo en unos segundos.')->danger()->send();

            return;
        }

        SecurityAudit::log('AUDIT_CRM_CHAIN_VERIFIED', 'business.auditoria-whatsapp.verify-chain', ['ok' => $result['ok'], 'checked' => $result['checked'], 'problems' => count($result['problems'])]);

        $result['ok']
            ? Notification::make()->title('Bitácora íntegra')->body($result['checked'].' registros verificados, ninguno alterado ni borrado.')->success()->send()
            : Notification::make()->title('La bitácora tiene registros alterados o borrados')->body($result['problems'][0]['reason'] ?? '')->danger()->persistent()->send();
    }

    public function exportCasePdf(): ?StreamedResponse
    {
        if ($this->caseId === null || ! $this->canOpen($this->caseId)) {
            return null;
        }

        try {
            CrmAuditSealer::seal();
            $case = CrmAuditCase::build($this->caseId);

            if ($case === null) {
                return null;
            }

            $user = $this->viewer();
            $document = CrmAuditDocuments::issue(
                CrmAuditDocuments::KIND_CASE,
                'pdf',
                'Expediente del caso '.$this->caseId.' · '.$case['client']['name'],
                ['handoff_id' => $this->caseId, 'seq_to' => $case['head']['seq_to']],
                CrmAuditDocuments::caseContentHash($this->caseId, (int) $case['head']['seq_to']),
                $user,
            );
            $bytes = CrmAuditExport::casePdf($case, $document);
            CrmAuditDocuments::attachFile($document, $bytes);

            SecurityAudit::log('AUDIT_CRM_CASE_EXPORTED', 'business.auditoria-whatsapp.case-pdf', ['handoff_id' => $this->caseId, 'code' => $document->code]);

            return response()->streamDownload(fn () => print ($bytes), 'expediente-whatsapp-'.$this->caseId.'-'.$document->code.'.pdf', ['Content-Type' => 'application/pdf']);
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->title('No se pudo generar el expediente')->body('Intente de nuevo en unos segundos.')->danger()->send();

            return null;
        }
    }

    public function exportAnalystPdf(): ?StreamedResponse
    {
        if ($this->analyst === null || $this->analyst === $this->viewerId()) {
            return null;
        }

        try {
            CrmAuditSealer::seal();
            $report = $this->report(fresh: true);
            $analyst = $report['analysts'][$this->analyst] ?? null;

            if ($analyst === null) {
                Notification::make()->title('Sin actividad')->body('Este analista no tiene actividad en el periodo.')->warning()->send();

                return null;
            }

            $cases = array_values($report['cases'][$this->analyst] ?? []);
            $scope = ['analyst' => $this->analyst, 'from' => $this->from, 'to' => $this->to];
            $document = CrmAuditDocuments::issue(
                CrmAuditDocuments::KIND_ANALYST,
                'pdf',
                'Auditoría de '.$analyst['name'].' · '.CrmAuditExport::period($report),
                $scope,
                CrmAuditDocuments::reportContentHash(self::analystNumbers($analyst, $cases)),
                $this->viewer(),
            );
            $bytes = CrmAuditExport::analystPdf($report, $analyst, $cases, $document);
            CrmAuditDocuments::attachFile($document, $bytes);

            SecurityAudit::log('AUDIT_CRM_ANALYST_EXPORTED', 'business.auditoria-whatsapp.analyst-pdf', [...$scope, 'code' => $document->code]);

            return response()->streamDownload(fn () => print ($bytes), 'auditoria-whatsapp-'.str($analyst['name'])->slug().'-'.$document->code.'.pdf', ['Content-Type' => 'application/pdf']);
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->title('No se pudo generar el reporte')->body('Intente de nuevo en unos segundos.')->danger()->send();

            return null;
        }
    }

    public function exportXlsx(): ?StreamedResponse
    {
        try {
            CrmAuditSealer::seal();
            $full = $this->fullReport(fresh: true);
            $report = $this->withoutViewer($full);
            $scope = ['from' => $this->from, 'to' => $this->to];
            $document = CrmAuditDocuments::issue(
                CrmAuditDocuments::KIND_PERIOD,
                'xlsx',
                'Auditoría WhatsApp Negocios · '.CrmAuditExport::period($report),
                $scope,
                CrmAuditDocuments::reportContentHash(self::periodNumbers($full)),
                $this->viewer(),
            );
            $bytes = CrmAuditExport::periodXlsx($report, $document, $this->viewerId());
            CrmAuditDocuments::attachFile($document, $bytes);

            SecurityAudit::log('AUDIT_CRM_PERIOD_EXPORTED', 'business.auditoria-whatsapp.xlsx', [...$scope, 'code' => $document->code]);

            return response()->streamDownload(fn () => print ($bytes), 'auditoria-whatsapp-'.$this->from.'-'.$this->to.'-'.$document->code.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->title('No se pudo generar el Excel')->body('Intente de nuevo en unos segundos.')->danger()->send();

            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $report = $this->report();
        $viewer = $this->viewerId();
        $selected = $this->analyst !== null ? ($report['analysts'][$this->analyst] ?? null) : null;
        $case = null;

        if ($this->caseId !== null) {
            try {
                $case = CrmAuditCase::build($this->caseId);
            } catch (Throwable $exception) {
                report($exception);
                $case = null;
            }
        }

        return [
            'report' => $report,
            'presets' => self::PRESETS,
            'selected' => $selected,
            'comparison' => $selected !== null ? CrmAuditExport::comparison($selected, $report['team'], $report['averages']) : [],
            'selectedCases' => $selected !== null ? array_values($report['cases'][$this->analyst] ?? []) : [],
            'cases' => $this->caseList($report, $viewer),
            'case' => $case,
            'chain' => CrmAuditSealer::lastVerification(),
            'unsealed' => CrmAuditTrail::ready() ? CrmAuditEvent::query()->whereNull('seal_seq')->count() : 0,
            'liveSince' => CrmAuditTrail::ready() ? CrmAuditEvent::query()->where('source', CrmAuditTrail::SOURCE_LIVE)->min('occurred_at') : null,
            'period' => CrmAuditExport::period($report),
            'ready' => CrmAuditTrail::ready(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function report(bool $fresh = false): array
    {
        return $this->withoutViewer($this->fullReport($fresh));
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function withoutViewer(array $report): array
    {
        $viewer = $this->viewerId();

        if ($viewer !== null) {
            unset($report['analysts'][$viewer], $report['cases'][$viewer]);
        }

        return $report;
    }

    /**
     * Estadísticas del periodo con todos los analistas (para la huella de los documentos).
     *
     * @return array<string, mixed>
     */
    private function fullReport(bool $fresh = false): array
    {
        [$from, $to] = $this->range();
        $key = 'crm-audit:stats:'.$from->getTimestamp().':'.$to->getTimestamp();

        if (! CrmAuditTrail::ready()) {
            return ['from' => $from->getTimestamp(), 'to' => $to->getTimestamp(), 'late_minutes' => 0, 'analysts' => [], 'team' => [], 'averages' => [], 'cases' => [], 'case_count' => 0];
        }

        $compute = fn (): array => CrmAuditStats::build($from, $to);

        try {
            $report = $fresh ? $compute() : Cache::remember($key, 60, $compute);
        } catch (Throwable) {
            $report = $compute();
        }

        return $report;
    }

    /**
     * Casos del periodo (o de la búsqueda) que quien audita puede abrir.
     *
     * @param  array<string, mixed>  $report
     * @return array{rows: list<array<string, mixed>>, more: bool}
     */
    private function caseList(array $report, ?int $viewer): array
    {
        if (! CrmAuditTrail::ready()) {
            return ['rows' => [], 'more' => false];
        }

        [$from, $to] = $this->range();
        $term = trim($this->search);
        $digits = preg_replace('/\D+/', '', $term) ?? '';

        $query = CrmAuditStats::scope()
            ->select(['id', 'handoff_id', 'phone', 'area', 'accepted_at', 'taken_at', 'taken_by', 'finished_at', 'released_at', 'closed_at', 'outcome', DB::raw(self::payloadName().' as p_name')]);

        if ($term !== '') {
            $query->where(function ($inner) use ($term, $digits): void {
                $inner->where('handoff_id', $term);

                if (strlen($digits) >= 4) {
                    $inner->orWhere('phone', 'like', '%'.$digits.'%');
                }

                if (mb_strlen($term) >= 3 && $digits === '') {
                    $inner->orWhereRaw(self::payloadName().' like ?', ['%'.$term.'%']);
                }
            });
        } else {
            $query->whereIn('handoff_id', CrmAuditEvent::query()
                ->select('handoff_id')
                ->whereBetween('occurred_at', [CrmAuditTrail::stamp($from), CrmAuditTrail::stamp($to)]));
        }

        if ($this->analyst !== null && $term === '') {
            $query->whereIn('handoff_id', array_keys($report['cases'][$this->analyst] ?? []) ?: ['__none__']);
        }

        if ($viewer !== null) {
            $query->where(fn ($inner) => $inner->whereNull('taken_by')->orWhere('taken_by', '!=', $viewer))
                ->whereNotIn('handoff_id', $this->participatedIds($viewer));
        }

        $rows = $query->orderByDesc('accepted_at')->orderByDesc('id')->limit($this->caseLimit + 1)->get();
        $names = User::query()->whereIn('id', $rows->pluck('taken_by')->filter()->unique())->pluck('name', 'id');

        $list = $rows->take($this->caseLimit)->map(fn (CrmHandoffEnvelope $envelope): array => [
            'handoff_id' => (string) $envelope->handoff_id,
            'client' => ($name = trim((string) $envelope->getAttribute('p_name'))) !== '' && $name !== 'null' ? $name : 'Sin nombre',
            'phone' => CrmInboxCase::phoneLabel((string) $envelope->phone),
            'area' => CrmInboxAreas::label($envelope->area),
            'arrived' => $envelope->accepted_at !== null ? CrmAuditCase::when($envelope->accepted_at->getTimestamp()) : '—',
            'holder' => $envelope->taken_by !== null ? (string) ($names[$envelope->taken_by] ?? 'Usuario #'.$envelope->taken_by) : '—',
            'status' => match (true) {
                $envelope->finished_at !== null => 'Finalizado',
                $envelope->released_at !== null => 'Devuelto al bot',
                $envelope->closed_at !== null => 'Cerrado sin atender',
                $envelope->taken_at !== null => 'En atención',
                default => 'Esperando',
            },
        ])->values()->all();

        return ['rows' => $list, 'more' => $rows->count() > $this->caseLimit];
    }

    /**
     * Casos en los que participó quien audita (los tomó, se los traspasaron o los traspasó).
     *
     * @return \Illuminate\Database\Query\Builder
     */
    private function participatedIds(int $viewer)
    {
        return DB::table('crm_audit_events')
            ->select('handoff_id')
            ->whereIn('event', [CrmAuditTrail::TAKEN, CrmAuditTrail::RELAYED, CrmAuditTrail::FINISHED, CrmAuditTrail::RELEASED])
            ->where(function ($query) use ($viewer): void {
                $query->where('actor_id', $viewer)
                    ->orWhere('data', 'like', '%"to_id":'.$viewer.',%')
                    ->orWhere('data', 'like', '%"to_id":'.$viewer.'}%')
                    ->orWhere('data', 'like', '%"from_id":'.$viewer.',%');
            });
    }

    private function canOpen(string $handoffId): bool
    {
        if (! CrmAuditTrail::ready()) {
            return false;
        }

        $inScope = CrmAuditStats::scope()->where('handoff_id', $handoffId)->exists();

        if (! $inScope) {
            $areas = CrmInboxAreas::forPanel(CrmAuditStats::PANEL);
            $arrival = CrmAuditEvent::query()->where('handoff_id', $handoffId)->where('event', CrmAuditTrail::ARRIVED)->first();
            $area = $arrival?->payload()['area'] ?? null;
            $inScope = $arrival !== null && ! CrmHandoffEnvelope::query()->where('handoff_id', $handoffId)->exists() && ($area === null || in_array($area, $areas, true));
        }

        if (! $inScope) {
            return false;
        }

        $viewer = $this->viewerId();

        if ($viewer === null) {
            return true;
        }

        if (CrmHandoffEnvelope::query()->where('handoff_id', $handoffId)->where('taken_by', $viewer)->exists()) {
            return false;
        }

        return ! $this->participatedIds($viewer)->where('handoff_id', $handoffId)->exists();
    }

    /**
     * Vuelve a calcular la huella de un documento emitido con su mismo alcance.
     *
     * @param  array<string, mixed>  $scope
     */
    private function recompute(array $scope): ?string
    {
        if (isset($scope['handoff_id'], $scope['seq_to'])) {
            return CrmAuditDocuments::caseContentHash((string) $scope['handoff_id'], (int) $scope['seq_to']);
        }

        if (! isset($scope['from'], $scope['to']) || ! $this->validDate((string) $scope['from']) || ! $this->validDate((string) $scope['to'])) {
            return null;
        }

        $from = Carbon::createFromFormat('Y-m-d', (string) $scope['from'], CrmAuditCase::TIMEZONE)->startOfDay();
        $to = Carbon::createFromFormat('Y-m-d', (string) $scope['to'], CrmAuditCase::TIMEZONE)->endOfDay();
        $report = CrmAuditStats::build($from, $to);

        if (isset($scope['analyst'])) {
            $analyst = $report['analysts'][(int) $scope['analyst']] ?? null;

            return $analyst !== null ? CrmAuditDocuments::reportContentHash(self::analystNumbers($analyst, array_values($report['cases'][(int) $scope['analyst']] ?? []))) : null;
        }

        return CrmAuditDocuments::reportContentHash(self::periodNumbers($report));
    }

    /**
     * Lo que se firma de un reporte de analista: sus números y los casos con sus fechas.
     *
     * @param  array<string, mixed>  $analyst
     * @param  list<array<string, mixed>>  $cases
     * @return array<string, mixed>
     */
    public static function analystNumbers(array $analyst, array $cases): array
    {
        return [
            'analyst' => array_diff_key($analyst, ['name' => true]),
            'cases' => array_map(fn (array $case): array => [$case['handoff_id'], $case['from'], $case['to'], $case['outcome'], $case['customer_messages'], $case['human_messages']], $cases),
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public static function periodNumbers(array $report): array
    {
        return [
            'from' => $report['from'],
            'to' => $report['to'],
            'analysts' => array_map(fn (array $analyst): array => array_diff_key($analyst, ['name' => true]), $report['analysts']),
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function range(): array
    {
        $from = Carbon::createFromFormat('Y-m-d', $this->from, CrmAuditCase::TIMEZONE)->startOfDay();
        $to = Carbon::createFromFormat('Y-m-d', $this->to, CrmAuditCase::TIMEZONE)->endOfDay();

        return [$from->timezone((string) config('app.timezone')), $to->timezone((string) config('app.timezone'))];
    }

    private function normalizeRange(): void
    {
        if (! $this->validDate($this->from) || ! $this->validDate($this->to)) {
            $this->preset('7d');

            return;
        }

        $from = Carbon::createFromFormat('Y-m-d', $this->from, CrmAuditCase::TIMEZONE);
        $to = Carbon::createFromFormat('Y-m-d', $this->to, CrmAuditCase::TIMEZONE);
        $today = Carbon::now(CrmAuditCase::TIMEZONE);

        if ($to->greaterThan($today)) {
            $to = $today->copy();
        }

        if ($from->greaterThan($to)) {
            $from = $to->copy();
        }

        if ($from->diffInDays($to) > CrmAuditStats::MAX_DAYS - 1) {
            $from = $to->copy()->subDays(CrmAuditStats::MAX_DAYS - 1);
            Notification::make()->title('Periodo ajustado')->body('El máximo es de '.CrmAuditStats::MAX_DAYS.' días por consulta.')->warning()->send();
        }

        $this->from = $from->format('Y-m-d');
        $this->to = $to->format('Y-m-d');
        $this->caseLimit = 30;
    }

    private function validDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year) && $year >= 2024;
    }

    private function viewerId(): ?int
    {
        $id = Auth::id();

        return $id !== null ? (int) $id : null;
    }

    private function viewer(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User && static::canAccess(), 403);

        return $user;
    }

    private static function payloadName(): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "json_extract(payload, '$.name')"
            : "JSON_UNQUOTE(JSON_EXTRACT(payload, '$.name'))";
    }
}
