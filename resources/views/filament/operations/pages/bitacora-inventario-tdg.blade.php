@php
    use App\Support\Farmadoc\FarmadocInventoryLogbook as Logbook;

    $logbook = $this->logbook();
    $kindOptions = Logbook::kindOptions();
    $kindStyle = [
        Logbook::KIND_DELIVERY => ['color' => '#2d89ca', 'icon' => '<path d="M3 7h11v8H3z"/><path d="M14 10h4l3 3v2h-7"/><circle cx="7" cy="17" r="1.6"/><circle cx="17" cy="17" r="1.6"/>'],
        Logbook::KIND_PRESCRIPTION => ['color' => '#7c3aed', 'icon' => '<path d="M7 3h7l4 4v14H7z"/><path d="M14 3v4h4"/><path d="M10 12h5M10 16h5"/>'],
        Logbook::KIND_TRANSFER => ['color' => '#0f9d8a', 'icon' => '<path d="M4 8h13l-3-3M20 16H7l3 3"/>'],
        Logbook::KIND_ORDER => ['color' => '#4f46e5', 'icon' => '<path d="M4 5h2l2 11h10l2-8H7"/><circle cx="10" cy="19" r="1.4"/><circle cx="17" cy="19" r="1.4"/>'],
        Logbook::KIND_ADJUSTMENT => ['color' => '#d97706', 'icon' => '<path d="M5 7h14M5 12h14M5 17h14"/><circle cx="9" cy="7" r="1.8"/><circle cx="15" cy="12" r="1.8"/><circle cx="8" cy="17" r="1.8"/>'],
        Logbook::KIND_SHORTAGE => ['color' => '#dc2626', 'icon' => '<path d="M12 4l9 16H3z"/><path d="M12 10v4M12 17h.01"/>'],
        Logbook::KIND_SALE => ['color' => '#64748b', 'icon' => '<path d="M5 4h14v16l-3-2-2 2-2-2-2 2-2-2-3 2z"/><path d="M9 9h6M9 13h6"/>'],
        Logbook::KIND_PURCHASE => ['color' => '#16a34a', 'icon' => '<path d="M4 8l8-4 8 4v8l-8 4-8-4z"/><path d="M4 8l8 4 8-4M12 12v8"/>'],
        Logbook::KIND_COUNT => ['color' => '#0891b2', 'icon' => '<path d="M9 4h6v3H9z"/><path d="M6 6h12v15H6z"/><path d="M9 12l2 2 4-4"/>'],
        Logbook::KIND_OTHER => ['color' => '#6b7280', 'icon' => '<circle cx="12" cy="12" r="8"/><path d="M12 8v4l3 2"/>'],
    ];
    $sourceLabel = ['farmadoc' => 'Kardex Farmadoc', 'integracorp' => 'IntegraCorp', 'ambos' => 'Farmadoc + IntegraCorp'];
    $q = fn (?float $value): string => $value === null ? '—' : Logbook::quantity($value);
@endphp

