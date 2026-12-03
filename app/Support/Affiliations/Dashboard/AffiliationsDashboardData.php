<?php

declare(strict_types=1);

namespace App\Support\Affiliations\Dashboard;

use App\Support\Metrics\Corporate\CorporateGeography;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Cifras de los dashboards de afiliaciones individuales y corporativas (panel Negocios).
 *
 * La base es la persona afiliada unida a su afiliación ({@see AffiliationsDashboardScope}), sin
 * registros eliminados. Así un mismo conjunto da personas (COUNT) y afiliaciones
 * (COUNT DISTINCT). Cada bloque aplica todos los filtros menos el de su propia dimensión:
 * en «Estatus» se ven todos los estatus aunque se haya elegido uno, y el elegido queda resaltado.
 *
 * - Estado y plan de la persona: según el alcance (individual: el suyo o el del titular;
 *   corporativa: el estado de la empresa y el plan del afiliado).
 * - Periodo: fecha de venta de la afiliación (`affiliations.created_at`), igual que el filtro de la tabla.
 * - Estructura: master (`affiliations.owner_code`) → agencia (`code_agency`) → agente.
 */
final class AffiliationsDashboardData
{
    public const CACHE_SECONDS = 120;

    public const DEFAULT_STATUS = 'ACTIVO';

    /** Valor de `status` en la URL que significa «todos los estatus» (vacío volvería a «Activos»). */
    public const ALL_STATUSES = 'TODOS';

    public const HEAD_OFFICE_CODE = 'TDG-100';

    public const PERIODS = [
        'all' => 'Todo',
        'month' => 'Este mes',
        '30d' => 'Últimos 30 días',
        'year' => 'Este año',
        'last_year' => 'Año anterior',
        'custom' => 'Rango',
    ];

    /**
     * Limpia lo que llega de la URL o del navegador: nada sin validar llega a una consulta.
     *
     * @param  array<string, mixed>  $raw
     * @return array{period: string, from: ?string, to: ?string, status: ?string, plan: ?int, state: ?int, agency: ?string, agent: ?int, master: ?string, company: ?int}
     */
    public static function normalize(array $raw): array
    {
        $period = is_string($raw['period'] ?? null) && array_key_exists($raw['period'], self::PERIODS) ? $raw['period'] : 'all';
        $from = self::date($raw['from'] ?? null);
        $to = self::date($raw['to'] ?? null);

        if ($period !== 'custom') {
            $from = $to = null;
        } elseif ($from !== null && $to !== null && $from > $to) {
            [$from, $to] = [$to, $from];
        }

        return [
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'status' => self::code($raw['status'] ?? null),
            'plan' => self::id($raw['plan'] ?? null),
            'state' => self::id($raw['state'] ?? null),
            'agency' => self::code($raw['agency'] ?? null),
            'agent' => self::id($raw['agent'] ?? null),
            'master' => self::code($raw['master'] ?? null),
            'company' => self::id($raw['company'] ?? null),
        ];
    }

