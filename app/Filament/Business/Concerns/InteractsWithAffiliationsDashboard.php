<?php

declare(strict_types=1);

namespace App\Filament\Business\Concerns;

use App\Support\Affiliations\Dashboard\AffiliationsDashboardData as Dashboard;
use App\Support\Affiliations\Dashboard\AffiliationsDashboardScope;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;

/**
 * Lógica compartida de los dashboards de afiliaciones (individuales y corporativas): filtros en
 * la URL, clic para filtrar todo el tablero, chips, caché y enlace a la tabla con los mismos filtros.
 *
 * La página define el alcance (de qué tablas salen las cifras), los textos y cómo se traducen los
 * filtros a los de su tabla.
 */
trait InteractsWithAffiliationsDashboard
{
    #[Url]
    public string $period = 'all';

    #[Url]
    public ?string $from = null;

    #[Url]
    public ?string $to = null;

    #[Url]
    public ?string $status = Dashboard::DEFAULT_STATUS;

    #[Url]
    public ?string $plan = null;

    #[Url]
    public ?string $state = null;

    #[Url]
    public ?string $agency = null;

    #[Url]
    public ?string $agent = null;

    #[Url]
    public ?string $master = null;

    #[Url]
    public ?string $company = null;

    /** @var array<string, mixed>|null cifras de esta petición */
    protected ?array $dataMemo = null;

    /**
     * Solo es true en la primera carga (mount no corre en las siguientes peticiones). Las formas
     * del mapa (~150 KB) se envían una vez; después el navegador las conserva (wire:ignore) y solo
     * viajan colores y cifras.
     */
    protected bool $firstRender = false;

    abstract public function dashboardScope(): AffiliationsDashboardScope;

    /**
     * Textos que cambian entre individuales y corporativas.
     *
     * @return array{hero: string, unit: string, state_hint: string, active_affiliations: string, affiliations_noun: string}
     */
    abstract public function dashboardLabels(): array;

