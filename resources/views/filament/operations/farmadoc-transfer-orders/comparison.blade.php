@php
    /** @var \App\Models\FarmadocTransferOrder $order */
    $order = $getRecord();
    $hasTransfer = $order->transfer_code !== null && is_array($order->transfer_lines) && $order->status !== \App\Models\FarmadocTransferOrder::STATUS_CANCELLED;
    $lines = $hasTransfer
        ? $order->transfer_lines
        : array_map(fn (array $item): array => [
            'product_id' => $item['product_id'] ?? 0,
            'name' => $item['name'] ?? '—',
            'code' => $item['code'] ?? null,
            'ordered' => (float) ($item['quantity'] ?? 0),
            'transferred' => null,
            'status' => 'pendiente',
            'without_stock' => (bool) ($item['without_stock'] ?? false),
        ], $order->items ?? []);
    $fmt = fn ($v): string => \App\Support\Farmadoc\FarmadocMeneGrandeInventory::quantity($v);
    $colors = [
        'completo' => ['rgb(6 95 70)', 'rgb(209 250 229)'],
        'parcial' => ['rgb(146 64 14)', 'rgb(254 243 199)'],
        'no-disponible' => ['rgb(159 18 57)', 'rgb(255 228 230)'],
        'pendiente' => ['rgb(55 65 81)', 'rgb(229 231 235)'],
    ];
@endphp

<style>
    .fi-mgc { overflow-x: auto; border-radius: .75rem; box-shadow: 0 0 0 1px rgb(3 7 18 / .08); }
    .dark .fi-mgc { box-shadow: 0 0 0 1px rgb(255 255 255 / .1); }
    .fi-mgc table { width: 100%; border-collapse: collapse; font-size: .875rem; }
    .fi-mgc th { text-align: left; padding: .625rem .875rem; font-size: .7rem; text-transform: uppercase; letter-spacing: .03em; color: rgb(107 114 128); background: rgb(249 250 251); }
    .dark .fi-mgc th { background: rgb(255 255 255 / .04); color: rgb(156 163 175); }
    .fi-mgc td { padding: .625rem .875rem; border-top: 1px solid rgb(3 7 18 / .06); vertical-align: middle; }
    .dark .fi-mgc td { border-color: rgb(255 255 255 / .06); }
    .fi-mgc .num { text-align: right; font-variant-numeric: tabular-nums; }
    .fi-mgc .name { font-weight: 600; }
    .fi-mgc .code { font-size: .72rem; color: rgb(107 114 128); font-family: ui-monospace, monospace; }
    .fi-mgc tr.is-off td { background: rgb(255 251 235); }
    .dark .fi-mgc tr.is-off td { background: rgb(245 158 11 / .07); }
    .fi-mgc .pill { display: inline-block; padding: .125rem .5rem; border-radius: 999px; font-size: .72rem; font-weight: 600; }
</style>

<div class="fi-mgc">
    <table>
        <thead>
            <tr>
                <th>Producto</th>
                <th class="num">Pedido</th>
                <th class="num">En el traslado</th>
                <th>Estado</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($lines as $line)
                @php([$fg, $bg] = $colors[$line['status']] ?? $colors['pendiente'])
                <tr class="{{ in_array($line['status'], ['parcial', 'no-disponible'], true) ? 'is-off' : '' }}" wire:key="cmp-{{ $line['product_id'] }}">
                    <td>
                        <div class="name">{{ $line['name'] }}</div>
                        <div class="code">{{ $line['code'] ?? '' }}</div>
                    </td>
                    <td class="num">{{ $fmt($line['ordered']) }}</td>
                    <td class="num" style="font-weight: 700;">{{ $line['transferred'] === null ? '—' : $fmt($line['transferred']) }}</td>
                    <td>
                        <span class="pill" style="color: {{ $fg }}; background: {{ $bg }};">
                            {{ \App\Support\Farmadoc\FarmadocTransferOrderSync::lineLabel($line['status']) }}
                        </span>
                        @if (! $hasTransfer && ($line['without_stock'] ?? false))
                            <span class="pill" style="color: rgb(146 64 14); background: rgb(254 243 199);">Sin existencia al pedir</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" style="text-align:center; color: rgb(107 114 128);">Sin productos.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
