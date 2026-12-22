@php
    use App\Support\Filament\InternalPanelsQuickNavigation;
    use Filament\Facades\Filament;

    $hostPanelId = Filament::getCurrentPanel()?->getId();
    $items = InternalPanelsQuickNavigation::navigationItems(is_string($hostPanelId) ? $hostPanelId : null);
    $currentPanelId = $hostPanelId;
@endphp

@if (count($items) > 0)
<div
    class="fi-business-panel-stepper-root hidden min-w-0 max-w-full flex-1 flex-col gap-0.5 py-1.5 lg:flex"
    data-fi-business-panel-stepper
>
    <nav
        class="fi-business-panel-stepper-scroll scrollbar-thin min-w-0"
        aria-label="{{ __('Accesos rápidos a módulos y crear ticket') }}"
    >
        <div class="fi-business-panel-stepper-track">
            @foreach ($items as $index => $item)
                @php
                    $isCurrent = ($item['panel_id'] ?? null) !== null && $item['panel_id'] === $currentPanelId;
                    $tone = (int) $item['tone'];
                    $z = $index + 1;
                    $isAccessible = ($item['accessible'] ?? true) === true;
                @endphp
                @if ($item['kind'] === 'doctor-case-intake')
                    <button
                        type="button"
                        class="fi-business-panel-stepper-segment fi-business-panel-stepper-segment--tone-{{ $tone }}"
                        style="z-index: {{ $z }};"
                        title="{{ __('Crear o asignar un caso a un paciente') }}"
                        aria-label="{{ __('Crear o asignar un caso a un paciente') }}"
                        x-on:click="Livewire.dispatch('telemedicine-doctor-intake-open')"
                    >
                @elseif ($item['kind'] === 'operations-chat')
                    <button
                        type="button"
                        class="fi-business-panel-stepper-segment fi-business-panel-stepper-segment--tone-{{ $tone }} fi-business-panel-stepper-segment--operations-chat"
                        style="z-index: {{ $z }};"
                        title="{{ __('Abrir chat de casos en seguimiento') }}"
                        aria-label="{{ __('Abrir chat de casos en seguimiento') }}"
                        x-data="{ chatUnread: 0 }"
                        x-on:operations-case-chat-unread-updated.window="chatUnread = Number($event.detail?.totalUnread ?? 0)"
                        x-bind:class="{ 'has-chat-unread': chatUnread > 0 }"
                        x-on:click="Livewire.dispatch('operations-case-chat-open')"
                    >
                        <span
                            class="fi-business-panel-stepper-chat-unread-badge"
                            x-show="chatUnread > 0"
                            x-cloak
                            x-text="chatUnread > 9 ? '9+' : chatUnread"
                            aria-hidden="true"
                        ></span>
                @else
                <a
                    @if ($isAccessible)
                        href="{{ $item['url'] }}"
                    @else
                        href="#"
                        x-on:click.prevent="
                            new FilamentNotification()
                                .title(@js(__('Sin acceso al módulo')))
                                .body(@js($item['denied_message'] ?? InternalPanelsQuickNavigation::panelAccessDeniedMessage($item['label'])))
                                .warning()
                                .send()
                        "
                    @endif
                    class="fi-business-panel-stepper-segment fi-business-panel-stepper-segment--tone-{{ $tone }} @if ($item['kind'] === 'ticket') fi-business-panel-stepper-segment--ticket @endif @if (($item['panel_id'] ?? null) === 'business') fi-business-panel-stepper-segment--business @endif @if (($item['panel_id'] ?? null) === 'operations') fi-business-panel-stepper-segment--operations @endif @if (($item['panel_id'] ?? null) === 'marketing') fi-business-panel-stepper-segment--marketing @endif @if ($isCurrent) fi-business-panel-stepper-segment--current @endif @if (! $isAccessible) fi-business-panel-stepper-segment--restricted @endif"
                    style="z-index: {{ $z }};"
                    @if ($item['kind'] === 'ticket')
                        title="{{ __('Crear ticket de soporte') }}"
                    @else
                        title="{{ $item['label'] }}"
                    @endif
                >
                @endif
                    <span class="fi-business-panel-stepper-badge" aria-hidden="true">
                        @include('filament.panels.partials.internal-quick-nav-icon', ['item' => $item])
                    </span>
                    <span class="fi-business-panel-stepper-text">
                        <span class="fi-business-panel-stepper-title">{{ $item['label'] }}</span>
                        <span class="fi-business-panel-stepper-sub">{{ $item['subtitle'] }}</span>
                    </span>
                @if (in_array($item['kind'], ['operations-chat', 'doctor-case-intake'], true))
                    </button>
                @else
                </a>
                @endif
            @endforeach
        </div>
    </nav>

    {{-- Desde 1024 px se ven los óvalos (debajo va el desplegable de internal-quick-nav-mobile). Regla propia:
         el tema compilado no trae lg:flex y sin ella los óvalos quedarían ocultos también en escritorio. --}}
    @once
        <style>
            @media (min-width: 1024px) { .fi-business-panel-stepper-root[data-fi-business-panel-stepper] { display: flex; } }
        </style>
    @endonce
</div>
@endif
