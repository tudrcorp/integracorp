<x-filament-panels::page>
    <style>
        .crm-ges {
            --g-line: #d3deeb; --g-panel: #ffffff; --g-soft: #eef3f8; --g-text: #122033; --g-muted: #5a6e84;
            --g-accent: #052f60; --g-accent-2: #2d89ca; --g-ok: #0d7a48; --g-ok-bg: #e2f3e9; --g-warn: #9a5b00; --g-warn-bg: #fcefd8;
            --g-bad: #b42318; --g-bad-bg: #fde7e4; --g-sel: #eaf3fc;
            display: grid; gap: 16px; color: var(--g-text); font-size: 13px;
        }
        .dark .crm-ges {
            --g-line: rgb(51 65 85); --g-panel: rgb(15 23 42); --g-soft: rgb(23 34 56); --g-text: rgb(238 242 247); --g-muted: rgb(154 171 191);
            --g-accent: rgb(140 200 245); --g-accent-2: rgb(94 164 214); --g-ok: #86efac; --g-ok-bg: rgb(15 44 28); --g-warn: #fcd34d; --g-warn-bg: rgb(53 39 8);
            --g-bad: #fda4af; --g-bad-bg: rgb(58 19 22); --g-sel: rgb(23 37 64);
        }
        .crm-ges-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; }
        .crm-ges-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .crm-ges-seg { display: inline-flex; flex-wrap: wrap; gap: 4px; padding: 3px; border: 1px solid var(--g-line); border-radius: 999px; background: var(--g-panel); }
        .crm-ges-seg button { border: 0; background: none; color: var(--g-muted); border-radius: 999px; padding: 5px 12px; font-weight: 600; cursor: pointer; font-size: 12.5px; }
        .crm-ges-seg button:hover { color: var(--g-text); }
        .crm-ges-btn { display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--g-line); background: var(--g-panel); color: var(--g-text); border-radius: 10px; padding: 6px 11px; font-weight: 600; font-size: 12.5px; cursor: pointer; text-decoration: none; }
        .crm-ges-btn:hover { background: var(--g-soft); }
        .crm-ges-btn[disabled] { opacity: .6; cursor: progress; }
        .crm-ges-btn:focus-visible, .crm-ges-seg button:focus-visible, .crm-ges-table tbody tr:focus-visible { outline: 2px solid var(--g-accent-2); outline-offset: 2px; }
        .crm-ges input[type=date], .crm-ges select { border: 1px solid var(--g-line); background: var(--g-panel); color: var(--g-text); border-radius: 10px; padding: 5px 9px; font-size: 12.5px; }
        .crm-ges-note { border-radius: 12px; padding: 10px 12px; background: var(--g-warn-bg); color: var(--g-warn); font-size: 12.5px; }
        .crm-ges-kpis { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; }
        .crm-ges-kpi { border: 1px solid var(--g-line); background: var(--g-panel); border-radius: 14px; padding: 12px 14px; }
        .crm-ges-kpi b { display: block; font-size: 22px; font-weight: 700; letter-spacing: -0.02em; }
        .crm-ges-kpi span { color: var(--g-muted); font-size: 12px; }
        .crm-ges-card { border: 1px solid var(--g-line); background: var(--g-panel); border-radius: 16px; overflow: hidden; }
        .crm-ges-card > header { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; padding: 12px 14px; border-bottom: 1px solid var(--g-line); }
        .crm-ges-card > header h3 { margin: 0; font-size: 14px; font-weight: 700; }
        .crm-ges-scroll { overflow-x: auto; }
        .crm-ges-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
        .crm-ges-table th { text-align: right; font-weight: 600; color: var(--g-muted); padding: 8px 10px; border-bottom: 1px solid var(--g-line); white-space: nowrap; background: var(--g-soft); }
        .crm-ges-table th:first-child, .crm-ges-table td:first-child { text-align: left; position: sticky; left: 0; background: var(--g-panel); }
        .crm-ges-table th:first-child { background: var(--g-soft); }
        .crm-ges-table td { text-align: right; padding: 8px 10px; border-bottom: 1px solid var(--g-line); white-space: nowrap; font-variant-numeric: tabular-nums; }
        .crm-ges-table tbody tr { cursor: pointer; }
        .crm-ges-table tbody tr:hover td { background: var(--g-soft); }
        .crm-ges-table tbody tr.is-sel td { background: var(--g-sel); }
        .crm-ges-table tfoot td { font-weight: 700; background: var(--g-soft); }
        .crm-ges-table .sub { display: block; color: var(--g-muted); font-size: 11px; font-weight: 400; }
        .crm-ges-pill { display: inline-flex; align-items: center; padding: 1px 8px; border-radius: 999px; font-size: 11.5px; font-weight: 600; background: var(--g-soft); }
        .crm-ges-pill.ok { background: var(--g-ok-bg); color: var(--g-ok); }
        .crm-ges-pill.warn { background: var(--g-warn-bg); color: var(--g-warn); }
        .crm-ges-pill.bad { background: var(--g-bad-bg); color: var(--g-bad); }
        .crm-ges-groups { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 10px; padding: 14px; }
        .crm-ges-group { border: 1px solid var(--g-line); border-radius: 12px; padding: 10px 12px; }
        .crm-ges-group h4 { margin: 0 0 6px; font-size: 11.5px; text-transform: uppercase; letter-spacing: .05em; color: var(--g-muted); }
        .crm-ges-group dl { margin: 0; display: grid; grid-template-columns: 1fr auto; gap: 4px 10px; }
        .crm-ges-group dt { color: var(--g-muted); }
        .crm-ges-group dd { margin: 0; font-weight: 600; text-align: right; font-variant-numeric: tabular-nums; }
        .crm-ges-tl { list-style: none; margin: 0; padding: 6px 14px 14px; }
        .crm-ges-tl li { display: grid; grid-template-columns: 74px 14px 1fr; gap: 10px; padding: 8px 0; border-bottom: 1px dashed var(--g-line); }
        .crm-ges-tl time { color: var(--g-muted); font-variant-numeric: tabular-nums; font-size: 12px; text-align: right; }
        .crm-ges-tl .dot { width: 10px; height: 10px; border-radius: 999px; margin-top: 4px; background: var(--g-accent-2); }
        .crm-ges-tl .dot.estado { background: var(--g-muted); }
        .crm-ges-tl .dot.aviso { background: var(--g-warn); }
        .crm-ges-tl .dot.mensaje { background: var(--g-ok); }
        .crm-ges-tl .what { font-weight: 600; }
        .crm-ges-tl .det { color: var(--g-muted); font-size: 12px; overflow-wrap: anywhere; }
        .crm-ges-tl .day { display: block; padding: 10px 0 2px; font-size: 11.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--g-muted); border: 0; }
        .crm-ges-empty { padding: 28px 14px; text-align: center; color: var(--g-muted); }
        .crm-ges details summary { cursor: pointer; font-weight: 600; }
        @media (max-width: 640px) { .crm-ges-tl li { grid-template-columns: 58px 12px 1fr; } }
    </style>

    @php
        $team = $report['team'];
        $since = $report['presence_since'] ? \Illuminate\Support\Carbon::parse($report['presence_since'])->timezone(\App\Support\CrmInbox\Audit\CrmAuditCase::TIMEZONE) : null;
        $tracking = $since === null || $since->getTimestamp() > $report['from'];
        $dur = fn (?int $s): string => \App\Filament\Business\Pages\GestionAnalistasWhatsapp::duration($s);
        $hrs = fn (int $s): string => \App\Filament\Business\Pages\GestionAnalistasWhatsapp::hours($s);
        $pct = fn (?int $v): string => $v === null ? '—' : $v.' %';
    @endphp

    <div class="crm-ges" wire:loading.class="opacity-70">
        <div class="crm-ges-bar">
            <div class="crm-ges-row">
                <div class="crm-ges-seg" role="group" aria-label="Periodo">
                    @foreach (['hoy' => 'Hoy', 'ayer' => 'Ayer', '7d' => '7 días', '30d' => '30 días', 'mes' => 'Este mes', 'mes_anterior' => 'Mes anterior'] as $key => $label)
                        <button type="button" wire:click="preset('{{ $key }}')">{{ $label }}</button>
                    @endforeach
                </div>
                <label class="crm-ges-row">Desde <input type="date" wire:model.change="from" max="{{ now()->format('Y-m-d') }}"></label>
                <label class="crm-ges-row">Hasta <input type="date" wire:model.change="to" max="{{ now()->format('Y-m-d') }}"></label>
                <select wire:model.live="inbox" aria-label="Bandeja">
                    @foreach ($inboxes as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="crm-ges-row">
                <button type="button" class="crm-ges-btn" wire:click="exportXlsx" wire:loading.attr="disabled" wire:target="exportXlsx">
                    <x-filament::icon icon="heroicon-m-table-cells" class="h-4 w-4" />
                    <span wire:loading.remove wire:target="exportXlsx">Excel</span><span wire:loading wire:target="exportXlsx">Generando…</span>
                </button>
                <a class="crm-ges-btn" href="{{ $auditUrl }}" wire:navigate><x-filament::icon icon="heroicon-m-shield-check" class="h-4 w-4" /> Auditoría de casos</a>
            </div>
        </div>

        <p style="margin:0;color:var(--g-muted)">{{ $period }} · {{ $inboxes[$this->inbox] ?? 'Todas las bandejas' }} · {{ $team['analysts'] }} {{ $team['analysts'] === 1 ? 'analista' : 'analistas' }} con actividad. Pulse un analista para ver su detalle y su línea de tiempo.</p>

        @if ($tracking)
            <div class="crm-ges-note">
                Las horas por estado (disponible, ocupado, ausente) y la reacción a los avisos se registran desde {{ $since ? $since->format('d/m/Y h:i A') : 'este despliegue' }}. Antes de eso solo hay casos, derivaciones, traspasos y mensajes.
            </div>
        @endif

        <div class="crm-ges-kpis">
            <div class="crm-ges-kpi"><b>{{ $team['attended'] }}</b><span>Casos atendidos</span></div>
            <div class="crm-ges-kpi"><b>{{ $team['derived'] }}</b><span>Derivados ({{ $team['moved_out'] }} a otra área · {{ $team['relays_out'] }} traspasos)</span></div>
            <div class="crm-ges-kpi"><b>{{ $team['finished'] }}</b><span>Finalizados con resultado</span></div>
            <div class="crm-ges-kpi"><b>{{ $pct($team['conversion']) }}</b><span>Conversión ({{ $team['won'] }} ganados)</span></div>
            <div class="crm-ges-kpi"><b>{{ $team['messages'] }}</b><span>Mensajes a clientes</span></div>
            <div class="crm-ges-kpi"><b>{{ $team['alerts_missed'] }}</b><span>Avisos que nadie tomó · {{ $pct($team['alert_take_rate']) }} tomados desde el aviso</span></div>
            <div class="crm-ges-kpi"><b>{{ $hrs($team['connected_seconds']) }}</b><span>Conectados (disponible + ocupado)</span></div>
            <div class="crm-ges-kpi"><b>{{ $team['per_hour'] ?? '—' }}</b><span>Casos por hora conectada</span></div>
        </div>

        <section class="crm-ges-card" aria-label="Ranking de analistas">
            <header>
                <h3>Analistas</h3>
                <span style="color:var(--g-muted);font-size:12px">Atendidos = tomados + traspasos recibidos. Derivados = a otra área + traspasos enviados.</span>
            </header>
            @if ($report['analysts'] === [])
                <div class="crm-ges-empty">Sin actividad de analistas en este periodo.</div>
            @else
                <div class="crm-ges-scroll">
                    <table class="crm-ges-table">
                        <thead>
                            <tr>
                                <th>Analista</th>
                                <th>Atendidos</th>
                                <th>Desde aviso</th>
                                <th>Asignados</th>
                                <th>Derivados</th>
                                <th>Finalizados</th>
                                <th>Al bot</th>
                                <th>Conversión</th>
                                <th>Mensajes</th>
                                <th>1.ª respuesta</th>
                                <th>Duración</th>
                                <th>Avisos</th>
                                <th>Dejados pasar</th>
                                <th>Reacción</th>
                                <th>Conectado</th>
                                <th>Ausente</th>
                                <th>Casos/h</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report['analysts'] as $row)
                                <tr wire:key="ges-row-{{ $row['id'] }}" @class(['is-sel' => $this->analyst === $row['id']]) tabindex="0"
                                    wire:click="selectAnalyst({{ $row['id'] }})" x-on:keydown.enter="$wire.selectAnalyst({{ $row['id'] }})">
                                    <td><b>{{ $row['name'] }}</b></td>
                                    <td>{{ $row['attended'] }}<span class="sub">{{ $row['taken'] }} tomados · {{ $row['relays_in'] }} recibidos</span></td>
                                    <td>{{ $row['taken_from_alert'] }}</td>
                                    <td>{{ $row['assigned_received'] }}</td>
                                    <td>{{ $row['derived'] }}<span class="sub">{{ $row['moved_out'] }} área · {{ $row['relays_out'] }} traspaso</span></td>
                                    <td>{{ $row['finished'] }}</td>
                                    <td>{{ $row['released'] }}</td>
                                    <td>{{ $pct($row['conversion']) }}</td>
                                    <td>{{ $row['messages'] }}@if ($row['failed'] > 0)<span class="sub" style="color:var(--g-bad)">{{ $row['failed'] }} fallidos</span>@endif</td>
                                    <td>{{ $dur($row['first_reply_median']) }}</td>
                                    <td>{{ $dur($row['handle_median']) }}</td>
                                    <td>{{ $row['alerts_shown'] }}<span class="sub">{{ $row['alerts_snoozed'] }} pospuestos</span></td>
                                    <td>@if ($row['alerts_missed'] > 0)<span class="crm-ges-pill warn">{{ $row['alerts_missed'] }}</span>@else 0 @endif<span class="sub">{{ $row['alerts_taken_by_other'] }} los tomó otro</span></td>
                                    <td>{{ $dur($row['reaction_median']) }}</td>
                                    <td>{{ $hrs($row['connected_seconds']) }}</td>
                                    <td>{{ $hrs($row['away_seconds']) }}</td>
                                    <td>{{ $row['per_hour'] ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <td>{{ $team['name'] }}</td>
                                <td>{{ $team['attended'] }}</td>
                                <td>{{ $team['taken_from_alert'] }}</td>
                                <td>{{ $team['assigned_received'] }}</td>
                                <td>{{ $team['derived'] }}</td>
                                <td>{{ $team['finished'] }}</td>
                                <td>{{ $team['released'] }}</td>
                                <td>{{ $pct($team['conversion']) }}</td>
                                <td>{{ $team['messages'] }}</td>
                                <td>—</td>
                                <td>—</td>
                                <td>{{ $team['alerts_shown'] }}</td>
                                <td>{{ $team['alerts_missed'] }}</td>
                                <td>—</td>
                                <td>{{ $hrs($team['connected_seconds']) }}</td>
                                <td>{{ $hrs($team['away_seconds']) }}</td>
                                <td>{{ $team['per_hour'] ?? '—' }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </section>

        @if ($selected)
            <section class="crm-ges-card" aria-label="Detalle de {{ $selected['name'] }}" x-init="$el.scrollIntoView({ behavior: 'smooth', block: 'start' })">
                <header>
                    <h3>{{ $selected['name'] }} · {{ $period }}</h3>
                    <div class="crm-ges-row">
                        <button type="button" class="crm-ges-btn" wire:click="exportAnalystPdf" wire:loading.attr="disabled" wire:target="exportAnalystPdf">
                            <x-filament::icon icon="heroicon-m-document-arrow-down" class="h-4 w-4" />
                            <span wire:loading.remove wire:target="exportAnalystPdf">PDF con línea de tiempo</span><span wire:loading wire:target="exportAnalystPdf">Generando…</span>
                        </button>
                        <button type="button" class="crm-ges-btn" wire:click="selectAnalyst(null)">Cerrar</button>
                    </div>
                </header>

                <div class="crm-ges-groups">
                    <div class="crm-ges-group">
                        <h4>Atendidos</h4>
                        <dl>
                            <dt>Casos tomados</dt><dd>{{ $selected['taken'] }}</dd>
                            <dt>Tomados desde el aviso</dt><dd>{{ $selected['taken_from_alert'] }}</dd>
                            <dt>Recibidos por traspaso</dt><dd>{{ $selected['relays_in'] }}</dd>
                            <dt>Asignados por un supervisor</dt><dd>{{ $selected['assigned_received'] }}</dd>
                            <dt>Casos a los que escribió</dt><dd>{{ $selected['messaged_cases'] }}</dd>
                        </dl>
                    </div>
                    <div class="crm-ges-group">
                        <h4>Derivados</h4>
                        <dl>
                            <dt>A otra área</dt><dd>{{ $selected['moved_out'] }}</dd>
                            @foreach ($selected['moved_to'] as $area => $count)
                                <dt>&nbsp;&nbsp;→ {{ $area }}</dt><dd>{{ $count }}</dd>
                            @endforeach
                            <dt>Traspasados a compañeros</dt><dd>{{ $selected['relays_out'] }}</dd>
                            <dt>Casos que asignó</dt><dd>{{ $selected['assigned_given'] }}</dd>
                        </dl>
                    </div>
                    <div class="crm-ges-group">
                        <h4>Cierre</h4>
                        <dl>
                            <dt>Finalizados</dt><dd>{{ $selected['finished'] }}</dd>
                            <dt>Devueltos al bot</dt><dd>{{ $selected['released'] }}</dd>
                            <dt>Cerrados sin atender</dt><dd>{{ $selected['closed'] }}</dd>
                            <dt>Cierres forzados</dt><dd>{{ $selected['force_closed'] }}</dd>
                            <dt>Ganados · conversión</dt><dd>{{ $selected['won'] }} · {{ $pct($selected['conversion']) }}</dd>
                            @foreach ($selected['outcomes'] as $label => $count)
                                <dt>&nbsp;&nbsp;{{ $label }}</dt><dd>{{ $count }}</dd>
                            @endforeach
                        </dl>
                    </div>
                    <div class="crm-ges-group">
                        <h4>Avisos</h4>
                        <dl>
                            <dt>Se le mostraron</dt><dd>{{ $selected['alerts_shown'] }}</dd>
                            <dt>Tomados desde el aviso</dt><dd>{{ $selected['taken_from_alert'] }} · {{ $pct($selected['alert_take_rate']) }}</dd>
                            <dt>Pospuestos</dt><dd>{{ $selected['alerts_snoozed'] }}</dd>
                            <dt>Abiertos sin tomar</dt><dd>{{ $selected['alerts_opened'] }}</dd>
                            <dt>Dejados pasar (nadie lo tomó)</dt><dd>{{ $selected['alerts_missed'] }}</dd>
                            <dt>Los tomó otro compañero</dt><dd>{{ $selected['alerts_taken_by_other'] }}</dd>
                            <dt>Descartó aviso de espera</dt><dd>{{ $selected['alerts_dismissed'] }}</dd>
                            <dt>Reacción (mediana)</dt><dd>{{ $dur($selected['reaction_median']) }}</dd>
                        </dl>
                    </div>
                    <div class="crm-ges-group">
                        <h4>Tiempos y calidad</h4>
                        <dl>
                            <dt>1.ª respuesta (mediana)</dt><dd>{{ $dur($selected['first_reply_median']) }}</dd>
                            <dt>Duración de la atención</dt><dd>{{ $dur($selected['handle_median']) }}</dd>
                            <dt>Mensajes a clientes</dt><dd>{{ $selected['messages'] }}</dd>
                            <dt>Archivos enviados</dt><dd>{{ $selected['files_sent'] ?? 0 }}</dd>
                            <dt>Derivados a Farmadoc</dt><dd>{{ $selected['farmadoc'] ?? 0 }}</dd>
                            <dt>Mensajes no entregados</dt><dd>{{ $selected['failed'] }}</dd>
                            <dt>Recordatorios programados</dt><dd>{{ $selected['follow_ups'] }}</dd>
                        </dl>
                    </div>
                    <div class="crm-ges-group">
                        <h4>Jornada</h4>
                        <dl>
                            <dt>Disponible</dt><dd>{{ $hrs($selected['available_seconds']) }}</dd>
                            <dt>Ocupado</dt><dd>{{ $hrs($selected['busy_seconds']) }}</dd>
                            <dt>Ausente</dt><dd>{{ $hrs($selected['away_seconds']) }}</dd>
                            <dt>Desconectado (huecos)</dt><dd>{{ $hrs($selected['offline_seconds']) }}</dd>
                            <dt>Primera y última señal</dt><dd>{{ $selected['first_seen'] ? \Illuminate\Support\Carbon::createFromTimestamp($selected['first_seen'])->timezone(\App\Support\CrmInbox\Audit\CrmAuditCase::TIMEZONE)->format('h:i A') : '—' }} – {{ $selected['last_seen'] ? \Illuminate\Support\Carbon::createFromTimestamp($selected['last_seen'])->timezone(\App\Support\CrmInbox\Audit\CrmAuditCase::TIMEZONE)->format('h:i A') : '—' }}</dd>
                            <dt>Casos por hora conectada</dt><dd>{{ $selected['per_hour'] ?? '—' }}</dd>
                        </dl>
                    </div>
                </div>

                <header style="border-top:1px solid var(--g-line)">
                    <h3>Línea de tiempo</h3>
                    <span style="color:var(--g-muted);font-size:12px">Todo lo que hizo, del más reciente al más viejo.</span>
                </header>
                @if ($timeline['items'] === [])
                    <div class="crm-ges-empty">Sin movimientos registrados en el periodo.</div>
                @else
                    <ol class="crm-ges-tl">
                        @php $lastDay = null; @endphp
                        @foreach ($timeline['items'] as $item)
                            @php
                                $moment = \Illuminate\Support\Carbon::createFromTimestamp($item['at'])->timezone(\App\Support\CrmInbox\Audit\CrmAuditCase::TIMEZONE);
                                $day = $moment->format('Y-m-d');
                            @endphp
                            @if ($day !== $lastDay)
                                <li class="day">{{ $moment->locale('es')->isoFormat('dddd D [de] MMMM') }}</li>
                                @php $lastDay = $day; @endphp
                            @endif
                            <li>
                                <time datetime="{{ $moment->toIso8601String() }}">{{ $moment->format('h:i:s A') }}</time>
                                <span class="dot {{ $item['kind'] }}" aria-hidden="true"></span>
                                <div>
                                    <span class="what">{{ $item['label'] }}</span>
                                    @if ($item['client'])
                                        · <a href="{{ \App\Filament\Business\Pages\AuditoriaWhatsapp::getUrl(['caso' => $item['handoff_id']]) }}" style="color:var(--g-accent-2)" wire:navigate>{{ $item['client'] }}</a>
                                        <span class="det">{{ $item['phone'] }}{{ $item['area'] ? ' · '.$item['area'] : '' }}</span>
                                    @endif
                                    @if ($item['by'])
                                        <span class="det"> · por {{ $item['by'] }}</span>
                                    @endif
                                    @if (filled($item['detail']))
                                        <div class="det">{{ $item['detail'] }}</div>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ol>
                    @if ($timeline['more'])
                        <div style="padding:0 14px 14px">
                            <button type="button" class="crm-ges-btn" wire:click="moreTimeline" wire:loading.attr="disabled">Ver más movimientos</button>
                        </div>
                    @endif
                @endif
            </section>
        @endif

        <details class="crm-ges-card" style="padding:12px 14px">
            <summary>Cómo se calcula</summary>
            <ul style="margin:8px 0 0;padding-left:18px;color:var(--g-muted);display:grid;gap:4px">
                <li>Todo sale de la bitácora sellada de Atención WhatsApp y del historial de estados del analista; nada se calcula con el estado actual de la bandeja.</li>
                <li><b>Atendidos</b>: casos que tomó más los que recibió por traspaso. <b>Derivados</b>: casos que pasó a otra área más los que traspasó a un compañero.</li>
                <li><b>Dejados pasar</b>: casos que se le mostraron en la modal «Llegó una conversación» y que nadie tomó (terminaron sin atenderse o llevan más de 15 min esperando). Los que tomó otro compañero se muestran aparte y no cuentan como falta. <b>Reacción</b>: desde que se le mostró hasta que lo tomó desde la modal.</li>
                <li><b>Bandeja</b>: el filtro usa el área actual de cada caso; un caso que se derivó a Operaciones cuenta en Operaciones con toda su historia. Para ver todo lo de un analista use «Todas las bandejas».</li>
                <li><b>1.ª respuesta</b>: desde que tomó el caso hasta su primer mensaje al cliente. <b>Duración</b>: desde que lo tomó hasta que lo finalizó, lo devolvió al bot, se cerró o lo traspasó. Son medianas.</li>
                <li><b>Conectado</b>: horas en «Disponible» u «Ocupado». «Desconectado» son los huecos en que su bandeja no dio señales. <b>Casos por hora</b>: atendidos ÷ horas conectadas (desde 10 min conectado).</li>
                <li>Quien consulta esta página no aparece en ella: nadie audita su propia gestión.</li>
            </ul>
        </details>
    </div>
</x-filament-panels::page>