    /**
     * @param  array{period: string, from: ?string, to: ?string, status: ?string, plan: ?int, state: ?int, agency: ?string, agent: ?int, master: ?string, company: ?int}  $filters  ya normalizados
     * @return array<string, mixed>
     */
    public static function data(AffiliationsDashboardScope $scope, array $filters, bool $fresh = false): array
    {
        if (! $scope->hasCompanies) {
            $filters['company'] = null;
        }

        $key = 'business.affiliations-dashboard:v2:'.$scope->key.':'.md5((string) json_encode($filters));

        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, self::CACHE_SECONDS, fn (): array => self::build($scope, $filters));
    }

    /**
     * Rango de fechas de venta de un periodo (null = sin límite).
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    public static function range(array $filters): array
    {
        $now = Carbon::now();

        return match ($filters['period']) {
            'month' => [$now->copy()->startOfMonth(), $now->copy()->endOfDay()],
            '30d' => [$now->copy()->subDays(29)->startOfDay(), $now->copy()->endOfDay()],
            'year' => [$now->copy()->startOfYear(), $now->copy()->endOfDay()],
            'last_year' => [$now->copy()->subYear()->startOfYear(), $now->copy()->subYear()->endOfYear()],
            'custom' => [
                $filters['from'] !== null ? Carbon::parse($filters['from'])->startOfDay() : null,
                $filters['to'] !== null ? Carbon::parse($filters['to'])->endOfDay() : null,
            ],
            default => [null, null],
        };
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'ACTIVO' => 'Activos',
            'PRE-APROBADA' => 'Pre-aprobados',
            'EXCLUIDO' => 'Excluidos',
            'PENDIENTE' => 'Pendientes',
            'INACTIVO' => 'Inactivos',
            '' => 'Sin estatus',
            default => mb_convert_case(mb_strtolower($status), MB_CASE_TITLE),
        };
    }

    public static function statusTone(string $status): string
    {
        return match ($status) {
            'ACTIVO' => 'success',
            'PRE-APROBADA' => 'info',
            'EXCLUIDO' => 'danger',
            'PENDIENTE' => 'warning',
            default => 'gray',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function build(AffiliationsDashboardScope $scope, array $filters): array
    {
        $now = Carbon::now();
        $monthStart = $now->copy()->startOfMonth();
        $lastMonthStart = $now->copy()->subMonthNoOverflow()->startOfMonth();

        $kpi = self::base($scope, $filters, ['status'])
            ->selectRaw("SUM(CASE WHEN p.status = 'ACTIVO' THEN 1 ELSE 0 END) as active_persons")
            ->selectRaw("SUM(CASE WHEN p.status = 'PRE-APROBADA' THEN 1 ELSE 0 END) as pre_persons")
            ->selectRaw("SUM(CASE WHEN p.status = 'EXCLUIDO' THEN 1 ELSE 0 END) as excluded_persons")
            ->selectRaw("COUNT(DISTINCT CASE WHEN a.status = 'ACTIVA' THEN a.id END) as active_affiliations")
            ->selectRaw("SUM(CASE WHEN p.status = 'ACTIVO' AND a.created_at >= ? THEN 1 ELSE 0 END) as new_month", [$monthStart])
            ->selectRaw("SUM(CASE WHEN p.status = 'ACTIVO' AND a.created_at >= ? AND a.created_at < ? THEN 1 ELSE 0 END) as new_last_month", [$lastMonthStart, $monthStart])
            ->first();

        $trendStart = $now->copy()->subMonthsNoOverflow(11)->startOfMonth();
        $trendRows = self::base($scope, $filters, ['period'])
            ->where('a.created_at', '>=', $trendStart)
            ->selectRaw("DATE_FORMAT(a.created_at, '%Y-%m') as ym, COUNT(*) as persons")
            ->groupBy('ym')
            ->pluck('persons', 'ym');

        $trend = [];
        for ($month = $trendStart->copy(); $month->lte($now); $month->addMonthNoOverflow()) {
            $trend[] = ['key' => $month->format('Y-m'), 'label' => ucfirst($month->translatedFormat('M y')), 'value' => (int) ($trendRows[$month->format('Y-m')] ?? 0)];
        }

        $statuses = self::base($scope, $filters, ['status'])
            ->selectRaw("COALESCE(p.status, '') as status_key, COUNT(*) as persons, COUNT(DISTINCT a.id) as affiliations")
            ->groupBy('status_key')
            ->orderByDesc('persons')
            ->get()
            ->map(fn (object $row): array => [
                'key' => (string) $row->status_key,
                'label' => self::statusLabel((string) $row->status_key),
                'tone' => self::statusTone((string) $row->status_key),
                'persons' => (int) $row->persons,
                'affiliations' => (int) $row->affiliations,
            ])
            ->all();

        $planRows = self::base($scope, $filters, ['plan'])
            ->selectRaw($scope->personPlan.' as plan_key, COUNT(*) as persons, COUNT(DISTINCT a.id) as affiliations')
            ->groupBy('plan_key')
            ->orderByDesc('persons')
            ->get();
        $planNames = DB::table('plans')->whereIn('id', $planRows->pluck('plan_key')->filter()->all() ?: [0])->pluck('description', 'id');
        $plans = $planRows->map(fn (object $row): array => [
            'id' => $row->plan_key !== null ? (int) $row->plan_key : null,
            'label' => $row->plan_key !== null ? (string) ($planNames[$row->plan_key] ?? 'Plan #'.$row->plan_key) : 'Sin plan',
            'persons' => (int) $row->persons,
            'affiliations' => (int) $row->affiliations,
        ])->all();

        $stateRows = self::base($scope, $filters, ['state'])
            ->selectRaw($scope->personState.' as state_key, COUNT(*) as persons, COUNT(DISTINCT a.id) as affiliations')
            ->groupBy('state_key')
            ->orderByDesc('persons')
            ->get();
        $stateNames = DB::table('states')->whereIn('id', $stateRows->pluck('state_key')->filter()->all() ?: [0])->pluck('definition', 'id');
        $states = $stateRows->map(fn (object $row): array => [
            'id' => $row->state_key !== null ? (int) $row->state_key : null,
            'label' => $row->state_key !== null ? mb_convert_case(mb_strtolower((string) ($stateNames[$row->state_key] ?? 'Estado #'.$row->state_key)), MB_CASE_TITLE) : CorporateGeography::UNKNOWN,
            'geo_key' => $row->state_key !== null ? CorporateGeography::geoKey((string) ($stateNames[$row->state_key] ?? '')) : null,
            'persons' => (int) $row->persons,
            'affiliations' => (int) $row->affiliations,
        ])->all();

        $agencyRows = self::base($scope, $filters, ['agency'])
            ->selectRaw('a.code_agency as agency_key, COUNT(*) as persons, COUNT(DISTINCT a.id) as affiliations')
            ->groupBy('agency_key')
            ->orderByDesc('persons')
            ->get();
        $agencyInfo = DB::table('agencies')
            ->whereIn('code', $agencyRows->pluck('agency_key')->filter()->all() ?: [''])
            ->get(['code', 'name_corporative', 'agency_type_id', 'owner_code'])
            ->keyBy('code');
        $agencies = $agencyRows->map(fn (object $row): array => [
            'code' => (string) $row->agency_key,
            'label' => self::agencyName((string) $row->agency_key, $agencyInfo->get($row->agency_key)),
            'type' => self::agencyType((string) $row->agency_key, $agencyInfo->get($row->agency_key)),
            'persons' => (int) $row->persons,
            'affiliations' => (int) $row->affiliations,
        ])->all();

        $agentRows = self::base($scope, $filters, ['agent'])
            ->selectRaw('a.agent_id as agent_key, MAX(a.code_agency) as agency_code, COUNT(*) as persons, COUNT(DISTINCT a.id) as affiliations')
            ->groupBy('agent_key')
            ->orderByDesc('persons')
            ->get();
        $agentNames = DB::table('agents')->whereIn('id', $agentRows->pluck('agent_key')->filter()->all() ?: [0])->pluck('name', 'id');
        $agents = $agentRows->map(fn (object $row): array => [
            'id' => filled($row->agent_key) ? (int) $row->agent_key : null,
            'label' => filled($row->agent_key) ? (string) ($agentNames[$row->agent_key] ?? 'Agente #'.$row->agent_key) : 'Sin agente (venta de la agencia)',
            'agency' => (string) $row->agency_code,
            'persons' => (int) $row->persons,
            'affiliations' => (int) $row->affiliations,
        ])->all();

        $structure = self::structure($scope, $filters);
        $companies = $scope->hasCompanies ? self::companies($scope, $filters) : [];

        return [
            'built_at' => $now->toIso8601String(),
            'kpi' => [
                'active_persons' => (int) ($kpi->active_persons ?? 0),
                'pre_persons' => (int) ($kpi->pre_persons ?? 0),
                'excluded_persons' => (int) ($kpi->excluded_persons ?? 0),
                'active_affiliations' => (int) ($kpi->active_affiliations ?? 0),
                'new_month' => (int) ($kpi->new_month ?? 0),
                'new_last_month' => (int) ($kpi->new_last_month ?? 0),
            ],
            'trend' => $trend,
            'statuses' => $statuses,
            'plans' => $plans,
            'states' => $states,
            'agencies' => $agencies,
            'agents' => $agents,
            'structure' => $structure,
            'companies' => $companies,
            'totals' => [
                'persons' => array_sum(array_column($plans, 'persons')),
                'affiliations' => (int) self::base($scope, $filters)->selectRaw('COUNT(DISTINCT a.id) as total')->value('total'),
            ],
        ];
    }

    /**
     * Empresas (afiliaciones corporativas) con sus afiliados.
     *
     * @return list<array{id: int, label: string, code: string, status: string, persons: int}>
     */
    private static function companies(AffiliationsDashboardScope $scope, array $filters): array
    {
        return self::base($scope, $filters, ['company'])
            ->selectRaw('a.id as company_key, MAX(a.name_corporate) as company_name, MAX(a.code) as company_code, MAX(a.status) as company_status, COUNT(*) as persons')
            ->groupBy('company_key')
            ->orderByDesc('persons')
            ->get()
            ->map(fn (object $row): array => [
                'id' => (int) $row->company_key,
                'label' => filled($row->company_name) ? (string) $row->company_name : 'Empresa #'.$row->company_key,
                'code' => (string) $row->company_code,
                'status' => (string) $row->company_status,
                'persons' => (int) $row->persons,
            ])
            ->all();
    }

    /**
     * Árbol master → agencias → agentes. La venta propia de una master (agencia = master) queda
     * como «Venta directa» dentro de la master.
     *
     * @return list<array<string, mixed>>
     */
    private static function structure(AffiliationsDashboardScope $scope, array $filters): array
    {
        $rows = self::base($scope, $filters, ['agency', 'agent', 'master'])
            ->selectRaw("COALESCE(NULLIF(a.owner_code, ''), a.code_agency) as master_key, a.code_agency as agency_key, a.agent_id as agent_key, COUNT(*) as persons, COUNT(DISTINCT a.id) as affiliations")
            ->groupBy('master_key', 'agency_key', 'agent_key')
            ->get();

        $codes = $rows->pluck('master_key')->merge($rows->pluck('agency_key'))->filter()->unique()->values()->all();
        $info = DB::table('agencies')->whereIn('code', $codes ?: [''])->get(['code', 'name_corporative', 'agency_type_id', 'owner_code'])->keyBy('code');
        $agentNames = DB::table('agents')->whereIn('id', $rows->pluck('agent_key')->filter()->all() ?: [0])->pluck('name', 'id');

        $tree = [];

        foreach ($rows as $row) {
            $master = (string) $row->master_key;
            $agency = (string) $row->agency_key;
            $persons = (int) $row->persons;
            $affiliations = (int) $row->affiliations;

            $tree[$master] ??= [
                'code' => $master,
                'label' => self::agencyName($master, $info->get($master)),
                'persons' => 0,
                'affiliations' => 0,
                'children' => [],
            ];
            $tree[$master]['persons'] += $persons;
            $tree[$master]['affiliations'] += $affiliations;

            $direct = $agency === $master;
            $childKey = $direct ? '__direct' : $agency;
            $tree[$master]['children'][$childKey] ??= [
                'code' => $agency,
                'direct' => $direct,
                'label' => $direct ? 'Venta directa de la master' : self::agencyName($agency, $info->get($agency)),
                'persons' => 0,
                'affiliations' => 0,
                'agents' => [],
            ];
            $tree[$master]['children'][$childKey]['persons'] += $persons;
            $tree[$master]['children'][$childKey]['affiliations'] += $affiliations;

            $agentId = filled($row->agent_key) ? (int) $row->agent_key : null;
            $agentKey = $agentId ?? 0;
            $tree[$master]['children'][$childKey]['agents'][$agentKey] ??= [
                'id' => $agentId,
                'label' => $agentId !== null ? (string) ($agentNames[$agentId] ?? 'Agente #'.$agentId) : 'Sin agente',
                'persons' => 0,
                'affiliations' => 0,
            ];
            $tree[$master]['children'][$childKey]['agents'][$agentKey]['persons'] += $persons;
            $tree[$master]['children'][$childKey]['agents'][$agentKey]['affiliations'] += $affiliations;
        }

        $byPersons = static fn (array $left, array $right): int => $right['persons'] <=> $left['persons'];

        $tree = array_values($tree);
        usort($tree, $byPersons);

        foreach ($tree as &$master) {
            $children = array_values($master['children']);
            usort($children, static fn (array $left, array $right): int => [$right['direct'], $right['persons']] <=> [$left['direct'], $left['persons']]);

            foreach ($children as &$child) {
                $agents = array_values($child['agents']);
                usort($agents, $byPersons);
                $child['agents'] = $agents;
            }
            unset($child);

            $master['children'] = $children;
            $master['agencies_count'] = count(array_filter($children, static fn (array $child): bool => ! $child['direct']));
        }
        unset($master);

        return $tree;
    }

    /**
     * Personas afiliadas con su afiliación, con todos los filtros menos los indicados.
     *
     * @param  list<string>  $except
     */
    private static function base(AffiliationsDashboardScope $scope, array $filters, array $except = []): Builder
    {
        $query = DB::table($scope->personTable.' as p')
            ->join($scope->affiliationTable.' as a', 'a.id', '=', 'p.'.$scope->foreignKey)
            ->whereNull('p.deleted_at')
            ->whereNull('a.deleted_at');

        $skip = array_flip($except);

        if (! isset($skip['period'])) {
            [$from, $to] = self::range($filters);
            $query->when($from !== null, fn (Builder $q) => $q->where('a.created_at', '>=', $from))
                ->when($to !== null, fn (Builder $q) => $q->where('a.created_at', '<=', $to));
        }

        if (! isset($skip['status']) && $filters['status'] !== null) {
            $query->where('p.status', $filters['status']);
        }

        if (! isset($skip['plan']) && $filters['plan'] !== null) {
            $query->whereRaw($scope->personPlan.' = ?', [$filters['plan']]);
        }

        if (! isset($skip['state']) && $filters['state'] !== null) {
            $query->whereRaw($scope->personState.' = ?', [$filters['state']]);
        }

        if (! isset($skip['agency']) && $filters['agency'] !== null) {
            $query->where('a.code_agency', $filters['agency']);
        }

        if (! isset($skip['agent']) && $filters['agent'] !== null) {
            $query->where('a.agent_id', $filters['agent']);
        }

        if (! isset($skip['master']) && $filters['master'] !== null) {
            $query->whereRaw("COALESCE(NULLIF(a.owner_code, ''), a.code_agency) = ?", [$filters['master']]);
        }

        if ($scope->hasCompanies && ! isset($skip['company']) && ($filters['company'] ?? null) !== null) {
            $query->where('a.id', $filters['company']);
        }

        return $query;
    }

    private static function agencyName(string $code, ?object $agency): string
    {
        if ($code === self::HEAD_OFFICE_CODE && $agency === null) {
            return 'Tu Dr Group · casa matriz';
        }

        if ($code === '') {
            return 'Sin agencia';
        }

        return filled($agency?->name_corporative) ? (string) $agency->name_corporative : $code;
    }

    private static function agencyType(string $code, ?object $agency): string
    {
        if ($code === self::HEAD_OFFICE_CODE && $agency === null) {
            return 'Casa matriz';
        }

        return match ((string) ($agency?->agency_type_id ?? '')) {
            '1' => 'Master',
            '3' => 'General',
            default => 'Agencia',
        };
    }

    private static function date(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)->format('Y-m-d') === $value ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function code(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return preg_match('/^[A-Za-z0-9\-]{1,40}$/', $value) === 1 ? $value : null;
    }

    private static function id(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        return is_string($value) && preg_match('/^[1-9]\d{0,9}$/', $value) === 1 ? (int) $value : null;
    }
}
