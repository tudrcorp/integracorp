<x-filament-panels::page>
    @if ($this->pendingQuotes !== [])
        {{-- Misma decisión que la notificación, por si el analista la cerró: aprobar todas, una por una, o dejar solo las cotizaciones. --}}
        @php($many = count($this->pendingQuotes) > 1)
        <div
            role="status"
            style="display: flex; flex-direction: column; gap: 12px; padding: 14px 16px; border-radius: 14px; border: 1px solid rgba(16, 185, 129, .45); background: rgba(16, 185, 129, .08)"
        >
            <div style="font-size: .9rem; line-height: 1.45">
                <strong>Servicios registrados.</strong>
                {{ $many ? '¿Desea aprobar las cotizaciones y generar las órdenes de servicio ahora?' : '¿Desea aprobar la cotización y generar la orden de servicio ahora?' }}
            </div>

            <div style="display: flex; flex-direction: column; gap: 8px">
                @foreach ($this->pendingQuotes as $quote)
                    <div
                        wire:key="retail-quote-{{ $quote['id'] }}"
                        style="display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: center; justify-content: space-between; padding: 10px 12px; border-radius: 10px; border: 1px solid rgba(127, 127, 127, .25)"
                    >
                        <div style="min-width: 220px; flex: 1 1 380px; font-size: .875rem; line-height: 1.4">
                            {!! $this->quoteLineHtml($quote) !!}
                        </div>
                        @if ($many)
                            <x-filament::button
                                size="sm"
                                color="success"
                                outlined
                                icon="heroicon-o-check"
                                wire:click="approveRetailQuote({{ $quote['id'] }})"
                                wire:loading.attr="disabled"
                                wire:target="approveRetailQuote,approveRetailQuotes,keepRetailQuotes"
                            >
                                <span wire:loading.remove wire:target="approveRetailQuote({{ $quote['id'] }})">Aprobar solo esta</span>
                                <span wire:loading wire:target="approveRetailQuote({{ $quote['id'] }})">Generando la orden…</span>
                            </x-filament::button>
                        @endif
                    </div>
                @endforeach
            </div>

            @if ($this->unquotedServices !== [])
                <div style="font-size: .8rem; line-height: 1.4; color: var(--warning-600, #d97706)">
                    {!! $this->unquotedText($this->unquotedServices) !!}
                </div>
            @endif

            <div style="display: flex; flex-wrap: wrap; gap: 8px">
                <x-filament::button
                    color="success"
                    icon="heroicon-o-check-circle"
                    wire:click="approveRetailQuotes"
                    wire:loading.attr="disabled"
                    wire:target="approveRetailQuote,approveRetailQuotes,keepRetailQuotes"
                >
                    <span wire:loading.remove wire:target="approveRetailQuotes">{{ $many ? 'Sí, aprobar todas y generar órdenes' : 'Sí, aprobar y generar orden' }}</span>
                    <span wire:loading wire:target="approveRetailQuotes">{{ $many ? 'Aprobando y generando las órdenes…' : 'Aprobando y generando la orden…' }}</span>
                </x-filament::button>
                <x-filament::button
                    color="gray"
                    wire:click="keepRetailQuotes"
                    wire:loading.attr="disabled"
                    wire:target="approveRetailQuote,approveRetailQuotes,keepRetailQuotes"
                >
                    {{ $many ? 'No, solo las cotizaciones' : 'No, solo la cotización' }}
                </x-filament::button>
            </div>
        </div>
    @endif

    {{ $this->content }}
</x-filament-panels::page>
