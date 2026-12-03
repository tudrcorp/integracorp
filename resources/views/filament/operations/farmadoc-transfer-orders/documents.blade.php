@php
    /** @var \App\Models\FarmadocTransferOrder $record */
    $record = $getRecord();
    $documents = array_values(array_filter($record->documents ?? [], 'is_array'));
    $date = static function (?string $value): string {
        try {
            return filled($value) ? \Illuminate\Support\Carbon::parse($value)->timezone(config('app.timezone'))->format('d/m/Y h:i a') : '—';
        } catch (\Throwable) {
            return '—';
        }
    };
    $expected = [
        \App\Models\FarmadocTransferOrder::DOCUMENT_DELIVERY => 'Se emite cuando Farmadoc pone el traslado «En proceso».',
        \App\Models\FarmadocTransferOrder::DOCUMENT_RECEIPT => 'Se emite cuando usted aprueba el pedido.',
    ];
@endphp

<div class="grid gap-3 sm:grid-cols-2">
    @foreach ($expected as $type => $hint)
        @php($active = $record->activeDocument($type))
        <div @class([
            'rounded-xl p-4 ring-1',
            'bg-white ring-gray-950/10 dark:bg-white/5 dark:ring-white/10' => $active !== null,
            'bg-gray-50 ring-gray-950/5 dark:bg-white/[.02] dark:ring-white/5' => $active === null,
        ])>
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                    <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        {{ \App\Support\Farmadoc\FarmadocTransferOrderDocument::title($type) }}
                    </div>
                    @if ($active !== null)
                        <div class="mt-0.5 font-mono text-lg font-semibold text-gray-950 dark:text-white">{{ $active['number'] }}</div>
                        <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            {{ $date($active['issued_at'] ?? null) }} · {{ $active['issued_by'] ?? '—' }}
                            @if ($active['reconstructed'] ?? false)
                                · emitida después
                            @endif
                        </div>
                    @else
                        <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">Todavía no emitida. {{ $hint }}</div>
                    @endif
                </div>
                @if ($active !== null)
                    <div class="flex shrink-0 gap-2">
                        <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-m-eye" target="_blank"
                            :href="route('operations.farmadoc-transfer-orders.document', ['farmadocTransferOrder' => $record->getKey(), 'number' => $active['number']])">
                            Ver
                        </x-filament::button>
                        <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-m-arrow-down-tray" :tooltip="'Descargar PDF'"
                            :href="route('operations.farmadoc-transfer-orders.document', ['farmadocTransferOrder' => $record->getKey(), 'number' => $active['number'], 'descargar' => 1])">
                            PDF
                        </x-filament::button>
                    </div>
                @endif
            </div>
        </div>
    @endforeach
</div>

@php($voided = array_filter($documents, fn (array $document): bool => ($document['status'] ?? null) === 'anulado'))
@if ($voided !== [])
    <div class="mt-3 text-xs text-gray-500 dark:text-gray-400">
        <span class="font-medium">Notas anuladas:</span>
        @foreach ($voided as $document)
            <a class="underline hover:text-gray-700 dark:hover:text-gray-200" target="_blank"
               href="{{ route('operations.farmadoc-transfer-orders.document', ['farmadocTransferOrder' => $record->getKey(), 'number' => $document['number']]) }}">{{ $document['number'] }}</a>
            ({{ $document['void_reason'] ?? 'anulada' }}){{ $loop->last ? '' : ' · ' }}
        @endforeach
    </div>
@endif
