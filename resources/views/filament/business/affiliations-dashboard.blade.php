@php
    use App\Support\Affiliations\Dashboard\AffiliationsDashboardData as Dashboard;
    use App\Support\Metrics\Corporate\CorporateGeography;

    $d = $this->dashboard();
    $labels = $this->dashboardLabels();
    $hasCompanies = $this->dashboardScope()->hasCompanies;
    $f = $this->filters();
    $kpi = $d['kpi'];
    $nf = static fn (int|float $n): string => number_format((float) $n, 0, ',', '.');
    $pct = static fn (int|float $part, int|float $whole): float => $whole > 0 ? round($part * 100 / $whole, 1) : 0.0;

    $trendMax = max(1, ...array_column($d['trend'], 'value'));
    $statusMax = max(1, ...array_column($d['statuses'], 'persons') ?: [0]);
    $statusTotal = array_sum(array_column($d['statuses'], 'persons'));
    $planMax = max(1, ...array_column($d['plans'], 'persons') ?: [0]);
    $planTotal = array_sum(array_column($d['plans'], 'persons'));
    $agencyMax = max(1, ...array_column($d['agencies'], 'persons') ?: [0]);
    $agentMax = max(1, ...array_column($d['agents'], 'persons') ?: [0]);
    $structureMax = max(1, ...array_column($d['structure'], 'persons') ?: [0]);

    $delta = $kpi['new_last_month'] > 0 ? round(($kpi['new_month'] - $kpi['new_last_month']) * 100 / $kpi['new_last_month']) : null;

    $byGeo = [];
    foreach ($d['states'] as $row) {
        if ($row['geo_key'] !== null) {
            $byGeo[$row['geo_key']] = $row;
        }
    }
    $stateMax = max(1, ...array_column($byGeo, 'persons') ?: [0]);
    $unknownStates = array_sum(array_map(fn (array $row): int => $row['geo_key'] === null ? $row['persons'] : 0, $d['states']));
    $mapColor = static function (int $value) use ($stateMax): string {
        $t = sqrt($value / $stateMax);
        $from = [186, 230, 253];
        $to = [5, 47, 96];
        $c = array_map(fn (int $i): int => (int) round($from[$i] + ($to[$i] - $from[$i]) * $t), [0, 1, 2]);

        return 'rgb('.implode(' ', $c).')';
    };

    $counter = "{ v: 0, run(t) { const s = this.v, dl = t - s, st = performance.now(), dur = 650; if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) { this.v = t; return; } const step = (n) => { const k = Math.min(1, (n - st) / dur), e = 1 - Math.pow(1 - k, 3); this.v = Math.round(s + dl * e); if (k < 1) requestAnimationFrame(step); }; requestAnimationFrame(step); } }";
    $counterInit = "run(+\$el.dataset.value); new MutationObserver(() => run(+\$el.dataset.value)).observe(\$el, { attributes: true, attributeFilter: ['data-value'] })";
    $builtAt = \Illuminate\Support\Carbon::parse($d['built_at'])->timezone(config('app.timezone'));
@endphp

