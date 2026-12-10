<div
    x-data="{
        now: Math.floor(Date.now() / 1000),
        held: false,
        closing: false,
        heldSince: 0,
        lastTyping: 0,
        audio: null,
        ticker: null,
        ringer: null,
        titleTimer: null,
        baseTitle: document.title,
        dismissing: false,
        choice: '',
        other: '',
        init() {
            const unlock = () => this.ensureAudio();
            document.addEventListener('pointerdown', unlock, { once: true, capture: true });
            document.addEventListener('keydown', unlock, { once: true, capture: true });
            document.addEventListener('keydown', (event) => {
                if (this.editable(event.target)) this.lastTyping = Date.now();
            }, true);
            this.ticker = setInterval(() => {
                this.now = Math.floor(Date.now() / 1000);
                if (this.held && (! this.typing() || Date.now() - this.heldSince > 25000)) {
                    this.held = false;
                    this.$nextTick(() => this.$root.querySelector('[data-crm-wa-primary]')?.focus({ preventScroll: true }));
                }
            }, 1000);
            this.ringer = setInterval(() => { if (this.visible()) this.alarm(); }, 20000);
            document.addEventListener('visibilitychange', () => this.blinkTitle());
        },
        destroy() {
            clearInterval(this.ticker);
            clearInterval(this.ringer);
            this.stopBlink();
        },
        visible() {
            return this.$root.querySelector('.crm-wa-dialog') !== null && ! this.held && ! this.closing;
        },
        editable(el) {
            if (! el) return false;
            if (el.isContentEditable) return true;
            return el.tagName === 'TEXTAREA' || (el.tagName === 'INPUT' && ['text', 'search', 'email', 'tel', 'url', 'number', ''].includes((el.type || '').toLowerCase()));
        },
        typing() {
            const el = document.activeElement;
            if (! this.editable(el)) return false;
            const hasText = el.isContentEditable ? (el.textContent || '').trim() !== '' : String(el.value || '').trim() !== '';
            return hasText && Date.now() - this.lastTyping < 6000;
        },
        currentCase() {
            const id = new URLSearchParams(window.location.search).get('caso') || '';
            return /^\d{1,18}$/.test(id) ? id : '';
        },
        pinnedCase() {
            if (! this.dismissing) return '';
            const id = this.$root.querySelector('[data-crm-wa-case]')?.dataset.crmWaCase || '';
            return /^\d{1,18}$/.test(id) ? id : '';
        },
        canDismiss() {
            if (this.choice === '') return false;
            return this.choice !== '{{ $reasonOther }}' || this.other.trim().length >= {{ $reasonMin }};
        },
        sendDismiss(id) {
            if (this.canDismiss()) this.$wire.dismiss(id, this.choice, this.other);
        },
        pick(value) {
            this.choice = value;
            if (value === '{{ $reasonOther }}') this.$nextTick(() => this.$root.querySelector('[data-crm-wa-reason]')?.focus());
        },
        startDismiss() {
            this.dismissing = true;
            this.choice = '';
            this.other = '';
            this.$nextTick(() => this.$root.querySelector('[data-crm-wa-choice]')?.focus());
        },
        cancelDismiss() {
            this.dismissing = false;
            this.choice = '';
            this.other = '';
            this.$nextTick(() => this.$root.querySelector('[data-crm-wa-primary]')?.focus({ preventScroll: true }));
        },
        arrive() {
            this.closing = false;
            this.dismissing = false;
            this.choice = '';
            this.other = '';
            this.held = this.typing();
            this.heldSince = Date.now();
            this.alarm();
            this.$nextTick(() => {
                if (! this.held) this.$root.querySelector('[data-crm-wa-primary]')?.focus({ preventScroll: true });
                this.blinkTitle();
            });
        },
        ensureAudio() {
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (this.audio || ! AudioCtx) return;
            try { this.audio = new AudioCtx(); } catch (_) {}
        },
        alarm() {
            this.ensureAudio();
            const ctx = this.audio;
            if (! ctx) return;
            try {
                if (ctx.state === 'suspended') ctx.resume();
                const start = ctx.currentTime + 0.02;
                const tone = (frequency, at, duration) => {
                    const osc = ctx.createOscillator();
                    const gain = ctx.createGain();
                    osc.type = 'triangle';
                    osc.frequency.setValueAtTime(frequency, at);
                    gain.gain.setValueAtTime(0.0001, at);
                    gain.gain.exponentialRampToValueAtTime(0.22, at + 0.02);
                    gain.gain.exponentialRampToValueAtTime(0.0001, at + duration);
                    osc.connect(gain);
                    gain.connect(ctx.destination);
                    osc.start(at);
                    osc.stop(at + duration + 0.05);
                };
                [0, 0.36, 0.72].forEach((offset) => {
                    tone(880, start + offset, 0.16);
                    tone(698.46, start + offset + 0.17, 0.16);
                });
            } catch (_) {}
        },
        blinkTitle() {
            if (! document.hidden || ! this.visible()) {
                this.stopBlink();
                return;
            }
            if (this.titleTimer) return;
            this.baseTitle = document.title;
            let on = false;
            this.titleTimer = setInterval(() => {
                on = ! on;
                document.title = on ? '🔴 Cliente sin respuesta' : this.baseTitle;
                if (! document.hidden || ! this.visible()) this.stopBlink();
            }, 1000);
        },
        stopBlink() {
            if (! this.titleTimer) return;
            clearInterval(this.titleTimer);
            this.titleTimer = null;
            document.title = this.baseTitle;
        },
        elapsed(since) {
            if (! since) return '—';
            const seconds = Math.max(0, this.now - since);
            if (seconds < 3600) {
                const minutes = Math.floor(seconds / 60);
                return minutes + ':' + String(seconds % 60).padStart(2, '0');
            }
            const hours = Math.floor(seconds / 3600);
            return hours + ' h ' + String(Math.floor((seconds % 3600) / 60)).padStart(2, '0') + ' min';
        },
        minutes(since) {
            if (! since) return '';
            const minutes = Math.max(0, Math.floor((this.now - since) / 60));
            return minutes < 60 ? minutes + ' min' : Math.floor(minutes / 60) + ' h ' + (minutes % 60) + ' min';
        },
    }"
    x-on:{{ $soundEvent }}.window="$nextTick(() => blinkTitle())"
    x-on:keydown.escape.window="if (visible()) { $event.preventDefault(); $event.stopImmediatePropagation(); dismissing ? cancelDismiss() : $wire.remind(); }"
    x-on:crm-waiting-alert-closed.window="closing = true; dismissing = false; choice = ''; other = ''; stopBlink()"
    x-on:livewire:navigated.document="if (closing) { $wire.$refresh().finally(() => { closing = false }) }"
    class="crm-wa-root"