    /**
     * Enlace a la tabla del recurso con los filtros equivalentes (ya normalizados).
     *
     * @param  array<string, mixed>  $filters
     */
    abstract protected function buildTableUrl(array $filters): string;

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->sanitize();
        $this->firstRender = true;
    }

    public function isFirstRender(): bool
    {
        return $this->firstRender;
    }

    public function getSubheading(): ?string
    {
        return 'Pulse cualquier barra, estado, agencia o agente para filtrar todo el tablero.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('table')
                ->label('Ver en la tabla')
                ->icon(Heroicon::OutlinedTableCells)
                ->color('gray')
                ->url(fn (): string => $this->tableUrl()),
        ];
    }

    /**
     * Filtros ya validados, listos para las consultas.
     *
     * @return array{period: string, from: ?string, to: ?string, status: ?string, plan: ?int, state: ?int, agency: ?string, agent: ?int, master: ?string, company: ?int}
     */
    public function filters(): array
    {
        $filters = Dashboard::normalize($this->rawFilters());

        if ($this->status === Dashboard::ALL_STATUSES) {
            $filters['status'] = null;
        }

        if (! $this->dashboardScope()->hasCompanies) {
            $filters['company'] = null;
        }

        return $filters;
    }

    /**
     * @return array<string, mixed>
     */
    public function dashboard(): array
    {
        return $this->dataMemo ??= Dashboard::data($this->dashboardScope(), $this->filters());
    }

    /**
     * Elige un valor de una dimensión; si ya estaba elegido, lo quita.
     */
    public function toggle(string $dimension, string|int|null $value = null): void
    {
        if (! in_array($dimension, $this->dimensions(), true)) {
            return;
        }

        $value = $value === null ? null : (string) $value;

        if ($dimension === 'status') {
            $this->status = $value === null || $value === $this->status ? Dashboard::ALL_STATUSES : $value;
        } else {
            $this->{$dimension} = $this->{$dimension} === $value ? null : $value;
        }

        $this->afterFiltersChanged();
    }

    public function clear(string $dimension): void
    {
        if ($dimension === 'period') {
            [$this->period, $this->from, $this->to] = ['all', null, null];
        } elseif ($dimension === 'status') {
            $this->status = Dashboard::ALL_STATUSES;
        } elseif (in_array($dimension, $this->dimensions(), true)) {
            $this->{$dimension} = null;
        }

        $this->afterFiltersChanged();
    }

    public function clearAll(): void
    {
        [$this->period, $this->from, $this->to] = ['all', null, null];
        $this->status = Dashboard::DEFAULT_STATUS;
        $this->plan = $this->state = $this->agency = $this->agent = $this->master = $this->company = null;
        $this->afterFiltersChanged();
    }

    public function setPeriod(string $period): void
    {
        $this->period = array_key_exists($period, Dashboard::PERIODS) ? $period : 'all';

        if ($this->period !== 'custom') {
            $this->from = $this->to = null;
        }

        $this->afterFiltersChanged();
    }

    public function updatedFrom(): void
    {
        $this->afterFiltersChanged();
    }

    public function updatedTo(): void
    {
        $this->afterFiltersChanged();
    }

    /**
     * Vuelve a calcular sin caché. Limitado para que nadie lo dispare en bucle.
     */
    public function refreshData(): void
    {
        if (! Cache::add('business.affiliations-dashboard:refresh:'.$this->dashboardScope()->key.':'.auth()->id(), true, 5)) {
            return;
        }

        $this->dataMemo = Dashboard::data($this->dashboardScope(), $this->filters(), fresh: true);
    }

    /**
     * Chips de los filtros activos, con nombres legibles.
     *
     * @return list<array{dimension: string, label: string}>
     */
    public function activeChips(): array
    {
        $filters = $this->filters();
        $chips = [];

        if ($filters['period'] !== 'all') {
            $label = Dashboard::PERIODS[$filters['period']];
            if ($filters['period'] === 'custom') {
                $label = 'Venta '.($filters['from'] ? 'desde '.Carbon::parse($filters['from'])->format('d/m/Y') : '').($filters['to'] ? ' hasta '.Carbon::parse($filters['to'])->format('d/m/Y') : '');
            }
            $chips[] = ['dimension' => 'period', 'label' => trim($label)];
        }

        if ($filters['status'] !== null) {
            $chips[] = ['dimension' => 'status', 'label' => 'Estatus: '.Dashboard::statusLabel($filters['status'])];
        }

        $names = $this->filterNames($filters);

        foreach (['company' => 'Empresa', 'plan' => 'Plan', 'state' => 'Estado', 'master' => 'Estructura', 'agency' => 'Agencia', 'agent' => 'Agente'] as $dimension => $prefix) {
            if ($filters[$dimension] !== null) {
                $chips[] = ['dimension' => $dimension, 'label' => $prefix.': '.($names[$dimension] ?? (string) $filters[$dimension])];
            }
        }

        return $chips;
    }

    /**
     * @param  array<string, string|int|null>  $overrides
     */
    public function tableUrl(array $overrides = []): string
    {
        return $this->buildTableUrl(array_replace($this->filters(), $overrides));
    }

    /**
     * Estatus de la persona → estatus de la afiliación en la tabla (null si no tiene equivalente).
     */
    protected static function tableStatus(?string $personStatus): ?string
    {
        return match ($personStatus) {
            'ACTIVO' => 'ACTIVA',
            'PRE-APROBADA', 'EXCLUIDO', 'PENDIENTE' => $personStatus,
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    private function dimensions(): array
    {
        $dimensions = ['status', 'plan', 'state', 'agency', 'agent', 'master'];

        if ($this->dashboardScope()->hasCompanies) {
            $dimensions[] = 'company';
        }

        return $dimensions;
    }

    /**
     * @return array<string, mixed>
     */
    private function rawFilters(): array
    {
        return [
            'period' => $this->period,
            'from' => $this->from,
            'to' => $this->to,
            'status' => $this->status,
            'plan' => $this->plan,
            'state' => $this->state,
            'agency' => $this->agency,
            'agent' => $this->agent,
            'master' => $this->master,
            'company' => $this->company,
        ];
    }

    private function afterFiltersChanged(): void
    {
        $this->sanitize();
        $this->dataMemo = null;
    }

    /**
     * Deja las propiedades públicas (que el navegador puede tocar) en valores válidos.
     */
    private function sanitize(): void
    {
        $filters = Dashboard::normalize($this->rawFilters());

        $this->period = $filters['period'];
        $this->from = $filters['from'];
        $this->to = $filters['to'];
        $this->status = $filters['status'] ?? Dashboard::ALL_STATUSES;
        $this->plan = $filters['plan'] !== null ? (string) $filters['plan'] : null;
        $this->state = $filters['state'] !== null ? (string) $filters['state'] : null;
        $this->agency = $filters['agency'];
        $this->agent = $filters['agent'] !== null ? (string) $filters['agent'] : null;
        $this->master = $filters['master'];
        $this->company = $this->dashboardScope()->hasCompanies && $filters['company'] !== null ? (string) $filters['company'] : null;
    }

    /**
     * @return array<string, string>
     */
    private function filterNames(array $filters): array
    {
        $names = [];

        if ($filters['plan'] !== null) {
            $names['plan'] = (string) (DB::table('plans')->where('id', $filters['plan'])->value('description') ?? 'Plan #'.$filters['plan']);
        }

        if ($filters['state'] !== null) {
            $names['state'] = mb_convert_case(mb_strtolower((string) (DB::table('states')->where('id', $filters['state'])->value('definition') ?? 'Estado #'.$filters['state'])), MB_CASE_TITLE);
        }

        foreach (['agency', 'master'] as $dimension) {
            if ($filters[$dimension] !== null) {
                $names[$dimension] = $filters[$dimension] === Dashboard::HEAD_OFFICE_CODE
                    ? 'Tu Dr Group'
                    : (string) (DB::table('agencies')->where('code', $filters[$dimension])->value('name_corporative') ?? $filters[$dimension]);
            }
        }

        if ($filters['agent'] !== null) {
            $names['agent'] = (string) (DB::table('agents')->where('id', $filters['agent'])->value('name') ?? 'Agente #'.$filters['agent']);
        }

        if ($filters['company'] !== null) {
            $names['company'] = (string) (DB::table($this->dashboardScope()->affiliationTable)->where('id', $filters['company'])->value('name_corporate') ?? 'Empresa #'.$filters['company']);
        }

        return $names;
    }
}
