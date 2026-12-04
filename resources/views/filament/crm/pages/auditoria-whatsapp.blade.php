<x-filament-panels::page>
    <style>
        .crm-aud {
            --a-line: #d3deeb; --a-panel: #ffffff; --a-soft: #eef3f8; --a-text: #122033; --a-muted: #5a6e84;
            --a-accent: #052f60; --a-accent-2: #2d89ca; --a-ok: #0d7a48; --a-ok-bg: #e2f3e9; --a-warn: #9a5b00; --a-warn-bg: #fcefd8;
            --a-bad: #b42318; --a-bad-bg: #fde7e4; --a-in: #ffffff; --a-out: #eaf3fc; --a-note: #fff8e6;
            display: grid; gap: 16px; color: var(--a-text); font-size: 13px;
        }
        .dark .crm-aud {
            --a-line: rgb(51 65 85); --a-panel: rgb(15 23 42); --a-soft: rgb(23 34 56); --a-text: rgb(238 242 247); --a-muted: rgb(154 171 191);
            --a-accent: rgb(140 200 245); --a-accent-2: rgb(94 164 214); --a-ok: #86efac; --a-ok-bg: rgb(15 44 28); --a-warn: #fcd34d; --a-warn-bg: rgb(53 39 8);
            --a-bad: #fda4af; --a-bad-bg: rgb(58 19 22); --a-in: rgb(15 23 42); --a-out: rgb(23 37 64); --a-note: rgb(48 38 12);
        }
        .crm-aud h2 { margin: 0; font-size: 20px; font-weight: 700; letter-spacing: -0.01em; }
        .crm-aud-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; }
        .crm-aud-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .crm-aud-seg { display: inline-flex; flex-wrap: wrap; gap: 4px; padding: 3px; border: 1px solid var(--a-line); border-radius: 999px; background: var(--a-panel); }
        .crm-aud-seg button { border: 0; background: none; color: var(--a-muted); border-radius: 999px; padding: 5px 12px; font-weight: 600; cursor: pointer; font-size: 12.5px; }
        .crm-aud-seg button:hover { color: var(--a-text); }
        .crm-aud-btn { display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--a-line); background: var(--a-panel); color: var(--a-text); border-radius: 10px; padding: 6px 11px; font-weight: 600; font-size: 12.5px; cursor: pointer; text-decoration: none; }
        .crm-aud-btn:hover { background: var(--a-soft); }
        .crm-aud-btn.is-primary { background: var(--a-accent); border-color: var(--a-accent); color: #fff; }
        .dark .crm-aud-btn.is-primary { color: rgb(15 23 42); }
        .crm-aud-btn[disabled] { opacity: .6; cursor: progress; }
        .crm-aud-btn:focus-visible, .crm-aud-seg button:focus-visible, .crm-aud-link:focus-visible { outline: 2px solid var(--a-accent-2); outline-offset: 2px; }
        .crm-aud input[type=date], .crm-aud input[type=search], .crm-aud input[type=text] { border: 1px solid var(--a-line); background: var(--a-panel); color: var(--a-text); border-radius: 10px; padding: 6px 10px; font-size: 12.5px; }
        .crm-aud-meta { color: var(--a-muted); font-size: 12px; }
        .crm-aud-banner { border: 1px solid var(--a-line); background: var(--a-panel); border-radius: 14px; padding: 10px 14px; display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; }
        .crm-aud-banner.is-ok { border-color: var(--a-ok); background: var(--a-ok-bg); }
        .crm-aud-banner.is-bad { border-color: var(--a-bad); background: var(--a-bad-bg); }
        .crm-aud-banner.is-warn { border-color: var(--a-warn); background: var(--a-warn-bg); }
        .crm-aud-banner b { display: block; }
        .crm-aud-card { border: 1px solid var(--a-line); background: var(--a-panel); border-radius: 14px; padding: 14px; display: grid; gap: 10px; min-width: 0; }
        .crm-aud-card h3 { margin: 0; font-size: 14px; font-weight: 650; }
        .crm-aud-card p.hint { margin: 0; color: var(--a-muted); font-size: 12px; }
        .crm-aud-wrap { overflow-x: auto; }
        .crm-aud table { width: 100%; border-collapse: collapse; }
        .crm-aud th { text-align: left; color: var(--a-muted); font-weight: 600; font-size: 11.5px; padding: 6px 8px; border-bottom: 1px solid var(--a-line); white-space: nowrap; }
        .crm-aud td { padding: 7px 8px; border-bottom: 1px solid var(--a-line); vertical-align: top; }
        .crm-aud td.num, .crm-aud th.num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .crm-aud tr.is-click { cursor: pointer; }
        .crm-aud tr.is-click:hover td { background: var(--a-soft); }
        .crm-aud tr.is-active td { background: var(--a-soft); font-weight: 600; }
        .crm-aud tr.is-team td { font-weight: 650; background: var(--a-soft); }
        .crm-aud .t-ok { color: var(--a-ok); font-weight: 650; }
        .crm-aud .t-bad { color: var(--a-bad); font-weight: 650; }
        .crm-aud-pill { display: inline-block; border-radius: 999px; padding: 1px 8px; font-size: 11px; font-weight: 600; background: var(--a-soft); color: var(--a-muted); white-space: nowrap; }
        .crm-aud-pill.is-warn { background: var(--a-warn-bg); color: var(--a-warn); }
        .crm-aud-pill.is-bad { background: var(--a-bad-bg); color: var(--a-bad); }
        .crm-aud-pill.is-ok { background: var(--a-ok-bg); color: var(--a-ok); }
        .crm-aud-grid { display: grid; grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); gap: 16px; align-items: start; }
        @media (max-width: 1100px) { .crm-aud-grid { grid-template-columns: 1fr; } }
        .crm-aud-hours { display: grid; grid-template-columns: repeat(24, minmax(0, 1fr)); gap: 2px; align-items: end; height: 80px; }
        .crm-aud-hours div { background: var(--a-accent-2); border-radius: 3px 3px 0 0; min-height: 2px; }
        .crm-aud-hours-axis { display: grid; grid-template-columns: repeat(24, minmax(0, 1fr)); gap: 2px; font-size: 10px; color: var(--a-muted); text-align: center; }
        .crm-aud-link { color: var(--a-accent-2); font-weight: 600; background: none; border: 0; cursor: pointer; padding: 0; text-align: left; }
        .crm-aud-empty { color: var(--a-muted); margin: 0; }
        .crm-aud-overlay { position: fixed; inset: 0; background: rgb(2 6 23 / .45); z-index: 40; display: flex; justify-content: flex-end; }
        .crm-aud-drawer { width: min(980px, 100%); height: 100%; overflow-y: auto; background: var(--a-panel); color: var(--a-text); border-left: 1px solid var(--a-line); padding: 18px; display: grid; gap: 14px; align-content: start; }
        .crm-aud-modal { margin: auto; width: min(560px, calc(100% - 32px)); background: var(--a-panel); color: var(--a-text); border-radius: 16px; border: 1px solid var(--a-line); padding: 18px; display: grid; gap: 12px; }
        .crm-aud-kv { display: grid; grid-template-columns: minmax(9rem, 13rem) 1fr; gap: 4px 12px; }
        .crm-aud-kv dt { color: var(--a-muted); }
        .crm-aud-kv dd { margin: 0; font-weight: 550; }
        .crm-aud-msgs { display: grid; gap: 6px; }
        .crm-aud-msg { border: 1px solid var(--a-line); border-radius: 12px; padding: 8px 10px; background: var(--a-in); max-width: 86%; }
        .crm-aud-msg.is-out { background: var(--a-out); justify-self: end; }
        .crm-aud-msg.is-note { background: var(--a-note); justify-self: center; max-width: 92%; }
        .crm-aud-msg header { display: flex; flex-wrap: wrap; gap: 6px; align-items: baseline; font-size: 11.5px; color: var(--a-muted); margin-bottom: 3px; }
        .crm-aud-msg header b { color: var(--a-text); }
        .crm-aud-msg p { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; }
        .crm-aud details summary { cursor: pointer; font-weight: 600; }
        @media (max-width: 640px) { .crm-aud-kv { grid-template-columns: 1fr; } .crm-aud-msg { max-width: 100%; } }
    </style>

    <div class="crm-aud">
        <div class="crm-aud-bar">
            <div>
                <h2>Auditoría WhatsApp</h2>
                <div class="crm-aud-meta">Negocios · {{ $period }} · Quién tomó cada conversación, qué habló con el cliente y cuándo la terminó.</div>
            </div>
            <div class="crm-aud-row">
                <button type="button" class="crm-aud-btn" wire:click="openVerify">Verificar documento</button>
                <button type="button" class="crm-aud-btn" wire:click="verifyChain" wire:loading.attr="disabled" wire:target="verifyChain">
                    <span wire:loading.remove wire:target="verifyChain">Verificar bitácora</span>
                    <span wire:loading wire:target="verifyChain">Verificando…</span>
                </button>
                <button type="button" class="crm-aud-btn is-primary" wire:click="exportXlsx" wire:loading.attr="disabled" wire:target="exportXlsx" @disabled(! $ready)>
                    <span wire:loading.remove wire:target="exportXlsx">Excel del periodo</span>
                    <span wire:loading wire:target="exportXlsx">Generando…</span>
                </button>
            </div>
        </div>

        @if (! $ready)
            <div class="crm-aud-banner is-bad"><div><b>La bitácora de auditoría aún no está instalada.</b>Falta aplicar la migración de auditoría en este servidor.</div></div>
        @else
            @if ($chain === null)
                <div class="crm-aud-banner is-warn">
                    <div><b>La bitácora no se ha verificado todavía.</b>Pulse «Verificar bitácora» para revisar que ningún registro fue alterado o borrado.</div>
                </div>
            @elseif ($chain['ok'])
                <div class="crm-aud-banner is-ok">
                    <div><b>Bitácora íntegra.</b>{{ number_format($chain['checked'], 0, ',', '.') }} registros sellados sin alteraciones · verificada el {{ \Illuminate\Support\Carbon::parse($chain['verified_at'])->timezone('America/Caracas')->format('d/m/Y h:i a') }}.@if ($unsealed > 0) {{ $unsealed }} registro(s) recientes se sellan en segundos.@endif</div>
                </div>
            @else
                <div class="crm-aud-banner is-bad">
                    <div>
                        <b>La bitácora tiene registros alterados o borrados.</b>
                        @foreach (array_slice($chain['problems'], 0, 3) as $problem) {{ $problem['reason'] }} @endforeach
                        Avise a Sistemas: los documentos afectados no deben usarse como evidencia hasta aclararlo.
                    </div>
                </div>
            @endif
        @endif

        <div class="crm-aud-bar">
            <div class="crm-aud-seg" role="group" aria-label="Periodo">
                @foreach ($presets as $key => $label)
                    <button type="button" wire:click="preset('{{ $key }}')">{{ $label }}</button>
                @endforeach
            </div>
            <div class="crm-aud-row">
                <label class="crm-aud-meta" for="aud-from">Desde</label>
                <input id="aud-from" type="date" wire:model.live="from" max="{{ now('America/Caracas')->format('Y-m-d') }}">
                <label class="crm-aud-meta" for="aud-to">Hasta</label>
                <input id="aud-to" type="date" wire:model.live="to" max="{{ now('America/Caracas')->format('Y-m-d') }}">
                <span wire:loading class="crm-aud-meta">Calculando…</span>
            </div>
        </div>

        <section class="crm-aud-card">
            <h3>Analistas</h3>
            <p class="hint">
                Haga clic en un analista para ver su detalle frente a sus pares y sus casos. Tiempos en mediana (el valor del medio: no lo distorsiona un caso extremo).
                Primera respuesta tardía: más de {{ $report['late_minutes'] }} minutos. Usted no aparece en esta lista.
            </p>
            @if ($report['analysts'] === [])
                <p class="crm-aud-empty">No hubo atención de analistas en el periodo.</p>
            @else
                <div class="crm-aud-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Analista</th>
                                <th class="num">Tomados</th>
                                <th class="num">Traspasos recibidos / entregados</th>
                                <th class="num">Finalizados</th>
                                <th class="num">Devueltos al bot</th>
                                <th class="num">Espera hasta tomar</th>
                                <th class="num">1.ª respuesta</th>
                                <th class="num">Tardías</th>
                                <th class="num">Tiempo de respuesta</th>
                                <th class="num">Sin respuesta</th>
                                <th class="num">% respondidos</th>
                                <th class="num">Duración</th>
                                <th class="num">Conversión</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report['analysts'] as $row)
                                <tr wire:key="aud-analyst-{{ $row['id'] }}" class="is-click {{ $analyst === $row['id'] ? 'is-active' : '' }}" wire:click="selectAnalyst({{ $row['id'] }})" tabindex="0" wire:keydown.enter="selectAnalyst({{ $row['id'] }})">
                                    <td>{{ $row['name'] }}</td>
                                    <td class="num">{{ $row['taken'] }}</td>
                                    <td class="num">{{ $row['relays_in'] }} / {{ $row['relays_out'] }}</td>
                                    <td class="num">{{ $row['finished'] }}</td>
                                    <td class="num">{{ $row['released'] }}</td>
                                    <td class="num">{{ \App\Support\CrmInbox\Audit\CrmAuditCase::duration($row['wait_take_median']) }}</td>
                                    <td class="num">{{ \App\Support\CrmInbox\Audit\CrmAuditCase::duration($row['first_reply_median']) }}</td>
                                    <td class="num {{ $row['late_first'] > 0 ? 't-bad' : '' }}">{{ $row['late_first'] }}</td>
                                    <td class="num">{{ \App\Support\CrmInbox\Audit\CrmAuditCase::duration($row['response_median']) }}</td>
                                    <td class="num {{ $row['unanswered'] > 0 ? 't-bad' : '' }}">{{ $row['unanswered'] }}</td>
                                    <td class="num">{{ $row['answer_rate'] !== null ? $row['answer_rate'].' %' : '—' }}</td>
                                    <td class="num">{{ \App\Support\CrmInbox\Audit\CrmAuditCase::duration($row['handle_median']) }}</td>
                                    <td class="num">{{ $row['conversion'] !== null ? $row['conversion'].' %' : '—' }}</td>
                                </tr>
                            @endforeach
                            @if ($report['team'] !== [])
                                <tr class="is-team">
                                    <td>Equipo (todos)</td>
                                    <td class="num">{{ $report['team']['taken'] }}</td>
                                    <td class="num">{{ $report['team']['relays_in'] }} / {{ $report['team']['relays_out'] }}</td>
                                    <td class="num">{{ $report['team']['finished'] }}</td>
                                    <td class="num">{{ $report['team']['released'] }}</td>
                                    <td class="num">{{ \App\Support\CrmInbox\Audit\CrmAuditCase::duration($report['team']['wait_take_median']) }}</td>
                                    <td class="num">{{ \App\Support\CrmInbox\Audit\CrmAuditCase::duration($report['team']['first_reply_median']) }}</td>
                                    <td class="num">{{ $report['team']['late_first'] }}</td>
                                    <td class="num">{{ \App\Support\CrmInbox\Audit\CrmAuditCase::duration($report['team']['response_median']) }}</td>
                                    <td class="num">{{ $report['team']['unanswered'] }}</td>
                                    <td class="num">{{ $report['team']['answer_rate'] !== null ? $report['team']['answer_rate'].' %' : '—' }}</td>
                                    <td class="num">{{ \App\Support\CrmInbox\Audit\CrmAuditCase::duration($report['team']['handle_median']) }}</td>
                                    <td class="num">{{ $report['team']['conversion'] !== null ? $report['team']['conversion'].' %' : '—' }}</td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        @if ($selected !== null)
            <div class="crm-aud-grid">
                <section class="crm-aud-card">
                    <div class="crm-aud-bar">
                        <h3>{{ $selected['name'] }} frente a sus pares</h3>
                        <div class="crm-aud-row">
                            <button type="button" class="crm-aud-btn is-primary" wire:click="exportAnalystPdf" wire:loading.attr="disabled" wire:target="exportAnalystPdf">
                                <span wire:loading.remove wire:target="exportAnalystPdf">Reporte PDF</span>
                                <span wire:loading wire:target="exportAnalystPdf">Generando…</span>
                            </button>
                            <button type="button" class="crm-aud-btn" wire:click="selectAnalyst(null)">Cerrar</button>
                        </div>
                    </div>
                    <p class="hint">Verde: mejor que el promedio por analista en 15 % o más. Rojo: peor en 15 % o más.</p>
                    <div class="crm-aud-wrap">
                        <table>
                            <thead><tr><th>Indicador</th><th class="num">{{ \Illuminate\Support\Str::limit($selected['name'], 22) }}</th><th class="num">Promedio por analista</th><th class="num">Equipo</th></tr></thead>
                            <tbody>
                                @foreach ($comparison as $row)
                                    <tr>
                                        <td title="{{ $row['help'] }}">{{ $row['label'] }}<div class="crm-aud-meta">{{ $row['help'] }}</div></td>
                                        <td class="num {{ $row['tone'] === 'ok' ? 't-ok' : ($row['tone'] === 'bad' ? 't-bad' : '') }}">{{ $row['value'] }}</td>
                                        <td class="num">{{ $row['average'] }}</td>
                                        <td class="num">{{ $row['team'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>

                <div style="display:grid; gap:16px; min-width:0">
                    <section class="crm-aud-card">
                        <h3>Resultados de sus casos</h3>
                        @if ($selected['outcomes'] === [])
                            <p class="crm-aud-empty">No cerró casos en el periodo.</p>
                        @else
                            <table>
                                @foreach ($selected['outcomes'] as $outcome)
                                    <tr><td>{{ $outcome['label'] }}</td><td class="num">{{ $outcome['total'] }}</td></tr>
                                @endforeach
                            </table>
                        @endif
                    </section>
                    <section class="crm-aud-card">
                        <h3>Respuestas por hora del día</h3>
                        @php
                            $maxHour = max(1, max($selected['hours']));
                        @endphp
                        <div class="crm-aud-hours" role="img" aria-label="Respuestas enviadas por hora">
                            @foreach ($selected['hours'] as $hour => $count)
                                <div style="height: {{ max(2, (int) round($count / $maxHour * 100)) }}%" title="{{ $hour }}:00 · {{ $count }} respuesta(s)"></div>
                            @endforeach
                        </div>
                        <div class="crm-aud-hours-axis">
                            @foreach (range(0, 23) as $hour)
                                <span>{{ $hour % 3 === 0 ? $hour : '' }}</span>
                            @endforeach
                        </div>
                        <p class="hint">Mensajes, cotizaciones y documentos enviados a clientes, por hora de Caracas.</p>
                    </section>
                </div>
            </div>
        @endif

        <section class="crm-aud-card">
            <div class="crm-aud-bar">
                <div>
                    <h3>{{ $selected !== null ? 'Casos de '.$selected['name'] : 'Casos del periodo' }}</h3>
                    <p class="hint">Abra un caso para ver el expediente completo. No se listan los casos en los que usted participó.</p>
                </div>
                <input type="search" wire:model.live.debounce.350ms="search" placeholder="Buscar por teléfono, nombre o número de caso (todas las fechas)" style="min-width: min(26rem, 100%)" aria-label="Buscar caso">
            </div>

            @if ($selected !== null && $selectedCases !== [] && trim($search) === '')
                <div class="crm-aud-wrap">
                    <table>
                        <thead><tr><th>Caso</th><th>Cliente</th><th>Recibió</th><th>Hasta</th><th>Cómo terminó su tramo</th><th class="num">Duración</th><th>Resultado</th><th class="num">Cliente / respuestas</th></tr></thead>
                        <tbody>
                            @foreach ($selectedCases as $row)
                                <tr wire:key="aud-sel-{{ $row['handoff_id'] }}" class="is-click" wire:click="openCase('{{ $row['handoff_id'] }}')">
                                    <td><button type="button" class="crm-aud-link">{{ $row['handoff_id'] }}</button>@if ($row['rebuilt'])<div><span class="crm-aud-pill is-warn" title="Caso de antes de la auditoría">Reconstruido</span></div>@endif</td>
                                    <td>{{ $row['client'] }}<div class="crm-aud-meta">{{ $row['phone'] }}</div></td>
                                    <td>{{ $row['from_label'] }}<div class="crm-aud-meta">{{ $row['via'] }}</div></td>
                                    <td>{{ $row['to_label'] }}</td>
                                    <td>{{ $row['end'] }}@if ($row['unanswered'])<div><span class="crm-aud-pill is-bad">Cliente sin respuesta</span></div>@endif</td>
                                    <td class="num">{{ $row['duration'] }}</td>
                                    <td>{{ $row['outcome'] }}</td>
                                    <td class="num">{{ $row['customer_messages'] }} / {{ $row['human_messages'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @elseif ($cases['rows'] === [])
                <p class="crm-aud-empty">{{ trim($search) !== '' ? 'Ningún caso coincide con la búsqueda.' : 'No hay casos en el periodo.' }}</p>
            @else
                <div class="crm-aud-wrap">
                    <table>
                        <thead><tr><th>Caso</th><th>Cliente</th><th>Área</th><th>Llegó</th><th>Lo tiene / tuvo al final</th><th>Estado</th></tr></thead>
                        <tbody>
                            @foreach ($cases['rows'] as $row)
                                <tr wire:key="aud-case-{{ $row['handoff_id'] }}" class="is-click" wire:click="openCase('{{ $row['handoff_id'] }}')">
                                    <td><button type="button" class="crm-aud-link">{{ $row['handoff_id'] }}</button></td>
                                    <td>{{ $row['client'] }}<div class="crm-aud-meta">{{ $row['phone'] }}</div></td>
                                    <td>{{ $row['area'] }}</td>
                                    <td>{{ $row['arrived'] }}</td>
                                    <td>{{ $row['holder'] }}</td>
                                    <td><span class="crm-aud-pill">{{ $row['status'] }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($cases['more'])
                    <button type="button" class="crm-aud-btn" wire:click="showMore">Ver más casos</button>
                @endif
            @endif
        </section>

        @if ($liveSince !== null)
            <p class="crm-aud-meta">La bitácora se registra en vivo desde el {{ \Illuminate\Support\Carbon::parse($liveSince)->format('d/m/Y h:i a') }}. Los casos anteriores se reconstruyeron con lo que la bandeja tenía guardado y se marcan «Reconstruido».</p>
        @endif

        @if ($caseId !== null)
            <div class="crm-aud-overlay" wire:key="aud-drawer-{{ $caseId }}" x-data x-on:keydown.escape.window="$wire.closeCase()" wire:click.self="closeCase">
                <aside class="crm-aud-drawer" role="dialog" aria-modal="true" aria-label="Expediente del caso {{ $caseId }}">
                    @if ($case === null)
                        <p class="crm-aud-empty">No se encontró el caso.</p>
                        <button type="button" class="crm-aud-btn" wire:click="closeCase">Cerrar</button>
                    @else
                        <div class="crm-aud-bar">
                            <div>
                                <h2>Expediente · Caso {{ $case['handoff_id'] }}</h2>
                                <div class="crm-aud-meta">{{ $case['client']['name'] }} · {{ $case['client']['phone_label'] }} · {{ $case['area'] }}</div>
                            </div>
                            <div class="crm-aud-row">
                                <button type="button" class="crm-aud-btn is-primary" wire:click="exportCasePdf" wire:loading.attr="disabled" wire:target="exportCasePdf">
                                    <span wire:loading.remove wire:target="exportCasePdf">Descargar PDF</span>
                                    <span wire:loading wire:target="exportCasePdf">Generando…</span>
                                </button>
                                <button type="button" class="crm-aud-btn" wire:click="closeCase">Cerrar</button>
                            </div>
                        </div>

                        @if ($case['integrity']['tampered'])
                            <div class="crm-aud-banner is-bad"><div><b>Integridad comprometida.</b>@foreach ($case['integrity']['warnings'] as $warning) {{ $warning }} @endforeach</div></div>
                        @else
                            <div class="crm-aud-banner is-ok"><div><b>Registros íntegros.</b>{{ $case['integrity']['sealed'] }} evento(s) sellados sin alteraciones.@if ($case['integrity']['unsealed'] > 0) {{ $case['integrity']['unsealed'] }} por sellar.@endif @if ($case['integrity']['rebuilt'] > 0) {{ $case['integrity']['rebuilt'] }} reconstruido(s) de antes de la auditoría.@endif</div></div>
                            @foreach ($case['integrity']['warnings'] as $warning)
                                <div class="crm-aud-banner is-warn"><div>{{ $warning }}</div></div>
                            @endforeach
                        @endif
                        @if ($case['integrity']['late'] > 0)
                            <div class="crm-aud-banner is-warn"><div>{{ $case['integrity']['late'] }} paso(s) se registraron tarde (marcados «tardío»): ocurrieron sin dejar evento en el momento y la revisión automática los agregó.</div></div>
                        @endif

                        <section class="crm-aud-card">
                            <h3>Caso</h3>
                            <dl class="crm-aud-kv">
                                <dt>Estado</dt><dd>{{ $case['status'] }}</dd>
                                <dt>Resultado</dt><dd>{{ $case['outcome'] }}</dd>
                                <dt>Motivo de la derivación</dt><dd>{{ $case['motivo'] !== '' ? $case['motivo'] : '—' }}</dd>
                                @if ($case['client']['directory'])<dt>En IntegraCorp</dt><dd>{{ $case['client']['directory'] }}</dd>@endif
                                @foreach ($case['times'] as $label => $value)
                                    <dt>{{ $label }}</dt><dd>{{ $value }}</dd>
                                @endforeach
                            </dl>
                        </section>

                        <section class="crm-aud-card">
                            <h3>Quién tuvo el caso</h3>
                            @if ($case['segments'] === [])
                                <p class="crm-aud-empty">Nadie tomó el caso.</p>
                            @else
                                <div class="crm-aud-wrap">
                                    <table>
                                        <thead><tr><th>Analista</th><th>Cómo lo recibió</th><th>Desde</th><th>Hasta</th><th>Cómo terminó</th><th class="num">Duración</th></tr></thead>
                                        <tbody>
                                            @foreach ($case['segments'] as $segment)
                                                <tr>
                                                    <td>{{ $segment['name'] }}@if ($segment['source'] !== 'en_vivo') <span class="crm-aud-pill is-warn">{{ $segment['source'] }}</span>@endif</td>
                                                    <td>{{ $segment['via'] }}</td>
                                                    <td>{{ $segment['from_label'] }}</td>
                                                    <td>{{ $segment['to_label'] }}</td>
                                                    <td>{{ $segment['end'] ?? 'En curso' }}</td>
                                                    <td class="num">{{ $segment['duration'] }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </section>

                        <section class="crm-aud-card">
                            <h3>Línea de tiempo</h3>
                            <div class="crm-aud-wrap">
                                <table>
                                    <thead><tr><th>Fecha y hora</th><th>Paso</th><th>Usuario</th><th>Detalle</th></tr></thead>
                                    <tbody>
                                        @foreach ($case['timeline'] as $row)
                                            <tr wire:key="aud-tl-{{ $row['id'] }}">
                                                <td style="white-space:nowrap">{{ $row['time'] }}</td>
                                                <td>{{ $row['label'] }}@if ($row['source'] !== 'en_vivo')<div><span class="crm-aud-pill is-warn">{{ $row['source'] }}</span></div>@endif</td>
                                                <td>{{ $row['actor'] }}@if ($row['ip'])<div class="crm-aud-meta">IP {{ $row['ip'] }}</div>@endif</td>
                                                <td>{{ $row['detail'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </section>

                        @if ($case['bot'] !== [])
                            <section class="crm-aud-card">
                                <details>
                                    <summary>Conversación previa con el bot ({{ count($case['bot']) }} mensajes)</summary>
                                    <div class="crm-aud-msgs" style="margin-top:10px">
                                        @foreach ($case['bot'] as $row)
                                            <div class="crm-aud-msg {{ $row['author'] === 'Cliente' ? '' : 'is-out' }}">
                                                <header><b>{{ $row['author'] }}</b><span>{{ $row['time'] }}</span></header>
                                                <p>{{ $row['text'] }}</p>
                                            </div>
                                        @endforeach
                                    </div>
                                </details>
                            </section>
                        @endif

                        <section class="crm-aud-card">
                            <h3>Conversación con analistas</h3>
                            <p class="hint">Texto original registrado en la bitácora en el momento del envío o la recepción.</p>
                            @if ($case['conversation'] === [])
                                <p class="crm-aud-empty">No hubo mensajes después de la derivación.</p>
                            @else
                                <div class="crm-aud-msgs">
                                    @foreach ($case['conversation'] as $row)
                                        <div wire:key="aud-msg-{{ $row['id'] }}" class="crm-aud-msg {{ $row['kind'] === 'note' ? 'is-note' : ($row['direction'] === 'out' ? 'is-out' : '') }}">
                                            <header>
                                                <b>{{ $row['author'] }}</b>
                                                <span>{{ $row['kind_label'] }}</span>
                                                <span>{{ $row['time'] }}</span>
                                                <span class="crm-aud-pill {{ $row['status'] === 'No entregado' ? 'is-bad' : '' }}">{{ $row['status'] }}</span>
                                                @if ($row['changed'])<span class="crm-aud-pill is-warn">Hoy aparece otro texto en la bandeja</span>@endif
                                                @if ($row['missing'])<span class="crm-aud-pill is-warn">Ya no está en la bandeja</span>@endif
                                            </header>
                                            <p>{{ $row['body'] !== '' ? $row['body'] : '(sin texto)' }}</p>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </section>
                    @endif
                </aside>
            </div>
        @endif

        @if ($verifyOpen)
            <div class="crm-aud-overlay" style="justify-content:center; align-items:center" x-data x-on:keydown.escape.window="$wire.closeVerify()" wire:click.self="closeVerify">
                <div class="crm-aud-modal" role="dialog" aria-modal="true" aria-label="Verificar documento">
                    <h2>Verificar documento</h2>
                    <p class="crm-aud-meta">Escriba el código que aparece en el PDF o en el Excel (AW-XXXX-XXXX).</p>
                    <form wire:submit="verifyDocument" class="crm-aud-row">
                        <input type="text" wire:model="verifyCode" placeholder="AW-XXXX-XXXX" maxlength="12" style="text-transform:uppercase; flex:1" aria-label="Código del documento" autofocus>
                        <button type="submit" class="crm-aud-btn is-primary" wire:loading.attr="disabled" wire:target="verifyDocument">Verificar</button>
                    </form>
                    @if ($verifyResult !== null)
                        @if (! $verifyResult['found'])
                            <div class="crm-aud-banner is-bad"><div>{{ $verifyResult['message'] }}</div></div>
                        @else
                            @php
                                $tone = $verifyResult['chain_ok'] === false ? 'is-bad' : ($verifyResult['matches'] === true ? 'is-ok' : 'is-warn');
                            @endphp
                            <div class="crm-aud-banner {{ $tone }}">
                                <div>
                                    @if ($verifyResult['chain_ok'] === false)
                                        <b>El documento existe, pero la bitácora fue alterada desde que se emitió.</b>No lo use como evidencia hasta que Sistemas lo aclare.
                                    @elseif ($verifyResult['matches'] === true)
                                        <b>Documento auténtico.</b>Su contenido coincide con la bitácora sellada.
                                    @else
                                        <b>Documento auténtico, con actividad posterior.</b>Fue emitido por IntegraCorp, pero hoy los datos de ese periodo ya no dan lo mismo (por ejemplo, un caso que seguía abierto se cerró después). Emita uno nuevo si necesita la cifra actual.
                                    @endif
                                </div>
                            </div>
                            <dl class="crm-aud-kv">
                                <dt>Código</dt><dd>{{ $verifyResult['code'] }}</dd>
                                <dt>Documento</dt><dd>{{ $verifyResult['subject'] }} ({{ strtoupper((string) $verifyResult['format']) }})</dd>
                                <dt>Emitido por</dt><dd>{{ $verifyResult['issued_by'] }}</dd>
                                <dt>Fecha</dt><dd>{{ $verifyResult['issued_at'] }}</dd>
                                @if ($verifyResult['file_hash'])<dt>Huella del archivo</dt><dd style="font-family:monospace; font-size:11px; overflow-wrap:anywhere">{{ $verifyResult['file_hash'] }}</dd>@endif
                            </dl>
                        @endif
                    @endif
                    <div class="crm-aud-row" style="justify-content:flex-end"><button type="button" class="crm-aud-btn" wire:click="closeVerify">Cerrar</button></div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
