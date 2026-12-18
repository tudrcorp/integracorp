@php
    use App\Support\Filament\InternalPanelsQuickNavigation;
    use Filament\Facades\Filament;

    $hostPanelId = Filament::getCurrentPanel()?->getId();
    $items = InternalPanelsQuickNavigation::navigationItems(is_string($hostPanelId) ? $hostPanelId : null);
    $hasCaseChat = collect($items)->contains(fn (array $item): bool => $item['kind'] === 'operations-chat');
@endphp

{{--
    Celular y tablet (< 1024 px): los mismos accesos de los óvalos (internal-quick-nav) en un desplegable
    justo antes de la foto del usuario. En lg+ (escritorio) no existe: allí siguen los óvalos.
--}}
@if (count($items) > 0)
<div
    class="fi-quick-nav-mobile lg:hidden"
    data-fi-quick-nav-mobile
    x-data="{
        open: false,
        top: 64,
        chatUnread: 0,
        toggle() {
            if (! this.open) {
                this.top = Math.round(this.$refs.trigger.getBoundingClientRect().bottom + 8);
            }
            this.open = ! this.open;
        },
        close(focus = false) {
            this.open = false;
            if (focus) {
                this.$refs.trigger.focus();
            }
        },
    }"
    x-on:keydown.escape.window="if (open) close(true)"
    x-on:resize.window="close()"
    @if ($hasCaseChat)
        x-on:operations-case-chat-unread-updated.window="chatUnread = Number($event.detail?.totalUnread ?? 0)"
    @endif