<x-filament-panels::page>
    <style>
        .adb { --adb-brand: #052F60; --adb-accent: #0ea5e9; --adb-card: #fff; --adb-line: rgb(3 7 18 / .07); --adb-muted: rgb(107 114 128); --adb-ink: rgb(3 7 18); --adb-soft: rgb(248 250 252); --adb-hover: rgb(241 245 249); --adb-zero: rgb(226 232 240); position: relative; display: flex; flex-direction: column; gap: 1rem; }
        .dark .adb { --adb-card: rgb(17 24 39); --adb-line: rgb(255 255 255 / .08); --adb-muted: rgb(156 163 175); --adb-ink: #fff; --adb-soft: rgb(255 255 255 / .03); --adb-hover: rgb(255 255 255 / .05); --adb-zero: rgb(255 255 255 / .08); --adb-accent: #38bdf8; }
        .adb-progress { position: absolute; top: -.5rem; left: 0; right: 0; height: 3px; overflow: hidden; border-radius: 9999px; z-index: 5; }
        .adb-progress::after { content: ''; position: absolute; inset: 0; width: 40%; background: linear-gradient(90deg, transparent, var(--adb-accent), transparent); animation: adb-slide 0.9s ease-in-out infinite; }
        @keyframes adb-slide { from { transform: translateX(-100%); } to { transform: translateX(250%); } }
        @keyframes adb-in { from { opacity: 0; transform: translateY(10px) scale(.985); } to { opacity: 1; transform: none; } }
        .adb-card { background: var(--adb-card); border-radius: 1.1rem; box-shadow: 0 0 0 1px var(--adb-line), 0 10px 30px -18px rgb(3 7 18 / .25); padding: 1.1rem 1.2rem; min-width: 0; animation: adb-in .5s cubic-bezier(.2,.8,.2,1) both; animation-delay: var(--d, 0ms); transition: opacity .2s ease, transform .2s ease, box-shadow .2s ease; }
        .adb-busy .adb-card { opacity: .62; }
        .adb-grid { display: grid; gap: 1rem; grid-template-columns: minmax(0, 1fr); }
        @media (min-width: 1280px) { .adb-grid-3 { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
        @media (min-width: 1024px) and (max-width: 1279px) { .adb-grid-3 { grid-template-columns: repeat(2, minmax(0, 1fr)); } .adb-grid-3 > :first-child { grid-column: 1 / -1; } }
        @media (min-width: 1024px) { .adb-grid-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); } .adb-grid-map { grid-template-columns: minmax(0, 1.7fr) minmax(0, 1fr); } .adb-grid-hero { grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr); } }
        .adb-head { display: flex; align-items: flex-start; justify-content: space-between; gap: .75rem; margin-bottom: .9rem; }
        .adb-title { font-size: .95rem; font-weight: 650; color: var(--adb-ink); letter-spacing: -.01em; }
        .adb-sub { font-size: .75rem; color: var(--adb-muted); margin-top: .1rem; }
        .adb-link { display: inline-flex; align-items: center; gap: .25rem; font-size: .72rem; font-weight: 600; color: var(--adb-accent); white-space: nowrap; border-radius: .5rem; padding: .2rem .4rem; transition: background .15s ease; }
        .adb-link:hover { background: var(--adb-hover); }
        .adb-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: .6rem; padding: .7rem .8rem; }
        .adb-seg { display: inline-flex; padding: 3px; border-radius: .8rem; background: var(--adb-soft); box-shadow: inset 0 0 0 1px var(--adb-line); flex-wrap: wrap; }
        .adb-seg button { font-size: .78rem; font-weight: 600; color: var(--adb-muted); padding: .38rem .7rem; border-radius: .6rem; transition: color .15s ease, background .2s ease, box-shadow .2s ease; }
        .adb-seg button:hover { color: var(--adb-ink); }
        .adb-seg button.is-on { background: var(--adb-card); color: var(--adb-ink); box-shadow: 0 1px 2px rgb(3 7 18 / .12), 0 0 0 1px var(--adb-line); }
        .adb-date { font-size: .78rem; border-radius: .6rem; border: 0; box-shadow: inset 0 0 0 1px var(--adb-line); background: var(--adb-card); color: var(--adb-ink); padding: .35rem .55rem; }
        .adb-chip { display: inline-flex; align-items: center; gap: .35rem; font-size: .74rem; font-weight: 600; padding: .3rem .35rem .3rem .65rem; border-radius: 9999px; background: rgb(14 165 233 / .1); color: rgb(3 105 161); box-shadow: inset 0 0 0 1px rgb(14 165 233 / .25); animation: adb-in .25s ease both; }
        .dark .adb-chip { color: rgb(125 211 252); }
        .adb-chip button { display: inline-flex; width: 1.15rem; height: 1.15rem; align-items: center; justify-content: center; border-radius: 9999px; transition: background .15s ease; }
        .adb-chip button:hover { background: rgb(14 165 233 / .2); }
        .adb-ghost { font-size: .74rem; font-weight: 600; color: var(--adb-muted); padding: .3rem .55rem; border-radius: .55rem; transition: background .15s ease, color .15s ease; }
        .adb-ghost:hover { background: var(--adb-hover); color: var(--adb-ink); }
        .adb-spacer { flex: 1 1 auto; }
        .adb-hero { position: relative; overflow: hidden; color: #fff; background: radial-gradient(120% 140% at 0% 0%, #0b4a8f 0%, var(--adb-brand) 55%, #031c3a 100%); }
        .adb-hero::after { content: ''; position: absolute; right: -60px; top: -60px; width: 220px; height: 220px; border-radius: 9999px; background: radial-gradient(circle, rgb(56 189 248 / .35), transparent 70%); pointer-events: none; }
        .adb-hero .adb-big { font-size: clamp(2.4rem, 5vw, 3.6rem); font-weight: 750; letter-spacing: -.03em; line-height: 1; font-variant-numeric: tabular-nums; }
        .adb-hero .adb-cap { font-size: .78rem; text-transform: uppercase; letter-spacing: .08em; color: rgb(186 230 253); font-weight: 650; }
        .adb-pill { display: inline-flex; align-items: center; gap: .3rem; font-size: .72rem; font-weight: 650; padding: .2rem .55rem; border-radius: 9999px; background: rgb(255 255 255 / .12); }
        .adb-spark { display: flex; align-items: flex-end; gap: 4px; height: 70px; margin-top: 1rem; }
        .adb-spark div { flex: 1 1 0; min-height: 3px; border-radius: 4px 4px 2px 2px; background: linear-gradient(180deg, rgb(125 211 252), rgb(56 189 248 / .45)); transition: height .6s cubic-bezier(.2,.8,.2,1); position: relative; }
        .adb-spark div:hover { background: #fff; }
        .adb-spark-labels { display: flex; gap: 4px; margin-top: .3rem; font-size: .6rem; color: rgb(186 230 253 / .8); }
        .adb-spark-labels span { flex: 1 1 0; text-align: center; white-space: nowrap; overflow: hidden; }
        .adb-mini { display: grid; gap: 1rem; grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .adb-mini .adb-card { display: flex; flex-direction: column; justify-content: space-between; gap: .4rem; }
        .adb-mini .adb-k { font-size: .72rem; font-weight: 600; color: var(--adb-muted); }
        .adb-mini .adb-v { font-size: 1.75rem; font-weight: 720; letter-spacing: -.02em; color: var(--adb-ink); font-variant-numeric: tabular-nums; line-height: 1.1; }
        .adb-mini .adb-h { font-size: .7rem; color: var(--adb-muted); }
        .adb-dot { width: .55rem; height: .55rem; border-radius: 9999px; display: inline-block; }
        .t-success { --tone: #10b981; } .t-danger { --tone: #f43f5e; } .t-info { --tone: #0ea5e9; } .t-warning { --tone: #f59e0b; } .t-gray { --tone: #94a3b8; }
        .adb-cols { display: flex; align-items: flex-end; gap: .9rem; height: 220px; padding-top: 1.4rem; }
        .adb-col { flex: 1 1 0; display: flex; flex-direction: column; align-items: center; justify-content: flex-end; height: 100%; gap: .45rem; cursor: pointer; border-radius: .8rem; padding: .3rem .2rem .45rem; transition: background .15s ease, opacity .2s ease; background: none; border: 0; }
        .adb-col:hover { background: var(--adb-hover); }
        .adb-col .bar { width: min(64px, 70%); border-radius: .7rem .7rem .35rem .35rem; background: linear-gradient(180deg, var(--tone), color-mix(in srgb, var(--tone) 55%, transparent)); transition: height .65s cubic-bezier(.2,.8,.2,1), filter .2s ease, transform .2s ease; position: relative; min-height: 4px; }
        .adb-col:hover .bar { filter: brightness(1.08); transform: translateY(-2px); }
        .adb-col .val { font-size: .95rem; font-weight: 720; color: var(--adb-ink); font-variant-numeric: tabular-nums; }
        .adb-col .lbl { font-size: .72rem; font-weight: 600; color: var(--adb-muted); text-align: center; }
        .adb-col .pc { font-size: .66rem; color: var(--adb-muted); }
        .adb-dim .adb-col:not(.is-on), .adb-dim .adb-row:not(.is-on) { opacity: .45; }
        .adb-col.is-on .bar { box-shadow: 0 0 0 3px var(--adb-card), 0 0 0 5px var(--tone); }
        .adb-rows { display: flex; flex-direction: column; gap: .2rem; }
        .adb-row { display: grid; grid-template-columns: 1.6rem minmax(0, 1fr) auto; align-items: center; gap: .2rem .6rem; padding: .5rem .55rem; border-radius: .75rem; cursor: pointer; transition: background .15s ease, opacity .2s ease, transform .15s ease; text-align: left; width: 100%; background: none; border: 0; }
        .adb-row:hover { background: var(--adb-hover); }
        .adb-row:active { transform: scale(.995); }
        .adb-row.is-on { background: rgb(14 165 233 / .1); box-shadow: inset 0 0 0 1px rgb(14 165 233 / .35); }
        .adb-row.is-static { cursor: default; }
        .adb-row .rk { font-size: .7rem; font-weight: 700; color: var(--adb-muted); text-align: center; font-variant-numeric: tabular-nums; }
        .adb-row .nm { font-size: .82rem; font-weight: 600; color: var(--adb-ink); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .adb-row .meta { font-size: .68rem; color: var(--adb-muted); }
        .adb-row .num { text-align: right; font-size: .85rem; font-weight: 700; color: var(--adb-ink); font-variant-numeric: tabular-nums; white-space: nowrap; }
        .adb-row .num small { display: block; font-size: .65rem; font-weight: 500; color: var(--adb-muted); }
        .adb-track { grid-column: 2 / 4; height: 6px; border-radius: 9999px; background: var(--adb-zero); overflow: hidden; }
        .adb-fill { height: 100%; border-radius: inherit; background: linear-gradient(90deg, var(--adb-brand), var(--adb-accent)); transition: width .65s cubic-bezier(.2,.8,.2,1); }
        .adb-badge { display: inline-flex; font-size: .6rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; padding: .08rem .38rem; border-radius: .35rem; background: var(--adb-soft); color: var(--adb-muted); box-shadow: inset 0 0 0 1px var(--adb-line); margin-left: .35rem; vertical-align: 1px; }
        .adb-search { width: 100%; font-size: .8rem; border: 0; border-radius: .7rem; padding: .5rem .75rem .5rem 2rem; background: var(--adb-soft); box-shadow: inset 0 0 0 1px var(--adb-line); color: var(--adb-ink); margin-bottom: .6rem; }
        .adb-search:focus { outline: 2px solid var(--adb-accent); outline-offset: -1px; }
        .adb-search-wrap { position: relative; }
        .adb-search-wrap svg { position: absolute; left: .65rem; top: .62rem; width: .95rem; height: .95rem; color: var(--adb-muted); }
        .adb-scroll { max-height: 26rem; overflow-y: auto; margin-right: -.4rem; padding-right: .4rem; }
        .adb-map { position: relative; }
        .adb-map svg { width: 100%; height: auto; display: block; }
        .adb-state { stroke: var(--adb-card); stroke-width: 1.4; transition: fill .5s ease, opacity .2s ease, transform .2s ease, filter .2s ease; transform-box: fill-box; transform-origin: center; }
        .adb-state.has { cursor: pointer; }
        .adb-state.has:hover { filter: brightness(1.15) drop-shadow(0 4px 10px rgb(3 7 18 / .25)); }
        .adb-state.is-on { stroke: var(--adb-accent); stroke-width: 3; }
        .adb-state.zero { fill: var(--adb-zero); }
        .adb-map.adb-has-sel .adb-state:not(.is-on) { opacity: .45; }
        .adb-map text { font-size: 15px; font-weight: 700; fill: #fff; pointer-events: none; paint-order: stroke; stroke: rgb(3 7 18 / .35); stroke-width: 3px; }
        .adb-tip { position: absolute; pointer-events: none; z-index: 10; background: rgb(3 7 18 / .92); color: #fff; font-size: .75rem; padding: .45rem .6rem; border-radius: .6rem; box-shadow: 0 10px 25px -10px rgb(3 7 18 / .5); transform: translate(-50%, calc(-100% - 12px)); white-space: nowrap; }
        .adb-legend { display: flex; align-items: center; gap: .5rem; font-size: .68rem; color: var(--adb-muted); margin-top: .5rem; }
        .adb-legend .ramp { height: 8px; flex: 0 0 120px; border-radius: 9999px; background: linear-gradient(90deg, rgb(186 230 253), #052F60); }
        .adb-tree-m { border-radius: .9rem; box-shadow: inset 0 0 0 1px var(--adb-line); overflow: hidden; transition: box-shadow .2s ease; }
        .adb-tree-m + .adb-tree-m { margin-top: .5rem; }
        .adb-tree-m.is-open { box-shadow: inset 0 0 0 1px rgb(14 165 233 / .35); }
        .adb-tree-h { display: grid; grid-template-columns: 1.4rem minmax(0, 1fr) auto auto; align-items: center; gap: .65rem; padding: .7rem .8rem; cursor: pointer; transition: background .15s ease; }
        .adb-tree-h:hover { background: var(--adb-hover); }
        .adb-chev { width: 1rem; height: 1rem; color: var(--adb-muted); transition: transform .25s cubic-bezier(.2,.8,.2,1); }
        .is-open > .adb-tree-h .adb-chev, .is-open > .adb-tree-c .adb-chev { transform: rotate(90deg); }
        .adb-tree-body { padding: 0 .8rem .7rem 2.6rem; }
        .adb-tree-c { border-left: 2px solid var(--adb-line); padding-left: .8rem; }
        .adb-tree-c + .adb-tree-c { margin-top: .15rem; }
        .adb-tree-row { display: grid; grid-template-columns: 1.1rem minmax(0, 1fr) auto auto; align-items: center; gap: .55rem; padding: .45rem .5rem; border-radius: .6rem; cursor: pointer; transition: background .15s ease; }
        .adb-tree-row:hover { background: var(--adb-hover); }
        .adb-tree-agents { padding: .1rem 0 .35rem 1.65rem; display: flex; flex-direction: column; gap: .05rem; }
        .adb-tree-agent { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: .5rem; font-size: .76rem; padding: .3rem .5rem; border-radius: .5rem; color: var(--adb-ink); cursor: pointer; transition: background .15s ease; }
        .adb-tree-agent:hover { background: var(--adb-hover); }
        .adb-tree-agent.is-static { cursor: default; color: var(--adb-muted); }
        .adb-sel { box-shadow: inset 0 0 0 1px rgb(14 165 233 / .45); background: rgb(14 165 233 / .08); }
        .adb-n { font-size: .8rem; font-weight: 700; color: var(--adb-ink); font-variant-numeric: tabular-nums; text-align: right; white-space: nowrap; }
        .adb-n small { font-weight: 500; color: var(--adb-muted); font-size: .66rem; margin-left: .2rem; }
        .adb-minibar { width: 90px; height: 6px; border-radius: 9999px; background: var(--adb-zero); overflow: hidden; }
        .adb-empty { text-align: center; padding: 2.5rem 1rem; color: var(--adb-muted); font-size: .9rem; }
        .adb-name { font-size: .84rem; font-weight: 650; color: var(--adb-ink); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .adb-code { font-size: .66rem; color: var(--adb-muted); font-family: ui-monospace, monospace; }
        @media (max-width: 640px) { .adb-minibar { display: none; } .adb-tree-h, .adb-tree-row { grid-template-columns: 1.2rem minmax(0, 1fr) auto; } }
        @media (prefers-reduced-motion: reduce) { .adb *, .adb *::before, .adb *::after { animation: none !important; transition: none !important; } }
    </style>

    <div class="adb" wire:loading.class="adb-busy" wire:target="toggle,clear,clearAll,setPeriod,refreshData,from,to">
        <div class="adb-progress" wire:loading.delay.shortest wire:target="toggle,clear,clearAll,setPeriod,refreshData,from,to"></div>

        {{-- Barra de filtros --}}
        <div class="adb-card adb-toolbar" style="--d: 0ms">
            <div class="adb-seg" role="group" aria-label="Periodo de venta">
                @foreach (Dashboard::PERIODS as $key => $label)
                    <button type="button" wire:click="setPeriod('{{ $key }}')" @class(['is-on' => $f['period'] === $key])>{{ $label }}</button>
                @endforeach
            </div>

            @if ($f['period'] === 'custom')
                <div class="flex items-center gap-2">
                    <input type="date" class="adb-date" wire:model.live.debounce.400ms="from" aria-label="Venta desde" max="{{ now()->toDateString() }}">
                    <span class="text-xs" style="color: var(--adb-muted)">a</span>
                    <input type="date" class="adb-date" wire:model.live.debounce.400ms="to" aria-label="Venta hasta" max="{{ now()->toDateString() }}">
                </div>
            @endif

            @foreach ($this->activeChips() as $chip)
                <span class="adb-chip" wire:key="chip-{{ $chip['dimension'] }}">
                    {{ $chip['label'] }}
                    <button type="button" wire:click="clear('{{ $chip['dimension'] }}')" aria-label="Quitar filtro {{ $chip['label'] }}">
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-3 w-3" />
                    </button>
                </span>
            @endforeach

            <div class="adb-spacer"></div>

            @if ($this->activeChips() !== [] && ! ($f['status'] === Dashboard::DEFAULT_STATUS && count($this->activeChips()) === 1))
                <button type="button" class="adb-ghost" wire:click="clearAll">Restablecer</button>
            @endif
            <span class="text-xs" style="color: var(--adb-muted)" title="Las cifras se guardan {{ Dashboard::CACHE_SECONDS / 60 }} minutos">Actualizado {{ $builtAt->diffForHumans() }}</span>
            <button type="button" class="adb-ghost inline-flex items-center gap-1" wire:click="refreshData" aria-label="Actualizar cifras">
                <x-filament::icon icon="heroicon-m-arrow-path" class="h-4 w-4" wire:loading.class="animate-spin" wire:target="refreshData" />
                Actualizar
            </button>
        </div>

        {{-- Indicador principal --}}
        <div class="adb-grid adb-grid-hero">
            <div class="adb-card adb-hero" style="--d: 40ms">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div class="adb-cap">{{ $labels['hero'] }}</div>
                        <div class="adb-big mt-2" data-value="{{ $kpi['active_persons'] }}" x-data="{{ $counter }}" x-init="{{ $counterInit }}">
                            <span wire:ignore x-text="v.toLocaleString('es-VE')">{{ $nf($kpi['active_persons']) }}</span>
                        </div>
                        <div class="mt-3 flex flex-wrap items-center gap-2 text-sm" style="color: rgb(224 242 254)">
                            <span class="adb-pill">{{ $nf($kpi['active_affiliations']) }} {{ $labels['active_affiliations'] }}</span>
                            <span class="adb-pill">
                                {{ $nf($kpi['new_month']) }} nuevos este mes
                                @if ($delta !== null)
                                    <span style="color: {{ $delta >= 0 ? '#6ee7b7' : '#fda4af' }}">{{ $delta >= 0 ? '▲' : '▼' }} {{ abs($delta) }}%</span>
                                @endif
                            </span>
                        </div>
                    </div>
                    <a href="{{ $this->tableUrl(['status' => 'ACTIVO']) }}" class="adb-pill" style="color: #fff">Ver en la tabla →</a>
                </div>
                <div class="adb-spark" aria-label="Afiliados nuevos por mes, últimos 12 meses">
                    @foreach ($d['trend'] as $m)
                        <div wire:key="spark-{{ $m['key'] }}" style="height: {{ max(4, $m['value'] * 100 / $trendMax) }}%" title="{{ $m['label'] }}: {{ $nf($m['value']) }} afiliados"></div>
                    @endforeach
                </div>
                <div class="adb-spark-labels">
                    @foreach ($d['trend'] as $m)
                        <span wire:key="sparkl-{{ $m['key'] }}">{{ $loop->index % 2 === 1 || $loop->last ? $m['label'] : '' }}</span>
                    @endforeach
                </div>
            </div>

            <div class="adb-mini">
                @foreach ([
                    ['Pre-aprobados', $kpi['pre_persons'], 'Pendientes de activar', 't-info', 'PRE-APROBADA'],
                    ['Excluidos', $kpi['excluded_persons'], 'Fuera de cobertura', 't-danger', 'EXCLUIDO'],
                    ['Afiliados en vista', $d['totals']['persons'], 'Con los filtros actuales', 't-success', null],
                    [ucfirst($labels['affiliations_noun']).' en vista', $d['totals']['affiliations'], $hasCompanies ? 'Empresas con esos afiliados' : 'Contratos con esos afiliados', 't-gray', null],
                ] as [$label, $value, $hint, $tone, $statusKey])
                    <div class="adb-card {{ $tone }}" style="--d: {{ 80 + $loop->index * 40 }}ms" wire:key="mini-{{ $loop->index }}">
                        <div class="adb-k flex items-center gap-2"><span class="adb-dot" style="background: var(--tone)"></span>{{ $label }}</div>
                        <div class="adb-v" data-value="{{ $value }}" x-data="{{ $counter }}" x-init="{{ $counterInit }}"><span wire:ignore x-text="v.toLocaleString('es-VE')">{{ $nf($value) }}</span></div>
                        <div class="adb-h flex items-center justify-between gap-2">
                            <span>{{ $hint }}</span>
                            @if ($statusKey)
                                <button type="button" class="adb-link" wire:click="toggle('status', '{{ $statusKey }}')">Filtrar</button>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        @if ($d['totals']['persons'] === 0)
            <div class="adb-card adb-empty" style="--d: 120ms">
                No hay afiliados con estos filtros.
                <button type="button" class="adb-link" wire:click="clearAll">Restablecer filtros</button>
            </div>
        @endif

        {{-- Estatus y planes --}}
        <div class="adb-grid adb-grid-2">
            <div class="adb-card" style="--d: 160ms">
                <div class="adb-head">
                    <div>
                        <div class="adb-title">Afiliados por estatus</div>
                        <div class="adb-sub">{{ $nf($statusTotal) }} personas · pulse una barra para filtrar</div>
                    </div>
                    <a class="adb-link" href="{{ $this->tableUrl() }}">Ver en la tabla →</a>
                </div>
                <div @class(['adb-cols', 'adb-dim' => $f['status'] !== null])>
                    @forelse ($d['statuses'] as $s)
                        <button type="button" wire:key="st-{{ $s['key'] !== '' ? $s['key'] : 'none' }}" @if ($s['key'] !== '') wire:click="toggle('status', '{{ $s['key'] }}')" @else disabled style="cursor: default" @endif
                            @class(['adb-col', 't-'.$s['tone'], 'is-on' => $f['status'] === $s['key']])
                            title="{{ $s['label'] }}: {{ $nf($s['persons']) }} afiliados en {{ $nf($s['affiliations']) }} {{ $labels['affiliations_noun'] }}">
                            <span class="val">{{ $nf($s['persons']) }}</span>
                            <span class="bar" style="height: {{ max(3, $s['persons'] * 72 / $statusMax) }}%"></span>
                            <span class="lbl">{{ $s['label'] }}</span>
                            <span class="pc">{{ $pct($s['persons'], $statusTotal) }}%</span>
                        </button>
                    @empty
                        <div class="adb-empty w-full">Sin datos.</div>
                    @endforelse
                </div>
            </div>

            <div class="adb-card" style="--d: 200ms">
                <div class="adb-head">
                    <div>
                        <div class="adb-title">Afiliados por plan</div>
                        <div class="adb-sub">{{ count($d['plans']) }} planes · pulse un plan para filtrar</div>
                    </div>
                    @if ($f['plan'] !== null)
                        <a class="adb-link" href="{{ $this->tableUrl() }}">Ver en la tabla →</a>
                    @endif
                </div>
                <div @class(['adb-rows', 'adb-dim' => $f['plan'] !== null])>
                    @forelse ($d['plans'] as $p)
                        <button type="button" wire:key="pl-{{ $p['id'] ?? 'none' }}"
                            @if ($p['id'] !== null) wire:click="toggle('plan', {{ $p['id'] }})" @endif
                            @class(['adb-row', 'is-on' => $f['plan'] !== null && $f['plan'] === $p['id'], 'is-static' => $p['id'] === null])>
                            <span class="rk">{{ $loop->iteration }}</span>
                            <span class="min-w-0">
                                <span class="nm block">{{ $p['label'] }}</span>
                                <span class="meta">{{ $pct($p['persons'], $planTotal) }}% · {{ $nf($p['affiliations']) }} {{ $labels['affiliations_noun'] }}</span>
                            </span>
                            <span class="num">{{ $nf($p['persons']) }}<small>afiliados</small></span>
                            <span class="adb-track"><span class="adb-fill block" style="width: {{ $p['persons'] * 100 / $planMax }}%"></span></span>
                        </button>
                    @empty
                        <div class="adb-empty">Sin datos.</div>
                    @endforelse
                </div>
            </div>
        </div>

        {{-- Mapa: las formas se envían una sola vez (wire:ignore); después solo viajan colores y cifras en data-map. --}}
        @php
            $mapData = [];
            foreach ($byGeo as $geo => $row) {
                $mapData[$geo] = ['id' => $row['id'], 'c' => $mapColor($row['persons']), 'n' => $nf($row['persons']), 'a' => $nf($row['affiliations']).' '.$labels['affiliations_noun'], 'on' => $f['state'] === $row['id']];
            }
        @endphp
        <div class="adb-grid adb-grid-map">
            <div class="adb-card" style="--d: 240ms"
                data-map="{{ json_encode((object) $mapData, JSON_UNESCAPED_UNICODE) }}"
                x-data="{
                    tip: null, x: 0, y: 0, data: {}, sel: false,
                    load() { this.data = JSON.parse(this.$el.dataset.map); this.sel = Object.values(this.data).some((r) => r.on); },
                    move(e) { const r = this.$refs.box.getBoundingClientRect(); this.x = e.clientX - r.left; this.y = e.clientY - r.top; },
                    hover(k) { const r = this.data[k]; this.tip = { n: k, v: r ? `${r.n} afiliados · ${r.a}` : 'Sin afiliados' }; },
                    pick(k) { const r = this.data[k]; if (r) { $wire.toggle('state', r.id); } },
                }"
                x-init="load(); new MutationObserver(() => load()).observe($el, { attributes: true, attributeFilter: ['data-map'] })">
                <div class="adb-head">
                    <div>
                        <div class="adb-title">Afiliados por estado</div>
                        <div class="adb-sub">{{ $labels['state_hint'] }} · pulse un estado para filtrar</div>
                    </div>
                    @if ($f['state'] !== null)
                        <a class="adb-link" href="{{ $this->tableUrl() }}">Ver en la tabla →</a>
                    @endif
                </div>
                <div x-ref="box" class="adb-map" :class="{ 'adb-has-sel': sel }">
                    <svg viewBox="0 0 1000 780" role="img" aria-label="Mapa de Venezuela con afiliados por estado" wire:ignore>
                        @if ($this->isFirstRender())
                            @foreach (CorporateGeography::paths() as $path)
                                <path d="{{ $path['d'] }}" class="adb-state"
                                    :class="{ has: !! data[@js($path['geo_key'])], zero: ! data[@js($path['geo_key'])], 'is-on': data[@js($path['geo_key'])]?.on }"
                                    :style="data[@js($path['geo_key'])] ? `fill: ${data[@js($path['geo_key'])].c}` : ''"
                                    @click="pick(@js($path['geo_key']))" @mouseenter="hover(@js($path['geo_key']))" @mousemove="move($event)" @mouseleave="tip = null"></path>
                            @endforeach
                            @foreach (CorporateGeography::paths() as $path)
                                <text x="{{ $path['cx'] }}" y="{{ $path['cy'] }}" text-anchor="middle" dominant-baseline="middle"
                                    x-show="data[@js($path['geo_key'])]" x-text="data[@js($path['geo_key'])]?.n"></text>
                            @endforeach
                        @endif
                    </svg>
                    <div class="adb-tip" x-show="tip" x-cloak x-transition.opacity.duration.120ms :style="`left: ${x}px; top: ${y}px`">
                        <div class="font-semibold" x-text="tip?.n"></div>
                        <div style="opacity: .8" x-text="tip?.v"></div>
                    </div>
                </div>
                <div class="adb-legend">
                    <span>Menos</span><span class="ramp"></span><span>Más</span>
                    @if ($unknownStates > 0)
                        <span style="margin-left: auto">{{ $nf($unknownStates) }} sin estado registrado</span>
                    @endif
                </div>
            </div>

            <div class="adb-card" style="--d: 280ms">
                <div class="adb-head">
                    <div>
                        <div class="adb-title">Ranking de estados</div>
                        <div class="adb-sub">{{ count($byGeo) }} estados con afiliados</div>
                    </div>
                </div>
                <div @class(['adb-rows adb-scroll', 'adb-dim' => $f['state'] !== null])>
                    @php
                        $stateTotal = array_sum(array_column($d['states'], 'persons'));
                    @endphp
                    @foreach ($d['states'] as $s)
                        <button type="button" wire:key="sr-{{ $s['id'] ?? 'none' }}"
                            @if ($s['id'] !== null) wire:click="toggle('state', {{ $s['id'] }})" @endif
                            @class(['adb-row', 'is-on' => $f['state'] !== null && $f['state'] === $s['id'], 'is-static' => $s['id'] === null])>
                            <span class="rk">{{ $loop->iteration }}</span>
                            <span class="min-w-0"><span class="nm block">{{ $s['label'] }}</span><span class="meta">{{ $pct($s['persons'], $stateTotal) }}%</span></span>
                            <span class="num">{{ $nf($s['persons']) }}</span>
                            <span class="adb-track"><span class="adb-fill block" style="width: {{ $s['persons'] * 100 / max(1, $stateMax, $s['persons']) }}%"></span></span>
                        </button>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- Agencias y agentes: las filas viajan como JSON compacto y Alpine las dibuja (búsqueda y «ver todos» sin ir al servidor). --}}
        @php
            $rankings = [];
            if ($hasCompanies) {
                $companyMax = max(1, ...array_column($d['companies'], 'persons') ?: [0]);
                $rankings[] = ['company', 'Afiliados por empresa', array_map(fn (array $c): array => [
                    'k' => (string) $c['id'], 'l' => $c['label'], 't' => $c['status'] !== '' ? mb_convert_case(mb_strtolower($c['status']), MB_CASE_TITLE) : null,
                    'm' => $c['code'], 'p' => $c['persons'], 'a' => $c['persons'],
                ], $d['companies']), $companyMax, 'empresas', 'afiliados', 'empresa o código'];
            }
            $rankings[] = ['agency', 'Por agencia', array_map(fn (array $r): array => [
                'k' => $r['code'], 'l' => $r['label'], 't' => $r['type'], 'm' => $r['code'], 'p' => $r['persons'], 'a' => $r['affiliations'],
            ], $d['agencies']), $agencyMax, 'agencias', $labels['affiliations_noun'], 'agencia o código'];
            $rankings[] = ['agent', 'Por agente', array_map(fn (array $r): array => [
                'k' => $r['id'] !== null ? (string) $r['id'] : null, 'l' => $r['label'], 't' => null, 'm' => $r['agency'] !== '' ? $r['agency'] : '—', 'p' => $r['persons'], 'a' => $r['affiliations'],
            ], $d['agents']), $agentMax, 'agentes', $labels['affiliations_noun'], 'agente o agencia'];
        @endphp
        <div @class(['adb-grid', 'adb-grid-2' => count($rankings) === 2, 'adb-grid-3' => count($rankings) === 3])>
            @foreach ($rankings as [$dim, $title, $rows, $max, $noun, $numberNoun, $searchHint])
                @php
                    $rankJson = json_encode(['max' => $max, 'sel' => $f[$dim] !== null ? (string) $f[$dim] : null, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
                @endphp
                <div class="adb-card" style="--d: {{ 320 + $loop->index * 40 }}ms" wire:key="rank-{{ $dim }}"
                    data-rows="{{ $rankJson }}"
                    x-data="{
                        rows: [], max: 1, sel: null, q: '', all: false,
                        load() { const d = JSON.parse(this.$el.dataset.rows); this.rows = d.rows; this.max = d.max || 1; this.sel = d.sel; },
                        get shown() {
                            const q = this.q.trim().toLowerCase();
                            if (q !== '') { return this.rows.filter((r) => `${r.l} ${r.m}`.toLowerCase().includes(q)); }
                            return this.all ? this.rows : this.rows.filter((r, i) => i < 10 || (this.sel !== null && r.k === this.sel));
                        },
                        fmt(n) { return Number(n).toLocaleString('es-VE'); },
                    }"
                    x-init="load(); new MutationObserver(() => load()).observe($el, { attributes: true, attributeFilter: ['data-rows'] })">
                    <div class="adb-head">
                        <div>
                            <div class="adb-title">{{ $title }}</div>
                            <div class="adb-sub">{{ count($rows) }} {{ $noun }} · {{ $dim === 'company' ? 'afiliados por empresa' : $numberNoun.' y afiliados' }}</div>
                        </div>
                        @if ($f[$dim] !== null)
                            <a class="adb-link" href="{{ $this->tableUrl() }}">Ver en la tabla →</a>
                        @endif
                    </div>
                    <div wire:ignore>
                        <div class="adb-search-wrap">
                            <x-filament::icon icon="heroicon-m-magnifying-glass" />
                            <input type="search" class="adb-search" x-model.debounce.120ms="q" placeholder="Buscar {{ $searchHint }}…">
                        </div>
                        <div class="adb-rows adb-scroll" :class="{ 'adb-dim': sel !== null }">
                            <template x-for="r in shown" :key="r.k ?? '__none'">
                                <button type="button" class="adb-row" :class="{ 'is-on': sel !== null && r.k === sel, 'is-static': r.k === null }"
                                    @click="if (r.k !== null) { $wire.toggle(@js($dim), r.k) }">
                                    <span class="rk" x-text="rows.indexOf(r) + 1"></span>
                                    <span class="min-w-0">
                                        <span class="nm block"><span x-text="r.l"></span><span class="adb-badge" x-show="r.t" x-text="r.t"></span></span>
                                        <span class="meta" x-text="`${r.m} · ${fmt(r.p)} afiliados`"></span>
                                    </span>
                                    <span class="num"><span x-text="fmt(r.a)"></span><small>{{ $numberNoun }}</small></span>
                                    <span class="adb-track"><span class="adb-fill block" :style="`width: ${r.p * 100 / max}%`"></span></span>
                                </button>
                            </template>
                            <div class="adb-empty" x-show="shown.length === 0" x-cloak>Sin resultados.</div>
                        </div>
                        <button type="button" class="adb-ghost" style="margin-top: .5rem" x-show="q === '' && rows.length > 10" x-cloak @click="all = ! all"
                            x-text="all ? 'Ver solo los 10 primeros' : `Ver los ${rows.length} {{ $noun }}`"></button>
                    </div>
                </div>
            @endforeach
        </div>

        {{-- Estructura: mismo esquema (JSON + Alpine); lo abierto se conserva al filtrar. --}}
        @php
            $treeJson = json_encode([
                'max' => $structureMax,
                'sel' => ['master' => $f['master'], 'agency' => $f['agency'], 'agent' => $f['agent'] !== null ? (int) $f['agent'] : null],
                'rows' => array_map(fn (array $m): array => [
                    'c' => $m['code'], 'l' => $m['label'], 'p' => $m['persons'], 'a' => $m['affiliations'], 'n' => $m['agencies_count'],
                    'ch' => array_map(fn (array $c): array => [
                        'c' => $c['code'], 'd' => $c['direct'], 'l' => $c['label'], 'p' => $c['persons'], 'a' => $c['affiliations'],
                        'ag' => array_map(fn (array $a): array => ['i' => $a['id'], 'l' => $a['label'], 'p' => $a['persons'], 'a' => $a['affiliations']], $c['agents']),
                    ], $m['children']),
                ], $d['structure']),
            ], JSON_UNESCAPED_UNICODE);
        @endphp
        <div class="adb-card" style="--d: 400ms"
            data-tree="{{ $treeJson }}"
            x-data="{
                rows: [], max: 1, sel: {}, open: {}, started: false,
                load() {
                    const d = JSON.parse(this.$el.dataset.tree);
                    this.rows = d.rows; this.max = d.max || 1; this.sel = d.sel;
                    if (! this.started && this.rows.length) { this.open[this.rows[0].c] = true; this.started = true; }
                    if (d.sel.master) { this.open[d.sel.master] = true; }
                },
                fmt(n) { return Number(n).toLocaleString('es-VE'); },
                agencyWord(n) { return n === 1 ? 'agencia general' : 'agencias generales'; },
                agentWord(n) { return n === 1 ? 'agente' : 'agentes'; },
            }"
            x-init="load(); new MutationObserver(() => load()).observe($el, { attributes: true, attributeFilter: ['data-tree'] })">
            <div class="adb-head">
                <div>
                    <div class="adb-title">Por estructura comercial</div>
                    <div class="adb-sub">Master → agencias generales → agentes · pulse un nombre para filtrar, la flecha para abrir</div>
                </div>
                @if ($f['master'] !== null || $f['agency'] !== null || $f['agent'] !== null)
                    <a class="adb-link" href="{{ $this->tableUrl() }}">Ver en la tabla →</a>
                @endif
            </div>

            <div wire:ignore>
                <template x-for="m in rows" :key="m.c">
                    <div class="adb-tree-m" :class="{ 'is-open': open[m.c] }">
                        <div class="adb-tree-h" @click="open[m.c] = ! open[m.c]">
                            <svg class="adb-chev" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd"/></svg>
                            <div class="min-w-0">
                                <button type="button" class="adb-name" style="text-align: left; border-radius: .4rem; padding: 0 .25rem; margin: 0 -.25rem" :class="{ 'adb-sel': sel.master === m.c }" @click.stop="$wire.toggle('master', m.c)" x-text="m.l"></button>
                                <div class="adb-code" x-text="`${m.c} · ${m.n} ${agencyWord(m.n)}`"></div>
                            </div>
                            <div class="adb-minibar"><div class="adb-fill" :style="`width: ${m.p * 100 / max}%`"></div></div>
                            <div class="adb-n"><span x-text="fmt(m.a)"></span><small>{{ $hasCompanies ? 'emp.' : 'afil.' }}</small> · <span x-text="fmt(m.p)"></span><small>pers.</small></div>
                        </div>
                        <div x-show="open[m.c]" x-collapse.duration.250ms>
                            <div class="adb-tree-body">
                                <template x-for="c in m.ch" :key="m.c + '|' + (c.d ? '__direct' : c.c)">
                                    <div class="adb-tree-c" :class="{ 'is-open': open[m.c + '|' + c.c] }">
                                        <div class="adb-tree-row" @click="open[m.c + '|' + c.c] = ! open[m.c + '|' + c.c]">
                                            <svg class="adb-chev" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd"/></svg>
                                            <div class="min-w-0">
                                                <template x-if="c.d"><span class="adb-name" style="font-weight: 600" x-text="c.l"></span></template>
                                                <template x-if="! c.d"><button type="button" class="adb-name" style="text-align: left; border-radius: .4rem; padding: 0 .25rem; margin: 0 -.25rem" :class="{ 'adb-sel': sel.agency === c.c }" @click.stop="$wire.toggle('agency', c.c)" x-text="c.l"></button></template>
                                                <div class="adb-code" x-text="`${c.c} · ${c.ag.length} ${agentWord(c.ag.length)}`"></div>
                                            </div>
                                            <div class="adb-minibar"><div class="adb-fill" :style="`width: ${c.p * 100 / Math.max(1, m.p)}%`"></div></div>
                                            <div class="adb-n"><span x-text="fmt(c.a)"></span><small>{{ $hasCompanies ? 'emp.' : 'afil.' }}</small> · <span x-text="fmt(c.p)"></span><small>pers.</small></div>
                                        </div>
                                        <div x-show="open[m.c + '|' + c.c]" x-collapse.duration.200ms>
                                            <div class="adb-tree-agents">
                                                <template x-for="ag in c.ag" :key="m.c + '|' + c.c + '|' + (ag.i ?? 0)">
                                                    <div class="adb-tree-agent" :class="{ 'is-static': ag.i === null, 'adb-sel': ag.i !== null && sel.agent === ag.i }"
                                                        :role="ag.i !== null ? 'button' : null" @click="if (ag.i !== null) { $wire.toggle('agent', ag.i) }">
                                                        <span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap" x-text="ag.l"></span>
                                                        <span class="adb-n"><span x-text="fmt(ag.a)"></span><small>{{ $hasCompanies ? 'emp.' : 'afil.' }}</small> · <span x-text="fmt(ag.p)"></span><small>pers.</small></span>
                                                    </div>
                                                </template>
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>
                </template>
                <div class="adb-empty" x-show="rows.length === 0" x-cloak>Sin datos.</div>
            </div>
        </div>
    </div>
</x-filament-panels::page>
