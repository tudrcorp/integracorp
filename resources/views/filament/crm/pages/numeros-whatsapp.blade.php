<x-filament-panels::page>
    <style>
        .crm-num {
            --n-line: #d3deeb; --n-panel: #ffffff; --n-soft: #eef3f8; --n-text: #122033; --n-muted: #5a6e84;
            --n-accent: #052f60; --n-ok: #0d7a48; --n-ok-bg: #e2f3e9; --n-warn: #9a5b00; --n-warn-bg: #fcefd8;
            --n-bad: #b42318; --n-bad-bg: #fde7e4;
            display: grid; gap: 16px; color: var(--n-text); font-size: 13px;
        }
        .dark .crm-num {
            --n-line: rgb(51 65 85); --n-panel: rgb(15 23 42); --n-soft: rgb(23 34 56); --n-text: rgb(238 242 247); --n-muted: rgb(154 171 191);
            --n-accent: rgb(140 200 245); --n-ok: #86efac; --n-ok-bg: rgb(15 44 28); --n-warn: #fcd34d; --n-warn-bg: rgb(53 39 8);
            --n-bad: #fda4af; --n-bad-bg: rgb(58 19 22);
        }
        .crm-num-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; }
        .crm-num-btn { display: inline-flex; align-items: center; gap: 6px; border: 1px solid var(--n-line); background: var(--n-panel); color: var(--n-text); border-radius: 10px; padding: 6px 11px; font-weight: 600; font-size: 12.5px; cursor: pointer; }
        .crm-num-btn:hover { background: var(--n-soft); }
        .crm-num-btn:focus-visible { outline: 2px solid var(--n-accent); outline-offset: 2px; }
        .crm-num-muted { color: var(--n-muted); font-size: 12px; }
        .crm-num-alert { border: 1px solid var(--n-bad); background: var(--n-bad-bg); color: var(--n-text); border-radius: 14px; padding: 12px 14px; }
        .crm-num-alert b { color: var(--n-bad); }
        .crm-num-lines { display: grid; grid-template-columns: repeat(auto-fit, minmax(21rem, 1fr)); gap: 14px; }
        .crm-num-card { border: 1px solid var(--n-line); background: var(--n-panel); border-radius: 16px; padding: 14px 16px; display: grid; gap: 12px; align-content: start; min-width: 0; }
        .crm-num-card.is-warn { border-color: var(--n-warn); }
        .crm-num-card.is-bad { border-color: var(--n-bad); }
        .crm-num-head { display: flex; gap: 12px; align-items: flex-start; justify-content: space-between; }
        .crm-num-head h3 { margin: 0; font-size: 16px; font-weight: 700; letter-spacing: -0.01em; }
        .crm-num-head p { margin: 2px 0 0; color: var(--n-muted); font-size: 12px; }
        .crm-num-pill { display: inline-flex; align-items: center; gap: 6px; border-radius: 999px; padding: 3px 10px; font-weight: 650; font-size: 12px; white-space: nowrap; }
        .crm-num-pill.is-ok { background: var(--n-ok-bg); color: var(--n-ok); }
        .crm-num-pill.is-warn { background: var(--n-warn-bg); color: var(--n-warn); }
        .crm-num-pill.is-bad { background: var(--n-bad-bg); color: var(--n-bad); }
        .crm-num-dot { width: 8px; height: 8px; border-radius: 50%; background: currentColor; flex: none; }
        .crm-num-phone { display: flex; align-items: center; gap: 10px; border-radius: 12px; background: var(--n-soft); padding: 10px 12px; }
        .crm-num-phone b { font-size: 15px; font-variant-numeric: tabular-nums; letter-spacing: .01em; }
        .crm-num-checks { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; }
        .crm-num-checks li { display: grid; grid-template-columns: 18px minmax(0, 1fr); gap: 8px; align-items: start; line-height: 1.35; }
        .crm-num-checks small { display: block; color: var(--n-muted); font-size: 11.5px; }
        .crm-num-ok { color: var(--n-ok); }
        .crm-num-no { color: var(--n-bad); }
        .crm-num-actions { display: flex; flex-wrap: wrap; gap: 8px; border-top: 1px solid var(--n-line); padding-top: 12px; }
        .crm-num-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(20rem, 1fr)); gap: 14px; }
        .crm-num-box { border: 1px solid var(--n-line); background: var(--n-panel); border-radius: 16px; padding: 14px 16px; display: grid; gap: 10px; align-content: start; }
        .crm-num-box h4 { margin: 0; font-size: 14px; font-weight: 700; }
        .crm-num-dl { display: grid; grid-template-columns: minmax(8rem, auto) minmax(0, 1fr); gap: 6px 12px; margin: 0; }
        .crm-num-dl dt { color: var(--n-muted); }
        .crm-num-dl dd { margin: 0; overflow-wrap: anywhere; }
        .crm-num-code { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; background: var(--n-soft); border-radius: 6px; padding: 1px 6px; }
        .crm-num-pre { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; background: var(--n-soft); border-radius: 10px; padding: 10px 12px; white-space: pre-wrap; overflow-wrap: anywhere; margin: 0; }
        .crm-num-steps { margin: 0; padding-left: 18px; display: grid; gap: 6px; line-height: 1.45; }
    </style>

    @php

        $stateLabels = [
            \App\Support\CrmInbox\CrmEvolutionLines::STATE_OPEN => ['Conectada', 'is-ok'],
            \App\Support\CrmInbox\CrmEvolutionLines::STATE_CONNECTING => ['Esperando QR', 'is-warn'],
            \App\Support\CrmInbox\CrmEvolutionLines::STATE_CLOSED => ['Desvinculada', 'is-bad'],
            \App\Support\CrmInbox\CrmEvolutionLines::STATE_MISSING => ['No creada', 'is-bad'],
        ];
        $prefix = (string) config('crm-inbox.evolution.manageable_prefix', 'sol');
        $nextLine = $prefix.(count($botInstances) + 1);
    @endphp

    <div class="crm-num">
        <div class="crm-num-bar">
            <span class="crm-num-muted">
                Las líneas de otros sistemas que comparten este Evolution (por ejemplo MariamIA de Farmadoc) no aparecen ni se pueden tocar desde aquí.
            </span>
            <div style="display:flex; gap:8px; align-items:center;">
                <button type="button" class="crm-num-btn" wire:click="refreshLines" wire:loading.attr="disabled" wire:target="refreshLines">
                    <x-filament::icon icon="heroicon-m-arrow-path" class="h-4 w-4" wire:loading.class="animate-spin" wire:target="refreshLines" />
                    Actualizar estado
                </button>
                {{ $this->createLineAction }}
            </div>
        </div>

        @if (! $secretConfigured)
            <div class="crm-num-alert" role="alert">
                <b>Falta el secreto del webhook.</b> Agrega <span class="crm-num-code">CRM_EVOLUTION_WEBHOOK_SECRET</span> al .env de IntegraCorp con el mismo valor de <span class="crm-num-code">EVOLUTION_WEBHOOK_SECRET</span> del bot. Mientras falte, esta página no vincula ni repara líneas: el bot rechazaría sus mensajes.
            </div>
        @endif

        @foreach ($drift as $problem)
            <div class="crm-num-alert" role="alert"><b>IntegraCorp y el bot no coinciden.</b> {{ $problem }}</div>
        @endforeach

        @if (! $snapshot['ok'])
            <div class="crm-num-alert" role="alert">
                <b>No se pudo consultar Evolution.</b> {{ $snapshot['error'] }}
                <div class="crm-num-muted" style="margin-top:4px;">Revisa que el servicio de Evolution esté arriba y que CRM_EVOLUTION_URL y CRM_EVOLUTION_API_KEY estén en el .env de IntegraCorp.</div>
            </div>
        @else
            <div class="crm-num-lines">
                @forelse ($snapshot['lines'] as $line)
                    @php
                        [$stateText, $stateClass] = $stateLabels[$line['state']] ?? ['Desconocido', 'is-warn'];
                        $cardClass = $line['state'] === \App\Support\CrmInbox\CrmEvolutionLines::STATE_OPEN ? ($line['healthy'] ? '' : 'is-warn') : 'is-bad';
                    @endphp
                    <section class="crm-num-card {{ $cardClass }}" wire:key="line-{{ $line['name'] }}">
                        <div class="crm-num-head">
                            <div style="min-width:0;">
                                <h3>{{ $line['name'] }}</h3>
                                <p>{{ $line['role'] }}</p>
                            </div>
                            <span class="crm-num-pill {{ $stateClass }}"><span class="crm-num-dot"></span>{{ $stateText }}</span>
                        </div>

                        <div class="crm-num-phone">
                            <x-filament::icon icon="heroicon-o-device-phone-mobile" class="h-6 w-6" style="color: var(--n-muted);" />
                            <div style="min-width:0;">
                                @if ($line['phone'])
                                    <b>+{{ $line['phone'] }}</b>
                                    @if ($line['profile_name'])
                                        <div class="crm-num-muted">{{ $line['profile_name'] }}</div>
                                    @endif
                                @else
                                    <b style="color: var(--n-muted); font-size: 13.5px;">Sin teléfono vinculado</b>
                                    <div class="crm-num-muted">El bot no recibe mensajes por esta línea.</div>
                                @endif
                            </div>
                        </div>

                        <ul class="crm-num-checks" aria-label="Diagnóstico de {{ $line['name'] }}">
                            @foreach ($line['checks'] as $check)
                                <li>
                                    @if ($check['ok'])
                                        <x-filament::icon icon="heroicon-m-check-circle" class="h-[18px] w-[18px] crm-num-ok" />
                                        <span>{{ $check['label'] }}</span>
                                    @else
                                        <x-filament::icon icon="heroicon-m-x-circle" class="h-[18px] w-[18px] crm-num-no" />
                                        <span>{{ $check['label'] }}<small>{{ $check['fix'] }}</small></span>
                                    @endif
                                </li>
                            @endforeach
                            <li>
                                <x-filament::icon icon="heroicon-m-phone-x-mark" class="h-[18px] w-[18px]" style="color: var(--n-muted);" />
                                <span class="crm-num-muted" style="font-size:12.5px;">Llamadas: {{ $line['reject_call'] ? 'se rechazan automáticamente' : 'no se rechazan' }}</span>
                            </li>
                        </ul>

                        <div class="crm-num-actions">
                            {{ ($this->linkAction)(['line' => $line['name']]) }}
                            @if ($line['exists'])
                                {{ ($this->repairAction)(['line' => $line['name']]) }}
                            @endif
                            @if ($line['state'] === \App\Support\CrmInbox\CrmEvolutionLines::STATE_OPEN)
                                {{ ($this->testAction)(['line' => $line['name']]) }}
                            @endif
                            @if ($line['exists'] && $line['state'] !== \App\Support\CrmInbox\CrmEvolutionLines::STATE_MISSING && $line['state'] !== \App\Support\CrmInbox\CrmEvolutionLines::STATE_CLOSED)
                                {{ ($this->unlinkAction)(['line' => $line['name']]) }}
                            @endif
                        </div>
                    </section>
                @empty
                    <div class="crm-num-box">
                        <h4>No hay líneas del bot Sol</h4>
                        <p class="crm-num-muted">Pulsa «Agregar línea» para crear la primera y vincular un teléfono.</p>
                    </div>
                @endforelse
            </div>
        @endif

        <div class="crm-num-grid">
            <section class="crm-num-box">
                <h4>Configuración que usa el bot</h4>
                <dl class="crm-num-dl">
                    <dt>Evolution API</dt>
                    <dd><span class="crm-num-code">{{ $evolutionUrl }}</span></dd>
                    <dt>Clave global</dt>
                    <dd>
                        @if ($keyConfigured)
                            <span class="crm-num-ok">Configurada</span> <span class="crm-num-muted">(en el .env de IntegraCorp, no se muestra)</span>
                        @else
                            <span class="crm-num-no">Falta CRM_EVOLUTION_API_KEY</span>
                        @endif
                    </dd>
                    <dt>Webhook de las líneas</dt>
                    <dd><span class="crm-num-code">{{ $botWebhookUrl }}</span></dd>
                    <dt>Eventos</dt>
                    <dd>{{ implode(' · ', $botEvents) }}</dd>
                    <dt>Líneas del bot</dt>
                    <dd>{{ implode(', ', $botInstances) ?: '—' }} <span class="crm-num-muted">(principal: {{ $botInstances[0] ?? '—' }}; medicamentos: {{ implode(', ', $medicamentosInstances) ?: '—' }})</span></dd>
                    <dt>Lo que el bot confirma</dt>
                    <dd>
                        @if ($botReport)
                            <span @class(['crm-num-ok' => $drift === [], 'crm-num-no' => $drift !== []])>{{ $drift === [] ? 'Coincide' : 'No coincide' }}</span>
                            <span class="crm-num-muted">atiende {{ implode(', ', $botReport['atendidas']) ?: '—' }}; medicamentos {{ implode(', ', $botReport['medicamentos']) ?: '—' }}</span>
                        @else
                            <span class="crm-num-muted">El bot no informa sus líneas (versión anterior o sin respuesta): se usa la configuración de IntegraCorp.</span>
                        @endif
                    </dd>
                    <dt>Motor del bot (n8n)</dt>
                    <dd>
                        @if ($n8n)
                            <span @class(['crm-num-ok' => $n8n['status'] === 'ok', 'crm-num-no' => $n8n['status'] !== 'ok'])>{{ $n8n['status'] === 'ok' ? 'Responde' : 'Con problemas' }}</span>
                            <span class="crm-num-muted">{{ $n8n['detail'] }}</span>
                        @else
                            <span class="crm-num-muted">Sin datos</span>
                        @endif
                    </dd>
                </dl>
            </section>

            <section class="crm-num-box">
                <h4>Línea nueva (además de {{ implode(' y ', $botInstances) }})</h4>
                <ol class="crm-num-steps">
                    <li>Pulsa <b>«Agregar línea»</b>, escribe el nombre (por ejemplo <span class="crm-num-code">{{ $nextLine }}</span>) y escanea el QR.</li>
                    <li>Para que el bot la atienda, en el servidor agrégala a la lista del bot y reinícialo (es el único paso fuera de esta página):
                        <pre class="crm-num-pre">cd {{ $deployPath }}
# otro número de medicamentos (mismo guion que {{ $medicamentosInstances[0] ?? 'sol2' }}):
#   en .env: EVOLUTION_INSTANCE_MEDICAMENTOS={{ implode(',', [...$medicamentosInstances, $nextLine]) }}
# u otra línea de ventas:
#   en .env: EVOLUTION_INSTANCES={{ implode(',', [...$botInstances, $nextLine]) }}
docker compose up -d n8n</pre>
                    </li>
                    <li>En el .env de IntegraCorp pon el mismo valor en <span class="crm-num-code">CRM_EVOLUTION_INSTANCE_MEDICAMENTOS</span> (o <span class="crm-num-code">CRM_EVOLUTION_INSTANCES</span>) y ejecuta <span class="crm-num-code">php artisan config:cache</span>.</li>
                    <li>Pulsa <b>«Actualizar estado»</b>: la tarjeta de la línea debe quedar toda en verde y arriba «Lo que el bot confirma» debe decir <b>Coincide</b>.</li>
                </ol>
                <p class="crm-num-muted" style="margin:0;">Las líneas {{ implode(' y ', $botInstances) }} ya están en esa lista: se manejan por completo desde aquí.</p>
            </section>
        </div>
    </div>

</x-filament-panels::page>