>
    <button
        type="button"
        x-ref="trigger"
        class="fi-quick-nav-mobile-trigger"
        x-on:click="toggle()"
        x-bind:aria-expanded="open.toString()"
        aria-haspopup="true"
        aria-controls="fi-quick-nav-mobile-panel"
        aria-label="{{ __('Módulos y accesos rápidos') }}"
        title="{{ __('Módulos y accesos rápidos') }}"
    >
        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" class="size-5" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 0 1 6 3.75h2.25A2.25 2.25 0 0 1 10.5 6v2.25a2.25 2.25 0 0 1-2.25 2.25H6a2.25 2.25 0 0 1-2.25-2.25V6ZM3.75 15.75A2.25 2.25 0 0 1 6 13.5h2.25a2.25 2.25 0 0 1 2.25 2.25V18a2.25 2.25 0 0 1-2.25 2.25H6A2.25 2.25 0 0 1 3.75 18v-2.25ZM13.5 6a2.25 2.25 0 0 1 2.25-2.25H18A2.25 2.25 0 0 1 20.25 6v2.25A2.25 2.25 0 0 1 18 10.5h-2.25a2.25 2.25 0 0 1-2.25-2.25V6ZM13.5 15.75a2.25 2.25 0 0 1 2.25-2.25H18a2.25 2.25 0 0 1 2.25 2.25V18A2.25 2.25 0 0 1 18 20.25h-2.25A2.25 2.25 0 0 1 13.5 18v-2.25Z" />
        </svg>
        <span class="fi-quick-nav-mobile-dot" x-show="chatUnread > 0" x-cloak aria-hidden="true"></span>
    </button>

    <div
        id="fi-quick-nav-mobile-panel"
        class="fi-quick-nav-mobile-panel"
        x-show="open"
        x-cloak
        x-transition:enter="fi-quick-nav-mobile-enter"
        x-transition:enter-start="fi-quick-nav-mobile-enter-start"
        x-transition:leave="fi-quick-nav-mobile-leave"
        x-transition:leave-end="fi-quick-nav-mobile-enter-start"
        x-on:click.outside="if (! $refs.trigger.contains($event.target)) close()"
        x-bind:style="'top: ' + top + 'px'"
    >
        <p class="fi-quick-nav-mobile-heading">{{ __('Módulos y accesos rápidos') }}</p>

        <nav class="fi-quick-nav-mobile-list" aria-label="{{ __('Accesos rápidos a módulos y crear ticket') }}">
            @foreach ($items as $item)
                @php
                    $isCurrent = ($item['panel_id'] ?? null) !== null && $item['panel_id'] === $hostPanelId;
                    $isAccessible = ($item['accessible'] ?? true) === true;
                    $toneClass = match (true) {
                        $item['kind'] === 'operations-chat' => 'fi-quick-nav-mobile-badge--chat',
                        ($item['panel_id'] ?? null) === 'operations' => 'fi-quick-nav-mobile-badge--operations',
                        default => 'fi-quick-nav-mobile-badge--tone-'.(int) $item['tone'],
                    };
                    $itemClass = 'fi-quick-nav-mobile-item'
                        .($isCurrent ? ' fi-quick-nav-mobile-item--current' : '')
                        .(! $isAccessible ? ' fi-quick-nav-mobile-item--restricted' : '');
                @endphp

                @if ($item['kind'] === 'doctor-case-intake')
                    <button type="button" class="{{ $itemClass }}" x-on:click="close(); Livewire.dispatch('telemedicine-doctor-intake-open')">
                @elseif ($item['kind'] === 'operations-chat')
                    <button type="button" class="{{ $itemClass }}" x-on:click="close(); Livewire.dispatch('operations-case-chat-open')">
                @elseif ($isAccessible)
                    <a href="{{ $item['url'] }}" class="{{ $itemClass }}" x-on:click="close()" @if ($isCurrent) aria-current="page" @endif>
                @else
                    <a
                        href="#"
                        class="{{ $itemClass }}"
                        x-on:click.prevent="
                            close();
                            new FilamentNotification()
                                .title(@js(__('Sin acceso al módulo')))
                                .body(@js($item['denied_message'] ?? InternalPanelsQuickNavigation::panelAccessDeniedMessage($item['label'])))
                                .warning()
                                .send()
                        "
                    >
                @endif
                        <span class="fi-quick-nav-mobile-badge {{ $toneClass }}" aria-hidden="true">
                            @include('filament.panels.partials.internal-quick-nav-icon', ['item' => $item])
                        </span>
                        <span class="fi-quick-nav-mobile-text">
                            <span class="fi-quick-nav-mobile-title">{{ $item['label'] }}</span>
                            <span class="fi-quick-nav-mobile-sub">
                                {{ $item['subtitle'] }}@if ($isCurrent) · {{ __('Estás aquí') }}@endif @if (! $isAccessible) · {{ __('Sin acceso') }}@endif
                            </span>
                        </span>
                        @if ($item['kind'] === 'operations-chat')
                            <span class="fi-quick-nav-mobile-count" x-show="chatUnread > 0" x-cloak x-text="chatUnread > 9 ? '9+' : chatUnread"></span>
                        @endif
                @if (in_array($item['kind'], ['operations-chat', 'doctor-case-intake'], true))
                    </button>
                @else
                    </a>
                @endif
            @endforeach
        </nav>
    </div>

    @once
        <style>
            .fi-quick-nav-mobile { position: relative; display: flex; align-items: center; margin-inline-end: 0.25rem; }
            @media (min-width: 1024px) { .fi-quick-nav-mobile { display: none !important; } }
            .fi-quick-nav-mobile-trigger {
                position: relative; display: inline-flex; align-items: center; justify-content: center;
                width: 2.25rem; height: 2.25rem; border-radius: 9999px; color: #0f172a;
                background: linear-gradient(180deg, #ffffff 0%, #f1f5f9 100%);
                border: 1px solid rgba(148, 163, 184, 0.45);
                box-shadow: 0 1px 2px rgba(0, 0, 0, 0.06), 0 4px 12px rgba(15, 23, 42, 0.08);
                transition: transform 0.15s ease;
            }
            .fi-quick-nav-mobile-trigger:active { transform: scale(0.95); }
            .fi-quick-nav-mobile-trigger:focus-visible { outline: 2px solid #0ea5e9; outline-offset: 2px; }
            .fi-quick-nav-mobile-trigger[aria-expanded="true"] { color: #fff; background: linear-gradient(180deg, #3b82f6 0%, #1d4ed8 100%); border-color: rgba(191, 219, 254, 0.35); }
            .dark .fi-quick-nav-mobile-trigger { color: #f8fafc; background: linear-gradient(180deg, #1e293b 0%, #0f172a 100%); border-color: rgba(148, 163, 184, 0.22); }
            .dark .fi-quick-nav-mobile-trigger[aria-expanded="true"] { background: linear-gradient(180deg, #2563eb 0%, #1e3a8a 100%); }
            .fi-quick-nav-mobile-dot {
                position: absolute; top: -0.1rem; right: -0.1rem; width: 0.65rem; height: 0.65rem; border-radius: 9999px;
                background: #ff3b5c; box-shadow: 0 0 0 2px #fff;
            }
            .dark .fi-quick-nav-mobile-dot { box-shadow: 0 0 0 2px #0f172a; }
            .fi-quick-nav-mobile-panel {
                position: fixed; right: 0.75rem; left: auto; z-index: 50;
                width: min(20rem, calc(100vw - 1.5rem)); max-height: calc(100dvh - 6rem); overflow-y: auto;
                padding: 0.5rem; border-radius: 1.25rem;
                background: rgba(255, 255, 255, 0.96); backdrop-filter: blur(16px); -webkit-backdrop-filter: blur(16px);
                border: 1px solid rgba(148, 163, 184, 0.35);
                box-shadow: 0 12px 32px rgba(15, 23, 42, 0.18), 0 2px 6px rgba(15, 23, 42, 0.08);
            }
            .dark .fi-quick-nav-mobile-panel { background: rgba(15, 23, 42, 0.96); border-color: rgba(148, 163, 184, 0.18); box-shadow: 0 12px 32px rgba(0, 0, 0, 0.5); }
            .fi-quick-nav-mobile-enter, .fi-quick-nav-mobile-leave { transition: opacity 0.14s ease, transform 0.14s ease; }
            .fi-quick-nav-mobile-enter-start { opacity: 0; transform: translateY(-4px) scale(0.98); }
            .fi-quick-nav-mobile-heading { padding: 0.25rem 0.5rem 0.5rem; font-size: 0.7rem; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase; color: #64748b; }
            .dark .fi-quick-nav-mobile-heading { color: #94a3b8; }
            .fi-quick-nav-mobile-list { display: flex; flex-direction: column; gap: 0.125rem; }
            .fi-quick-nav-mobile-item {
                display: flex; width: 100%; align-items: center; gap: 0.75rem; min-height: 3rem;
                padding: 0.5rem; border-radius: 0.9rem; text-align: start; color: #0f172a; transition: background-color 0.15s ease;
            }
            .fi-quick-nav-mobile-item:hover, .fi-quick-nav-mobile-item:focus-visible { background: rgba(148, 163, 184, 0.14); outline: none; }
            .dark .fi-quick-nav-mobile-item { color: #f8fafc; }
            .dark .fi-quick-nav-mobile-item:hover, .dark .fi-quick-nav-mobile-item:focus-visible { background: rgba(148, 163, 184, 0.12); }
            .fi-quick-nav-mobile-item--current { background: rgba(14, 165, 233, 0.12); box-shadow: inset 0 0 0 1px rgba(14, 165, 233, 0.35); }
            .fi-quick-nav-mobile-item--restricted { opacity: 0.55; }
            .fi-quick-nav-mobile-badge {
                display: inline-flex; flex-shrink: 0; align-items: center; justify-content: center;
                width: 2rem; height: 2rem; border-radius: 9999px; border: 1px solid transparent;
            }
            .fi-quick-nav-mobile-badge--tone-0 { background: linear-gradient(180deg, #ffffff 0%, #f1f5f9 100%); color: #0f172a; border-color: rgba(148, 163, 184, 0.45); }
            .dark .fi-quick-nav-mobile-badge--tone-0 { background: linear-gradient(180deg, #1e293b 0%, #0f172a 100%); color: #f8fafc; border-color: rgba(148, 163, 184, 0.22); }
            .fi-quick-nav-mobile-badge--tone-1 { background: linear-gradient(180deg, #e0f2fe 0%, #bae6fd 100%); color: #0c4a6e; border-color: rgba(125, 211, 252, 0.65); }
            .dark .fi-quick-nav-mobile-badge--tone-1 { background: linear-gradient(180deg, #0c4a6e 0%, #075985 100%); color: #ecfeff; }
            .fi-quick-nav-mobile-badge--tone-2 { background: linear-gradient(180deg, #3b82f6 0%, #1d4ed8 100%); color: #fff; }
            .fi-quick-nav-mobile-badge--tone-3 { background: linear-gradient(180deg, #0f172a 0%, #020617 100%); color: #f8fafc; border-color: rgba(148, 163, 184, 0.22); }
            .fi-quick-nav-mobile-badge--operations { background: linear-gradient(180deg, #22c55e 0%, #16a34a 100%); color: #fff; }
            .fi-quick-nav-mobile-badge--chat { background: linear-gradient(180deg, #38bdf8 0%, #007AFF 100%); color: #fff; }
            .fi-quick-nav-mobile-badge svg { width: 1rem; height: 1rem; }
            .fi-quick-nav-mobile-text { display: flex; min-width: 0; flex: 1 1 auto; flex-direction: column; line-height: 1.2; }
            .fi-quick-nav-mobile-title { font-size: 0.875rem; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .fi-quick-nav-mobile-sub { font-size: 0.72rem; color: #64748b; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .dark .fi-quick-nav-mobile-sub { color: #94a3b8; }
            .fi-quick-nav-mobile-count {
                flex-shrink: 0; min-width: 1.35rem; padding: 0.1rem 0.4rem; border-radius: 9999px;
                background: #ff3b5c; color: #fff; font-size: 0.7rem; font-weight: 700; text-align: center;
            }
        </style>
    @endonce
</div>
@endif