>
    <div wire:init="refresh(currentCase(), pinnedCase())" wire:poll.keep-alive.{{ $pollSeconds }}s="refresh(currentCase(), pinnedCase())" hidden></div>

    @if ($current)
        @php
            $count = count($others) + $more + 1;
            $primary = match ($current['kind']) {
                'mine' => 'Responder ahora',
                'relay' => 'Atender ahora',
                default => 'Tomar y atender ahora',
            };
            $busy = 'attend, open, remind, dismiss';
        @endphp
        <div
            wire:key="crm-wa-{{ $current['id'] }}"
            data-crm-wa-case="{{ $current['id'] }}"
            class="crm-wa-backdrop"
            x-cloak
            x-init="arrive()"
            x-show="! held && ! closing"
        >
            <section
                class="crm-wa-dialog"
                role="alertdialog"
                aria-modal="true"
                aria-labelledby="crm-wa-title"
                aria-describedby="crm-wa-detail"
                x-trap.noscroll="! held && ! closing"
            >
                <header class="crm-wa-head">
                    <div class="crm-wa-badge" aria-hidden="true">
                        <span class="crm-wa-ping"></span>
                        <span class="crm-wa-ping is-late"></span>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="13" r="8"/><path d="M12 9v4l2.5 2.5M9 2h6M12 2v3"/></svg>
                    </div>
                    <div class="crm-wa-head-text">
                        <p class="crm-wa-eyebrow">Atención WhatsApp · {{ $current['area'] }}</p>
                        <h2 id="crm-wa-title" class="crm-wa-title">
                            {{ $count === 1 ? 'Un cliente espera sin respuesta' : $count.' clientes esperan sin respuesta' }}
                        </h2>
                        <p class="crm-wa-sub">Más de {{ $relayMinutes }} min sin que nadie de nuestro equipo les conteste.</p>
                    </div>
                    <div class="crm-wa-timer" role="timer" aria-live="off">
                        <span class="crm-wa-timer-label">Esperando</span>
                        <span class="crm-wa-timer-value" x-text="elapsed({{ (int) $current['since'] }})"></span>
                    </div>
                </header>

                <div id="crm-wa-detail" class="crm-wa-body">
                    <div class="crm-wa-client">
                        <span class="crm-wa-avatar" aria-hidden="true">{{ $current['initials'] }}</span>
                        <div class="crm-wa-client-text">
                            <p class="crm-wa-name">{{ $current['name'] }}</p>
                            <p class="crm-wa-phone">{{ $current['phone'] }}</p>
                        </div>
                    </div>

                    <div class="crm-wa-chips">
                        <span class="crm-wa-chip">{{ $current['area'] }}</span>
                        @if ($current['kind'] === 'mine')
                            <span class="crm-wa-chip is-alert">Es tu caso · el cliente espera tu respuesta</span>
                        @elseif ($current['kind'] === 'relay')
                            <span class="crm-wa-chip is-alert">{{ $current['owner'] ? 'Lo atiende '.$current['owner'] : 'Lo atiende un compañero' }} · no ha respondido</span>
                        @else
                            <span class="crm-wa-chip is-alert">Nadie lo ha tomado</span>
                        @endif
                    </div>

                    @if ($current['last_line'])
                        <figure class="crm-wa-bubble">
                            <figcaption class="crm-wa-label">Último mensaje del cliente</figcaption>
                            <blockquote>{{ $current['last_line'] }}</blockquote>
                        </figure>
                    @endif

                    <p class="crm-wa-hint">
                        @if ($current['kind'] === 'mine')
                            Ábrelo y contesta: el cliente lleva <b x-text="minutes({{ (int) $current['since'] }})"></b> esperando.
                        @elseif ($current['kind'] === 'relay')
                            Al atenderlo pasa a ser tuyo y al cliente le llega un aviso del cambio de persona. El bot sigue en pausa.
                        @else
                            Al tomarlo, el bot deja de responder y el cliente recibe tu presentación.
                        @endif
                    </p>

                    @if ($others !== [])
                        <div class="crm-wa-queue">
                            <p class="crm-wa-label">También esperan</p>
                            <ul>
                                @foreach ($others as $other)
                                    <li wire:key="crm-wa-other-{{ $other['id'] }}">
                                        <span class="crm-wa-avatar is-small" aria-hidden="true">{{ $other['initials'] }}</span>
                                        <span class="crm-wa-queue-text">
                                            <span class="crm-wa-queue-name">{{ $other['name'] }}</span>
                                            <span class="crm-wa-queue-meta">
                                                {{ $other['area'] }} ·
                                                @if ($other['kind'] === 'mine')
                                                    tu caso
                                                @elseif ($other['kind'] === 'relay')
                                                    {{ $other['owner'] ? 'lo tiene '.$other['owner'] : 'lo tiene un compañero' }}
                                                @else
                                                    sin tomar
                                                @endif
                                            </span>
                                        </span>
                                        <span class="crm-wa-queue-time" x-text="elapsed({{ (int) $other['since'] }})"></span>
                                        <button
                                            type="button"
                                            class="crm-wa-mini"
                                            wire:click="attend('{{ $other['id'] }}')"
                                            wire:loading.attr="disabled"
                                            wire:target="{{ $busy }}"
                                            aria-label="Atender a {{ $other['name'] }}"
                                        >{{ $other['kind'] === 'mine' ? 'Responder' : 'Atender' }}</button>
                                    </li>
                                @endforeach
                            </ul>
                            @if ($more > 0)
                                <p class="crm-wa-more">y {{ $more }} más esperando en la bandeja</p>
                            @endif
                        </div>
                    @elseif ($more > 0)
                        <p class="crm-wa-more">y {{ $more }} más esperando en la bandeja</p>
                    @endif
                </div>

                <footer class="crm-wa-actions" x-show="! dismissing">
                    <button
                        type="button"
                        data-crm-wa-primary
                        class="crm-wa-btn is-primary"
                        wire:click="attend('{{ $current['id'] }}')"
                        wire:loading.attr="disabled"
                        wire:target="{{ $busy }}"
                    >
                        <span wire:loading.remove wire:target="attend('{{ $current['id'] }}')" class="crm-wa-btn-inner">
                            {{ $primary }}
                            <kbd>Enter</kbd>
                        </span>
                        <span wire:loading wire:target="attend('{{ $current['id'] }}')" class="crm-wa-btn-inner">
                            <span class="crm-wa-spinner" aria-hidden="true"></span>
                            Abriendo el caso…
                        </span>
                    </button>

                    <div class="crm-wa-row">
                        <button
                            type="button"
                            class="crm-wa-btn is-secondary"
                            wire:click="open('{{ $current['id'] }}')"
                            wire:loading.attr="disabled"
                            wire:target="{{ $busy }}"
                        >
                            <span wire:loading.remove wire:target="open">Ver la conversación</span>
                            <span wire:loading wire:target="open">Abriendo…</span>
                        </button>
                        <button
                            type="button"
                            class="crm-wa-btn is-secondary"
                            wire:click="remind"
                            wire:loading.attr="disabled"
                            wire:target="{{ $busy }}"
                        >
                            <span class="crm-wa-btn-inner">Recordar en 1 hora <kbd>Esc</kbd></span>
                        </button>
                    </div>

                    @if ($current['kind'] !== 'mine')
                        <button type="button" class="crm-wa-link" x-on:click="startDismiss()" wire:loading.attr="disabled" wire:target="{{ $busy }}">
                            No volver a mostrar este mensaje
                        </button>
                    @endif
                </footer>

                @if ($current['kind'] !== 'mine')
                    <form
                        class="crm-wa-dismiss"
                        x-show="dismissing"
                        x-cloak
                        x-on:submit.prevent="sendDismiss('{{ $current['id'] }}')"
                    >
                        <span class="crm-wa-dismiss-title" id="crm-wa-reason-title">¿Por qué no vas a atender a {{ $current['name'] }}?</span>
                        <p class="crm-wa-dismiss-help">Dejarás de ver este caso en el aviso. Sigue en la cola para tus compañeros y tu razón queda en el expediente.</p>
                        <div class="crm-wa-reasons" role="radiogroup" aria-labelledby="crm-wa-reason-title">
                            @foreach ($reasons as $value => $label)
                                <button
                                    type="button"
                                    role="radio"
                                    class="crm-wa-reason"
                                    @if ($loop->first) data-crm-wa-choice @endif
                                    x-bind:aria-checked="choice === @js($value)"
                                    x-on:click="pick(@js($value))"
                                >{{ $label }}</button>
                            @endforeach
                        </div>
                        <textarea
                            id="crm-wa-reason"
                            data-crm-wa-reason
                            class="crm-wa-textarea"
                            rows="2"
                            maxlength="{{ $otherMax }}"
                            x-show="choice === '{{ $reasonOther }}'"
                            x-model="other"
                            x-on:keydown.enter="if (! $event.shiftKey) { $event.preventDefault(); sendDismiss('{{ $current['id'] }}'); }"
                            placeholder="Cuéntalo en una línea"
                            aria-label="Otra razón"
                        ></textarea>
                        @error('dismissReason')
                            <div class="crm-wa-dismiss-meta"><span class="crm-wa-error" role="alert">{{ $message }}</span></div>
                        @enderror
                        <div class="crm-wa-row">
                            <button type="button" class="crm-wa-btn is-secondary" x-on:click="cancelDismiss()" wire:loading.attr="disabled" wire:target="dismiss">
                                Cancelar <kbd>Esc</kbd>
                            </button>
                            <button type="submit" class="crm-wa-btn is-danger" x-bind:disabled="! canDismiss()" wire:loading.attr="disabled" wire:target="dismiss">
                                <span wire:loading.remove wire:target="dismiss">Ocultar este caso</span>
                                <span wire:loading wire:target="dismiss" class="crm-wa-btn-inner"><span class="crm-wa-spinner" aria-hidden="true"></span> Guardando…</span>
                            </button>
                        </div>
                    </form>
                @endif
            </section>
        </div>
    @endif

    <style>
        .crm-wa-backdrop {
            position: fixed;
            inset: 0;
            z-index: 75;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
            background: rgba(69, 10, 10, 0.55);
            backdrop-filter: blur(6px);
            -webkit-backdrop-filter: blur(6px);
        }
        @keyframes crm-wa-in {
            from { opacity: 0; transform: translateY(8px) scale(0.97); }
            to { opacity: 1; transform: none; }
        }
        .crm-wa-dialog {
            width: 100%;
            max-width: 540px;
            max-height: calc(100vh - 32px);
            overflow-y: auto;
            box-sizing: border-box;
            border-radius: 20px;
            background: #ffffff;
            color: #0f172a;
            box-shadow: 0 30px 60px -12px rgba(127, 29, 29, 0.55), 0 0 0 2px rgba(220, 38, 38, 0.55);
            font-size: 14px;
            animation: crm-wa-in 0.24s cubic-bezier(0.2, 0.9, 0.3, 1.15);
        }
        .crm-wa-head {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 18px 20px;
            border-radius: 20px 20px 0 0;
            color: #ffffff;
            background: linear-gradient(135deg, #dc2626 0%, #9f1239 100%);
        }
        .crm-wa-badge {
            position: relative;
            flex: none;
            width: 48px;
            height: 48px;
            display: grid;
            place-items: center;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.2);
        }
        .crm-wa-badge svg { width: 26px; height: 26px; position: relative; }
        .crm-wa-ping {
            position: absolute;
            inset: 0;
            border-radius: 999px;
            border: 2px solid rgba(255, 255, 255, 0.75);
            animation: crm-wa-ping 1.4s cubic-bezier(0, 0, 0.2, 1) infinite;
        }
        .crm-wa-ping.is-late { animation-delay: 0.7s; }
        @keyframes crm-wa-ping {
            0% { transform: scale(1); opacity: 0.9; }
            100% { transform: scale(1.75); opacity: 0; }
        }
        .crm-wa-head-text { flex: 1; min-width: 0; }
        .crm-wa-eyebrow { margin: 0; font-size: 11.5px; font-weight: 600; letter-spacing: 0.06em; text-transform: uppercase; opacity: 0.9; }
        .crm-wa-title { margin: 2px 0 0; font-size: 19px; font-weight: 700; line-height: 1.25; }
        .crm-wa-sub { margin: 3px 0 0; font-size: 12.5px; opacity: 0.92; }
        .crm-wa-timer {
            flex: none;
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            padding: 6px 10px;
            border-radius: 12px;
            background: rgba(255, 255, 255, 0.18);
            animation: crm-wa-pulse 1.2s ease-in-out infinite;
        }
        @keyframes crm-wa-pulse { 50% { background: rgba(255, 255, 255, 0.36); } }
        .crm-wa-timer-label { font-size: 10.5px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; opacity: 0.9; }
        .crm-wa-timer-value { font-size: 18px; font-weight: 700; font-variant-numeric: tabular-nums; line-height: 1.2; }
        .crm-wa-body { display: flex; flex-direction: column; gap: 14px; padding: 18px 20px 4px; }
        .crm-wa-client { display: flex; align-items: center; gap: 12px; }
        .crm-wa-avatar {
            flex: none;
            width: 46px;
            height: 46px;
            display: grid;
            place-items: center;
            border-radius: 999px;
            background: #fee2e2;
            color: #b91c1c;
            font-weight: 700;
            font-size: 16px;
        }
        .crm-wa-avatar.is-small { width: 32px; height: 32px; font-size: 12px; }
        .crm-wa-client-text { min-width: 0; }
        .crm-wa-name { margin: 0; font-size: 18px; font-weight: 700; overflow-wrap: anywhere; }
        .crm-wa-phone { margin: 2px 0 0; color: #64748b; font-variant-numeric: tabular-nums; }
        .crm-wa-chips { display: flex; flex-wrap: wrap; gap: 6px; }
        .crm-wa-chip { display: inline-flex; align-items: center; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; background: #f1f5f9; color: #334155; }
        .crm-wa-chip.is-alert { background: #fee2e2; color: #991b1b; }
        .crm-wa-label { display: block; margin: 0 0 4px; font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; color: #64748b; }
        .crm-wa-bubble { margin: 0; }
        .crm-wa-bubble blockquote {
            margin: 0;
            padding: 10px 14px;
            border-radius: 4px 14px 14px 14px;
            border-left: 3px solid #f87171;
            background: #fef2f2;
            color: #1e293b;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }
        .crm-wa-hint { margin: 0; font-size: 12.5px; color: #64748b; }
        .crm-wa-hint b { color: #b91c1c; }
        .crm-wa-queue ul { list-style: none; margin: 0; padding: 0; border: 1px solid #fecaca; border-radius: 12px; overflow: hidden; }
        .crm-wa-queue li { display: flex; align-items: center; gap: 10px; padding: 8px 10px; }
        .crm-wa-queue li + li { border-top: 1px solid #fecaca; }
        .crm-wa-queue-text { flex: 1; min-width: 0; display: flex; flex-direction: column; }
        .crm-wa-queue-name { font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .crm-wa-queue-meta { font-size: 12px; color: #64748b; }
        .crm-wa-queue-time { font-size: 12.5px; font-weight: 700; font-variant-numeric: tabular-nums; color: #dc2626; }
        .crm-wa-mini { padding: 6px 12px; border: 0; border-radius: 8px; background: #fee2e2; color: #991b1b; font-size: 12.5px; font-weight: 700; cursor: pointer; }
        .crm-wa-mini:hover { background: #fecaca; }
        .crm-wa-more { margin: 6px 0 0; font-size: 12.5px; color: #64748b; text-align: center; }
        .crm-wa-actions { display: flex; flex-direction: column; gap: 10px; padding: 16px 20px 18px; }
        .crm-wa-row { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .crm-wa-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 44px;
            padding: 0 14px;
            border-radius: 12px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            transition: background-color 0.15s, transform 0.05s;
        }
        .crm-wa-btn:active { transform: translateY(1px); }
        .crm-wa-btn:disabled, .crm-wa-mini:disabled { opacity: 0.55; cursor: wait; }
        .crm-wa-btn.is-primary { min-height: 52px; border: 0; background: #dc2626; color: #ffffff; font-size: 15.5px; box-shadow: 0 8px 18px -6px rgba(220, 38, 38, 0.65); }
        .crm-wa-btn.is-primary:hover { background: #b91c1c; }
        .crm-wa-btn.is-secondary { border: 1px solid #cbd5e1; background: #ffffff; color: #334155; }
        .crm-wa-btn.is-secondary:hover { background: #f8fafc; }
        .crm-wa-btn-inner { display: inline-flex; align-items: center; gap: 8px; }
        .crm-wa-btn kbd { padding: 1px 6px; border-radius: 6px; font: 600 11px/1.5 ui-sans-serif, system-ui, sans-serif; background: rgba(15, 23, 42, 0.08); color: inherit; }
        .crm-wa-btn.is-primary kbd { background: rgba(255, 255, 255, 0.22); }
        .crm-wa-btn:focus-visible, .crm-wa-mini:focus-visible { outline: 3px solid #fca5a5; outline-offset: 2px; }
        .crm-wa-link { align-self: center; margin-top: 2px; padding: 4px 8px; border: 0; background: none; color: #b91c1c; font-size: 13px; font-weight: 600; text-decoration: underline; text-underline-offset: 3px; cursor: pointer; }
        .crm-wa-link:hover { color: #7f1d1d; }
        .crm-wa-link:focus-visible { outline: 3px solid #fca5a5; outline-offset: 2px; border-radius: 6px; }
        .crm-wa-dismiss { display: flex; flex-direction: column; gap: 8px; padding: 16px 20px 18px; border-top: 1px solid #fecaca; }
        .crm-wa-dismiss-title { font-size: 15px; font-weight: 700; }
        .crm-wa-dismiss-help { margin: 0; font-size: 12.5px; color: #64748b; }
        .crm-wa-reasons { display: flex; flex-wrap: wrap; gap: 8px; }
        .crm-wa-reason { padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 999px; background: #ffffff; color: inherit; font: 600 13px/1.2 ui-sans-serif, system-ui, sans-serif; cursor: pointer; }
        .crm-wa-reason:hover { border-color: #f87171; }
        .crm-wa-reason[aria-checked=true] { border-color: #b91c1c; background: #b91c1c; color: #ffffff; }
        .crm-wa-reason:focus-visible { outline: 3px solid #fca5a5; outline-offset: 2px; }
        .dark .crm-wa-reason { background: rgba(15, 23, 42, 0.6); border-color: rgba(148, 163, 184, 0.4); }
        .dark .crm-wa-reason[aria-checked=true] { background: #b91c1c; border-color: #b91c1c; color: #ffffff; }
        .crm-wa-textarea { width: 100%; box-sizing: border-box; min-height: 84px; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 12px; background: #ffffff; color: inherit; font: inherit; resize: vertical; }
        .crm-wa-textarea:focus { outline: 3px solid #fca5a5; outline-offset: 0; border-color: #f87171; }
        .crm-wa-dismiss-meta { min-height: 18px; font-size: 12px; color: #64748b; }
        .crm-wa-error { color: #b91c1c; font-weight: 600; }
        .crm-wa-btn.is-danger { border: 0; background: #b91c1c; color: #ffffff; }
        .crm-wa-btn.is-danger:hover { background: #991b1b; }
        .crm-wa-btn.is-danger:disabled { opacity: 0.5; cursor: not-allowed; }
        .crm-wa-spinner { width: 16px; height: 16px; border: 2px solid rgba(255, 255, 255, 0.45); border-top-color: #ffffff; border-radius: 999px; animation: crm-wa-spin 0.8s linear infinite; }
        @keyframes crm-wa-spin { to { transform: rotate(360deg); } }
        @media (max-width: 520px) {
            .crm-wa-backdrop { align-items: flex-end; padding: 0; }
            .crm-wa-dialog { max-width: none; border-radius: 20px 20px 0 0; max-height: 92vh; }
            .crm-wa-head { padding: 16px; }
            .crm-wa-timer { display: none; }
            .crm-wa-body { padding: 16px 16px 4px; }
            .crm-wa-actions { padding: 14px 16px 18px; }
            .crm-wa-btn kbd { display: none; }
        }
        @media (prefers-reduced-motion: reduce) {
            .crm-wa-ping, .crm-wa-timer, .crm-wa-spinner, .crm-wa-dialog { animation: none; }
        }
        .dark .crm-wa-dialog { background: #0f172a; color: #e2e8f0; box-shadow: 0 30px 60px -12px rgba(0, 0, 0, 0.7), 0 0 0 2px rgba(248, 113, 113, 0.5); }
        .dark .crm-wa-name { color: #f8fafc; }
        .dark .crm-wa-phone, .dark .crm-wa-label, .dark .crm-wa-hint, .dark .crm-wa-queue-meta, .dark .crm-wa-more { color: #94a3b8; }
        .dark .crm-wa-hint b { color: #fca5a5; }
        .dark .crm-wa-chip { background: #1e293b; color: #cbd5e1; }
        .dark .crm-wa-chip.is-alert, .dark .crm-wa-avatar, .dark .crm-wa-mini { background: rgba(239, 68, 68, 0.18); color: #fca5a5; }
        .dark .crm-wa-bubble blockquote { background: rgba(239, 68, 68, 0.1); color: #e2e8f0; }
        .dark .crm-wa-queue ul, .dark .crm-wa-queue li + li { border-color: rgba(248, 113, 113, 0.3); }
        .dark .crm-wa-queue-time { color: #f87171; }
        .dark .crm-wa-btn.is-secondary { border-color: #475569; background: #1e293b; color: #e2e8f0; }
        .dark .crm-wa-btn.is-secondary:hover { background: #273449; }
        .dark .crm-wa-btn kbd { background: rgba(255, 255, 255, 0.1); }
        .dark .crm-wa-link { color: #fca5a5; }
        .dark .crm-wa-dismiss { border-color: rgba(248, 113, 113, 0.3); }
        .dark .crm-wa-dismiss-help, .dark .crm-wa-dismiss-meta { color: #94a3b8; }
        .dark .crm-wa-textarea { background: #1e293b; border-color: #475569; }
        .dark .crm-wa-error { color: #fca5a5; }
    </style>
</div>
