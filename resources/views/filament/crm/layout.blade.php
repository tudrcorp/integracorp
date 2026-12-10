{{-- Bandeja de WhatsApp a pantalla completa: sin menú lateral ni barra superior. El botón «Volver a IntegraCorp» y la campana viven en la propia bandeja. --}}
<x-filament-panels::layout.base :livewire="$livewire ?? null" class="crm-fullscreen">
    {{ $slot }}
</x-filament-panels::layout.base>
