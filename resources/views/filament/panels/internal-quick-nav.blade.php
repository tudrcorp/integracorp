@php
    use App\Support\Filament\InternalPanelsQuickNavigation;
    use Filament\Facades\Filament;

    $hostPanelId = Filament::getCurrentPanel()?->getId();
    $items = InternalPanelsQuickNavigation::navigationItems(is_string($hostPanelId) ? $hostPanelId : null);
    $currentPanelId = $hostPanelId;
@endphp

@if (count($items) > 0)
<div
    class="fi-business-panel-stepper-root hidden min-w-0 max-w-full flex-1 flex-col gap-0.5 py-1.5 sm:flex"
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
                        @if ($item['kind'] === 'ticket')
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="size-[0.9rem]">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                            </svg>
                        @elseif ($item['kind'] === 'operations-chat')
                            <x-filament::icon icon="heroicon-o-chat-bubble-bottom-center-text" class="size-[0.9rem]" />
                        @elseif ($item['kind'] === 'doctor-case-intake')
                            <x-filament::icon icon="heroicon-o-user-plus" class="size-[0.9rem]" />
                        @else
                            @switch($item['panel_id'])
                                @case('business')
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" class="size-[0.9rem]">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M20.25 14.15v4.25c0 1.094-.787 2.036-1.872 2.18-2.087.277-4.216.42-6.378.42s-4.291-.143-6.378-.42c-1.085-.144-1.872-1.086-1.872-2.18v-4.25m16.5 0a2.18 2.18 0 0 0 .75-1.661V8.706c0-1.081-.768-2.015-1.837-2.175a48.114 48.114 0 0 0-3.413-.387m4.5 8.006c-.194.165-.42.295-.673.38A23.978 23.978 0 0 1 12 15.75c-2.648 0-5.195-.429-7.577-1.22a2.016 2.016 0 0 1-.673-.38m0 0A2.18 2.18 0 0 1 3 12.489V8.706c0-1.081.768-2.015 1.837-2.175a48.111 48.111 0 0 1 3.413-.387m7.5 0V5.25A2.25 2.25 0 0 0 13.5 3h-3a2.25 2.25 0 0 0-2.25 2.25v.894m7.5 0a48.667 48.667 0 0 0-7.5 0M12 12.75h.008v.008H12v-.008Z" />
                                    </svg>
                                    @break
                                @case('administration')
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" class="size-[0.9rem]">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v12m-3-2.818.879.659c1.171.879 3.07.879 4.242 0 1.172-.879 1.172-2.303 0-3.182C13.536 12.219 12.768 12 12 12c-.725 0-1.45-.22-2.003-.659-1.106-.879-1.106-2.303 0-3.182s2.9-.879 4.006 0l.415.33M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                                    </svg>
                                    @break
                                @case('operations')
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" class="size-[0.9rem]">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 7.125C2.25 6.504 2.754 6 3.375 6h6c.621 0 1.125.504 1.125 1.125v3.75c0 .621-.504 1.125-1.125 1.125h-6a1.125 1.125 0 0 1-1.125-1.125v-3.75ZM14.25 8.625c0-.621.504-1.125 1.125-1.125h5.25c.621 0 1.125.504 1.125 1.125v8.25c0 .621-.504 1.125-1.125 1.125h-5.25a1.125 1.125 0 0 1-1.125-1.125v-8.25ZM3.75 16.125c0-.621.504-1.125 1.125-1.125h5.25c.621 0 1.125.504 1.125 1.125v2.25c0 .621-.504 1.125-1.125 1.125h-5.25a1.125 1.125 0 0 1-1.125-1.125v-2.25Z" />
                                    </svg>
                                    @break
                                @case('marketing')
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" class="size-[0.9rem]">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 18v-5.25m0 0a6.01 6.01 0 0 0 1.5-.189m-1.5.189a6.01 6.01 0 0 1-1.5-.189m3.75 7.478a12.06 12.06 0 0 1-4.5 0m3.75 2.383a14.406 14.406 0 0 1-3 0M14.25 18v-.192c0-.983.658-1.823 1.508-2.316a7.5 7.5 0 1 0-7.517 0c.85.493 1.509 1.333 1.509 2.316V18" />
                                    </svg>
                                    @break
                                @case('projects')
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" class="size-[0.9rem]">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 18v-5.25m0 0a6.01 6.01 0 0 0 1.5-.189m-1.5.189a6.01 6.01 0 0 1-1.5-.189m3.75 7.478a12.06 12.06 0 0 1-4.5 0m3.75 2.383a14.406 14.406 0 0 1-3 0M14.25 18v-.192c0-.983.658-1.823 1.508-2.316a7.5 7.5 0 1 0-7.517 0c.85.493 1.509 1.333 1.509 2.316V18" />
                                    </svg>
                                    @break
                                @case('metrics')
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" class="size-[0.9rem]">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 0 1 3 19.875v-6.75ZM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V8.625ZM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V4.125Z" />
                                    </svg>
                                    @break
                                @default
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.75" stroke="currentColor" class="size-[0.9rem]">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 0 1 6 3.75h2.25A2.25 2.25 0 0 1 10.5 6v2.25a2.25 2.25 0 0 1-2.25 2.25H6a2.25 2.25 0 0 1-2.25-2.25V6ZM3.75 15.75A2.25 2.25 0 0 1 6 13.5h2.25a2.25 2.25 0 0 1 2.25 2.25V18a2.25 2.25 0 0 1-2.25 2.25H6A2.25 2.25 0 0 1 3.75 18v-2.25ZM13.5 6a2.25 2.25 0 0 1 2.25-2.25H18A2.25 2.25 0 0 1 20.25 6v2.25A2.25 2.25 0 0 1 18 10.5h-2.25a2.25 2.25 0 0 1-2.25-2.25V6ZM13.5 15.75a2.25 2.25 0 0 1 2.25-2.25H18a2.25 2.25 0 0 1 2.25 2.25V18A2.25 2.25 0 0 1 18 20.25h-2.25A2.25 2.25 0 0 1 13.5 18v-2.25Z" />
                                    </svg>
                                    @break
                            @endswitch
                        @endif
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
</div>
@endif
