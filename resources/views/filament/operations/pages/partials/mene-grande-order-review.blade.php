{{-- Resumen del pedido antes de enviarlo. --}}
<div class="fi-mg-review">
    <div class="fi-mg-review-stats">
        <div><span>Productos</span><strong>{{ $summary['lines'] }}</strong></div>
        <div><span>Unidades</span><strong>{{ number_format($summary['units'], 0, ',', '.') }}</strong></div>
        <div class="{{ $summary['without_stock'] > 0 ? 'is-warn' : '' }}"><span>Sin existencia suficiente</span><strong>{{ $summary['without_stock'] }}</strong></div>
    </div>

    @if (($summary['manual'] ?? 0) > 0)
        <p class="fi-mg-review-warn">
            {{ $summary['manual'] === 1 ? 'Un producto no catalogado va' : $summary['manual'].' productos no catalogados van' }} en el pedido como informativo: Farmadoc los verá, pero no entran en el traslado.
        </p>
    @endif

    @if ($summary['without_stock'] > 0)
        <p class="fi-mg-review-warn">
            {{ $summary['without_stock'] === 1 ? 'Un producto no tiene' : $summary['without_stock'].' productos no tienen' }} existencia suficiente en Las Delicias.
            Se piden igual: Farmadoc lo verá y el traslado llevará solo lo disponible; lo demás quedará como «no disponible».
        </p>
    @endif

    <div class="fi-mg-review-table">
        <table>
            <thead>
                <tr><th>Producto</th><th class="num">Pedido</th><th class="num">Las Delicias</th></tr>
            </thead>
            <tbody>
                @foreach ($lines as $line)
                    <tr wire:key="review-{{ $line['product_id'] }}" class="{{ $line['without_stock'] ? 'is-warn' : '' }}">
                        <td>
                            <div class="name">{{ $line['name'] }}</div>
                            <div class="code">{{ $line['code'] }}</div>
                        </td>
                        <td class="num strong">{{ number_format($line['quantity'], 0, ',', '.') }}</td>
                        <td class="num">{{ $line['origin_available'] > 0 ? $page->formatQuantity($line['origin_available']) : 'Sin existencia' }}</td>
                    </tr>
                @endforeach
                @foreach ($manualLines ?? [] as $manual)
                    <tr wire:key="review-manual-{{ $manual['key'] }}" class="is-manual">
                        <td>
                            <div class="name">{{ $page->manualTitle($manual) }}</div>
                            <div class="code">{{ $page->manualLabel($manual) }}</div>
                        </td>
                        <td class="num strong">{{ number_format($manual['quantity'], 0, ',', '.') }}</td>
                        <td class="num">No catalogado</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