<x-filament-panels::page>
    <style>
        .tdg-lb { --lb-border: var(--gray-200); --lb-card: #fff; --lb-soft: var(--gray-50); --lb-muted: var(--gray-500); --lb-text: var(--gray-950); display: flex; flex-direction: column; gap: 16px; }
        .dark .tdg-lb { --lb-border: color-mix(in oklab, #fff 10%, transparent); --lb-card: var(--gray-900); --lb-soft: color-mix(in oklab, #fff 4%, transparent); --lb-muted: var(--gray-400); --lb-text: #fff; }
        .tdg-lb-card { background: var(--lb-card); border: 1px solid var(--lb-border); border-radius: 16px; }
        .tdg-lb-head { padding: 18px 20px; display: flex; flex-wrap: wrap; gap: 18px; align-items: center; justify-content: space-between; }
        .tdg-lb-title { font-size: 13px; color: var(--lb-muted); display: flex; flex-wrap: wrap; gap: 6px 12px; }
        .tdg-lb-stats { display: flex; flex-wrap: wrap; gap: 10px; }
        .tdg-lb-stat { min-width: 112px; padding: 10px 14px; border-radius: 12px; background: var(--lb-soft); border: 1px solid var(--lb-border); }
        .tdg-lb-stat b { display: block; font-size: 22px; line-height: 1.15; font-variant-numeric: tabular-nums; color: var(--lb-text); }
        .tdg-lb-stat span { font-size: 11px; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: var(--lb-muted); }
        .tdg-lb-mini { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); border-top: 1px solid var(--lb-border); }
        .tdg-lb-mini > div { padding: 12px 20px; border-inline-end: 1px solid var(--lb-border); }
        .tdg-lb-mini > div:last-child { border-inline-end: 0; }
        .tdg-lb-mini b { font-size: 17px; font-variant-numeric: tabular-nums; color: var(--lb-text); }
        .tdg-lb-mini span { display: block; font-size: 12px; color: var(--lb-muted); }
        .tdg-lb-alert { display: flex; gap: 12px; padding: 12px 16px; border-radius: 14px; border: 1px solid; font-size: 14px; }
        .tdg-lb-alert strong { display: block; }
        .tdg-lb-alert.danger { background: color-mix(in oklab, #dc2626 8%, transparent); border-color: color-mix(in oklab, #dc2626 35%, transparent); }
        .tdg-lb-alert.warning { background: color-mix(in oklab, #d97706 9%, transparent); border-color: color-mix(in oklab, #d97706 35%, transparent); }
        .tdg-lb-alert.info { background: color-mix(in oklab, #2d89ca 8%, transparent); border-color: color-mix(in oklab, #2d89ca 30%, transparent); }
        .tdg-lb-alert.ok { background: color-mix(in oklab, #16a34a 8%, transparent); border-color: color-mix(in oklab, #16a34a 30%, transparent); }
        .tdg-lb-filters { padding: 12px 16px; display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; }
        .tdg-lb-chips { display: flex; flex-wrap: wrap; gap: 6px; }
        .tdg-lb-chip { border: 1px solid var(--lb-border); background: var(--lb-card); color: var(--lb-text); border-radius: 999px; padding: 5px 12px; font-size: 13px; font-weight: 500; cursor: pointer; display: inline-flex; gap: 6px; align-items: center; }
        .tdg-lb-chip:hover { border-color: var(--primary-400); }
        .tdg-lb-chip[aria-pressed="true"] { background: var(--primary-600); border-color: var(--primary-600); color: #fff; }
        .tdg-lb-chip small { opacity: .75; font-variant-numeric: tabular-nums; }
        .tdg-lb-dates { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; font-size: 13px; color: var(--lb-muted); }
        .tdg-lb-dates input { border: 1px solid var(--lb-border); border-radius: 10px; padding: 5px 8px; background: var(--lb-card); color: var(--lb-text); font-size: 13px; }
        .tdg-lb-day { font-size: 12px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--lb-muted); margin: 6px 0 -4px 52px; }
        .tdg-lb-event { position: relative; display: grid; grid-template-columns: 40px minmax(0, 1fr); gap: 12px; }
        .tdg-lb-event::before { content: ''; position: absolute; left: 19px; top: 44px; bottom: -16px; width: 2px; background: var(--lb-border); }
        .tdg-lb-event:last-child::before { display: none; }
        .tdg-lb-dot { width: 40px; height: 40px; border-radius: 999px; display: flex; align-items: center; justify-content: center; color: #fff; z-index: 1; }
        .tdg-lb-body { padding: 14px 16px; display: flex; flex-direction: column; gap: 10px; }
        .tdg-lb-top { display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: flex-start; justify-content: space-between; }
        .tdg-lb-top h3 { font-size: 15px; font-weight: 600; color: var(--lb-text); margin: 0; }
        .tdg-lb-ref { font-size: 12px; color: var(--lb-muted); font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
        .tdg-lb-qty { text-align: right; font-variant-numeric: tabular-nums; }
        .tdg-lb-qty b { font-size: 20px; }
        .tdg-lb-qty .in { color: #16a34a; } .tdg-lb-qty .out { color: #dc2626; } .tdg-lb-qty .none { color: var(--lb-muted); font-size: 13px; font-weight: 500; }
        .tdg-lb-qty span { display: block; font-size: 12px; color: var(--lb-muted); }
        .tdg-lb-badges { display: flex; flex-wrap: wrap; gap: 6px; }
        .tdg-lb-badge { font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 999px; background: var(--lb-soft); border: 1px solid var(--lb-border); color: var(--lb-muted); }
        .tdg-lb-flag { font-size: 13px; padding: 8px 12px; border-radius: 10px; background: color-mix(in oklab, #d97706 10%, transparent); color: var(--lb-text); }
        .tdg-lb-details { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 6px 18px; margin: 0; }
        .tdg-lb-details div { min-width: 0; }
        .tdg-lb-details dt { font-size: 11px; font-weight: 600; letter-spacing: .03em; text-transform: uppercase; color: var(--lb-muted); }
        .tdg-lb-details dd { margin: 0; font-size: 13px; color: var(--lb-text); overflow-wrap: anywhere; }
        .tdg-lb-links { display: flex; flex-wrap: wrap; gap: 8px; }
        .tdg-lb-links a { font-size: 13px; font-weight: 600; color: var(--primary-600); text-decoration: none; }
        .dark .tdg-lb-links a { color: var(--primary-400); }
        .tdg-lb-links a:hover { text-decoration: underline; }
        .tdg-lb-proofs { display: flex; flex-wrap: wrap; gap: 10px; }
        .tdg-lb-proof { display: flex; gap: 10px; align-items: center; border: 1px solid var(--lb-border); border-radius: 12px; padding: 6px 10px 6px 6px; background: var(--lb-soft); cursor: pointer; text-align: left; color: var(--lb-text); }
        .tdg-lb-proof img { width: 56px; height: 56px; object-fit: cover; border-radius: 8px; background: var(--lb-border); }
        .tdg-lb-proof .file { width: 56px; height: 56px; border-radius: 8px; display: flex; align-items: center; justify-content: center; font-size: 11px; font-weight: 700; background: var(--lb-border); }
        .tdg-lb-proof small { display: block; font-size: 11px; color: var(--lb-muted); }
        .tdg-lb-empty { padding: 28px; text-align: center; color: var(--lb-muted); font-size: 14px; }
        .tdg-lb-box { position: fixed; inset: 0; z-index: 60; background: rgba(2, 6, 23, .82); display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 12px; padding: 24px; }
        .tdg-lb-box img { max-width: min(1100px, 100%); max-height: 80vh; border-radius: 12px; background: #fff; }
        .tdg-lb-box p { color: #fff; font-size: 14px; margin: 0; text-align: center; }
        .tdg-lb-box a, .tdg-lb-box button { color: #fff; font-size: 14px; font-weight: 600; }
        .tdg-lb-days { display: flex; flex-direction: column; gap: 16px; list-style: none; margin: 0; padding: 0; }
        .tdg-lb-days > li > ol { display: flex; flex-direction: column; gap: 16px; list-style: none; margin: 0; padding: 0; }
        .tdg-lb-days .tdg-lb-day { margin-bottom: 10px; }
        .tdg-lb-sk { border-radius: 10px; background: linear-gradient(90deg, var(--lb-soft) 0%, var(--lb-border) 50%, var(--lb-soft) 100%); background-size: 200% 100%; animation: tdg-lb-sk 1.2s ease-in-out infinite; }
        @keyframes tdg-lb-sk { from { background-position: 200% 0; } to { background-position: -200% 0; } }
        @media (prefers-reduced-motion: reduce) { .tdg-lb-sk { animation: none; } }
        @media (max-width: 640px) { .tdg-lb-day { margin-left: 0; } .tdg-lb-event { grid-template-columns: 32px minmax(0, 1fr); } .tdg-lb-dot { width: 32px; height: 32px; } .tdg-lb-event::before { left: 15px; } }
    </style>

    @if (! $this->ready)
        {{-- Carga diferida: la página aparece al instante y la bitácora llega en la segunda petición. --}}
        <div class="tdg-lb" wire:init="loadLogbook" aria-busy="true" aria-live="polite">
            <section class="tdg-lb-card" aria-label="Cargando resumen">
                <div class="tdg-lb-head">
                    <div style="display: flex; flex-direction: column; gap: 8px">
                        <div class="tdg-lb-sk" style="width: 260px; max-width: 60vw; height: 14px"></div>
                        <div style="display: inline-flex; gap: 8px; align-items: center; font-size: 14px; color: var(--lb-muted)">
                            <x-filament::loading-indicator class="h-5 w-5" /> Armando la bitácora con el kardex de Farmadoc y lo registrado en IntegraCorp…
                        </div>
                    </div>
                    <div class="tdg-lb-stats">
                        @foreach (['Existencia', 'Disponible', 'Reservado'] as $label)
                            <div class="tdg-lb-stat"><span>{{ $label }}</span><div class="tdg-lb-sk" style="height: 24px; margin-top: 4px"></div></div>
                        @endforeach
                    </div>
                </div>
            </section>
            <div class="tdg-lb-sk" style="height: 52px; border-radius: 14px"></div>
            @foreach (range(1, 3) as $i)
                <div class="tdg-lb-event">
                    <span class="tdg-lb-dot tdg-lb-sk" aria-hidden="true"></span>
                    <div class="tdg-lb-card tdg-lb-body">
                        <div class="tdg-lb-sk" style="width: 45%; height: 16px"></div>
                        <div class="tdg-lb-sk" style="width: 80%; height: 12px"></div>
                        <div class="tdg-lb-sk" style="width: 65%; height: 12px"></div>
                    </div>
                </div>
            @endforeach
        </div>
    @else
    @php
        $initialKind = array_key_exists($this->kind, $kindOptions) ? $this->kind : '';
        $eventDay = fn (array $event): ?string => $event['at'] !== null ? \Illuminate\Support\Carbon::parse($event['at'])->timezone(config('app.timezone'))->toDateString() : null;
        $index = $logbook === null ? [] : array_map(fn (array $event): array => [$event['kind'], $eventDay($event)], $logbook['events']);
        $initialEmpty = $initialKind !== '' && ! in_array($initialKind, array_column($index, 0), true);
    @endphp
    <div class="tdg-lb"
        x-data="{
            box: null,
            kind: @js($initialKind),
            from: '',
            until: '',
            ev: @js($index),
            pdfBase: @js($this->pdfUrl()),
            match(k, d) {
                if (this.kind !== '' && k !== this.kind) return false;
                if ((this.from || this.until) && ! d) return false;
                return (! this.from || d >= this.from) && (! this.until || d <= this.until);
            },
            get visible() { return this.ev.filter((e) => this.match(e[0], e[1])).length },
            get filtered() { return this.kind !== '' || this.from !== '' || this.until !== '' },
            setKind(k) { this.kind = k; this.$wire.$set('kind', k, false) },
            clear() { this.from = ''; this.until = ''; this.setKind('') },
            pdf() {
                const url = new URL(this.pdfBase, window.location.origin);
                if (this.kind) url.searchParams.set('tipo', this.kind);
                if (this.from) url.searchParams.set('desde', this.from);
                if (this.until) url.searchParams.set('hasta', this.until);
                window.open(url.toString(), '_blank', 'noopener');
            },
        }"
        x-on:keydown.escape.window="box = null"
        x-on:tdg-logbook-pdf.window="pdf()">
        @if ($logbook === null)
            <div class="tdg-lb-card tdg-lb-empty">
                <p style="font-size: 15px; font-weight: 600; color: var(--lb-text)">No se puede mostrar la bitácora</p>
                <p>{{ $this->problem() }}</p>
            </div>
        @else
            @php
                $product = $logbook['product'];
                $summary = $logbook['summary'];
                $kardex = $logbook['kardex'];
                $counts = $this->kindCounts();
                $total = count($logbook['events']);
                $days = [];

                foreach ($logbook['events'] as $event) {
                    $label = $event['date'] ?? 'Sin fecha';

                    if ($days === [] || $days[array_key_last($days)]['label'] !== $label) {
                        $days[] = ['label' => $label, 'events' => []];
                    }

                    $days[array_key_last($days)]['events'][] = $event;
                }
            @endphp
            {{-- Encabezado: qué producto es y cuánto hay hoy. --}}
            <section class="tdg-lb-card" aria-label="Resumen del medicamento">
                <div class="tdg-lb-head">
                    <div class="tdg-lb-title">
                        @if ($product['code'])<span>Cód. {{ $product['code'] }}</span>@endif
                        @if ($product['ingredients'])<span>{{ $product['ingredients'] }}</span>@endif
                        @if ($product['category'])<span>{{ $product['category'] }}</span>@endif
                        <span>Inventario #{{ $product['inventory_id'] }}</span>
                    </div>
                    <div class="tdg-lb-stats">
                        <div class="tdg-lb-stat"><span>Existencia</span><b>{{ $q($product['quantity']) }}</b></div>
                        <div class="tdg-lb-stat"><span>Disponible</span><b>{{ $q($product['available']) }}</b></div>
                        <div class="tdg-lb-stat"><span>Reservado</span><b>{{ $q($product['reserved']) }}</b></div>
                    </div>
                </div>
                <div class="tdg-lb-mini">
                    <div><b style="color:#16a34a">+{{ Logbook::quantity((float) $summary['in']) }}</b><span>Entradas en el kardex</span></div>
                    <div><b style="color:#dc2626">−{{ Logbook::quantity((float) $summary['out']) }}</b><span>Salidas en el kardex</span></div>
                    <div><b>{{ Logbook::quantity((float) $summary['delivered']) }}</b><span>Entregado a {{ $summary['patients'] }} {{ $summary['patients'] === 1 ? 'paciente' : 'pacientes' }}</span></div>
                    <div><b>{{ $summary['prescriptions'] }}</b><span>Recetas · {{ $summary['pending_prescriptions'] }} sin entregar</span></div>
                    <div><b>{{ $summary['shortages'] }}</b><span>Faltas registradas</span></div>
                    <div>
                        @if ($kardex['available'])
                            <b style="color: {{ $kardex['balanced'] ? '#16a34a' : '#dc2626' }}">{{ $kardex['balanced'] ? 'Cuadra' : 'No cuadra' }}</b>
                            <span>Kardex · {{ $kardex['count'] }} movimientos</span>
                        @else
                            <b style="color: var(--lb-muted)">Sin kardex</b><span>Solo datos de IntegraCorp</span>
                        @endif
                    </div>
                </div>
            </section>

            {{-- Alertas de cuadre: lo que hay que revisar, primero. --}}
            @if ($logbook['alerts'] === [])
                <div class="tdg-lb-alert ok" role="status">
                    <span aria-hidden="true">✓</span>
                    <div><strong>Todo cuadra</strong>El kardex de Farmadoc coincide con la existencia y con lo registrado en IntegraCorp.</div>
                </div>
            @else
                <div style="display: flex; flex-direction: column; gap: 8px" role="list" aria-label="Alertas">
                    @foreach ($logbook['alerts'] as $alert)
                        <div class="tdg-lb-alert {{ $alert['level'] }}" role="listitem">
                            <span aria-hidden="true">{{ $alert['level'] === 'danger' ? '⛔' : ($alert['level'] === 'warning' ? '⚠️' : 'ℹ️') }}</span>
                            <div><strong>{{ $alert['title'] }}</strong>{{ $alert['detail'] }}</div>
                        </div>
                    @endforeach
                </div>
            @endif

            {{-- Filtros: por tipo y por fechas. Se aplican en el navegador, al instante. --}}
            <section class="tdg-lb-card tdg-lb-filters" aria-label="Filtros">
                <div class="tdg-lb-chips" role="group" aria-label="Tipo de evento">
                    <button type="button" class="tdg-lb-chip" aria-pressed="{{ $initialKind === '' ? 'true' : 'false' }}" x-bind:aria-pressed="kind === '' ? 'true' : 'false'" x-on:click="setKind('')">Todo <small>{{ $total }}</small></button>
                    @foreach ($kindOptions as $value => $label)
                        @if (($counts[$value] ?? 0) > 0)
                            <button type="button" class="tdg-lb-chip" aria-pressed="{{ $initialKind === $value ? 'true' : 'false' }}" x-bind:aria-pressed="kind === @js($value) ? 'true' : 'false'" x-on:click="setKind(@js($value))">
                                <span aria-hidden="true" style="width: 8px; height: 8px; border-radius: 999px; background: {{ $kindStyle[$value]['color'] }}"></span>
                                {{ $label }} <small>{{ $counts[$value] }}</small>
                            </button>
                        @endif
                    @endforeach
                </div>
                <div class="tdg-lb-dates">
                    <label>Desde <input type="date" x-model="from" max="{{ now()->toDateString() }}"></label>
                    <label>Hasta <input type="date" x-model="until" max="{{ now()->toDateString() }}"></label>
                    <button type="button" class="tdg-lb-chip" x-show="filtered" x-cloak x-on:click="clear()">Quitar filtros</button>
                    {{-- Sin display en línea: le ganaría al estilo con que Livewire oculta wire:loading. «Actualizar» corre por mountAction. --}}
                    <span wire:loading.inline-flex wire:target="mountAction,refreshLogbook" style="gap: 6px; align-items: center">
                        <x-filament::loading-indicator class="h-4 w-4" /> Actualizando con Farmadoc…
                    </span>
                </div>
            </section>

            {{-- Línea de tiempo, agrupada por día. --}}
            @if ($total === 0)
                <div class="tdg-lb-card tdg-lb-empty">Este medicamento todavía no tiene movimientos registrados.</div>
            @else
                <div class="tdg-lb-card tdg-lb-empty" x-show="visible === 0" @if (! $initialEmpty) style="display: none" @endif>
                    No hay eventos con estos filtros. <button type="button" class="tdg-lb-chip" style="margin-left: 6px" x-on:click="clear()">Quitar filtros</button>
                </div>
                <ol class="tdg-lb-days" aria-label="Historia del medicamento">
                    @foreach ($days as $day)
                        @php($dayIndex = array_map(fn (array $event): array => [$event['kind'], $eventDay($event)], $day['events']))
                        <li wire:key="lb-day-{{ $loop->index }}-{{ $day['label'] }}" x-show="@js($dayIndex).some((e) => match(e[0], e[1]))" @if ($initialKind !== '' && ! in_array($initialKind, array_column($dayIndex, 0), true)) style="display: none" @endif>
                            <div class="tdg-lb-day" aria-hidden="true">{{ $day['label'] }}</div>
                            <ol>
                            @foreach ($day['events'] as $event)
                                @php($style = $kindStyle[$event['kind']] ?? $kindStyle[Logbook::KIND_OTHER])
                                <li class="tdg-lb-event" wire:key="lb-{{ $event['id'] }}" x-show="match(@js($event['kind']), @js($eventDay($event)))" @if ($initialKind !== '' && $event['kind'] !== $initialKind) style="display: none" @endif>
                                    <span class="tdg-lb-dot" style="background: {{ $style['color'] }}" aria-hidden="true">
                                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">{!! $style['icon'] !!}</svg>
                                    </span>
                                    <article class="tdg-lb-card tdg-lb-body">
                                        <div class="tdg-lb-top">
                                            <div style="min-width: 0">
                                                <h3>{{ $event['title'] }}</h3>
                                                <div class="tdg-lb-ref">{{ $event['time'] }}@if ($event['subtitle']) · {{ $event['subtitle'] }}@endif</div>
                                            </div>
                                            <div class="tdg-lb-qty">
                                                @if ($event['quantity'] !== null)
                                                    <b class="{{ $event['quantity'] >= 0 ? 'in' : 'out' }}">{{ Logbook::signed((float) $event['quantity']) }}</b>
                                                    <span>Queda {{ Logbook::quantity((float) $event['balance']) }}</span>
                                                @elseif ($event['pending'] !== null)
                                                    <b class="none">{{ Logbook::signed((float) $event['pending']) }}</b>
                                                    <span>sin movimiento en el kardex</span>
                                                @else
                                                    <b class="none">No mueve existencia</b>
                                                @endif
                                            </div>
                                        </div>

                                        <div class="tdg-lb-badges">
                                            <span class="tdg-lb-badge" style="color: {{ $style['color'] }}">{{ $event['kind_label'] }}</span>
                                            <span class="tdg-lb-badge">{{ $sourceLabel[$event['source']] ?? $event['source'] }}</span>
                                        </div>

                                        @if ($event['flag'])
                                            <div class="tdg-lb-flag" role="note">⚠️ {{ $event['flag'] }}</div>
                                        @endif

                                        @if ($event['details'] !== [])
                                            <dl class="tdg-lb-details">
                                                @foreach ($event['details'] as $label => $value)
                                                    <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                                                @endforeach
                                            </dl>
                                        @endif

                                        @if ($event['proofs'] !== [])
                                            <div class="tdg-lb-proofs" aria-label="Comprobantes de entrega">
                                                @foreach ($event['proofs'] as $proof)
                                                    @if ($proof['is_image'] && $proof['url'])
                                                        <button type="button" class="tdg-lb-proof" x-on:click="box = @js(['src' => $proof['url'], 'title' => $proof['name'].($proof['uploaded_at'] ? ' · '.$proof['uploaded_at'] : '').($proof['uploaded_by'] ? ' · '.$proof['uploaded_by'] : '')])">
                                                            <img src="{{ $proof['url'] }}" alt="{{ $proof['name'] }}" loading="lazy">
                                                            <span>{{ $proof['name'] }}<small>{{ $proof['uploaded_at'] }}@if ($proof['uploaded_by']) · {{ $proof['uploaded_by'] }}@endif</small><small>Toque para ampliar</small></span>
                                                        </button>
                                                    @elseif ($proof['url'])
                                                        <a class="tdg-lb-proof" href="{{ $proof['url'] }}" target="_blank" rel="noopener">
                                                            <span class="file">{{ $proof['type'] ?? 'DOC' }}</span>
                                                            <span>{{ $proof['name'] }}<small>{{ $proof['uploaded_at'] }}@if ($proof['uploaded_by']) · {{ $proof['uploaded_by'] }}@endif</small><small>Abrir documento</small></span>
                                                        </a>
                                                    @endif
                                                @endforeach
                                            </div>
                                        @endif

                                        @if ($event['links'] !== [])
                                            <div class="tdg-lb-links">
                                                @foreach ($event['links'] as $link)
                                                    <a href="{{ $link['url'] }}" target="_blank" rel="noopener">{{ $link['label'] }} ↗</a>
                                                @endforeach
                                            </div>
                                        @endif
                                    </article>
                                </li>
                            @endforeach
                            </ol>
                        </li>
                    @endforeach
                </ol>
            @endif

            <p style="font-size: 12px; color: var(--lb-muted); margin: 0">
                Fuentes: kardex de Farmadoc{{ $kardex['available'] ? ' ('.$kardex['shown'].' de '.$kardex['count'].' movimientos)' : ' (no disponible)' }} y registros de IntegraCorp.
                Consultado {{ \Illuminate\Support\Carbon::parse($logbook['generated_at'])->format('d/m/Y h:i a') }}.
            </p>
        @endif

        {{-- Comprobante ampliado. --}}
        <template x-if="box">
            <div class="tdg-lb-box" role="dialog" aria-modal="true" aria-label="Comprobante de entrega" x-on:click.self="box = null">
                <img :src="box.src" :alt="box.title">
                <p x-text="box.title"></p>
                <div style="display: flex; gap: 18px">
                    <a :href="box.src" target="_blank" rel="noopener">Abrir en otra pestaña ↗</a>
                    <button type="button" x-on:click="box = null">Cerrar ✕</button>
                </div>
            </div>
        </template>
    </div>
    @endif
</x-filament-panels::page>
