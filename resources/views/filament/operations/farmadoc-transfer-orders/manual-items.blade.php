@php
    /** @var \App\Models\FarmadocTransferOrder $order */
    $order = $getRecord();
    $manual = \App\Support\Farmadoc\FarmadocManualOrderItems::clean($order->manual_items);
@endphp

<div style="display:flex;flex-direction:column;gap:8px;font-size:14px;">
    <div style="overflow-x:auto;border:1px solid rgba(99,102,241,.35);border-radius:10px;">
        <table style="width:100%;border-collapse:collapse;">
            <thead>
                <tr style="background:rgba(99,102,241,.08);text-align:left;">
                    <th style="padding:8px 12px;">#</th>
                    <th style="padding:8px 12px;">Nombre</th>
                    <th style="padding:8px 12px;">Principio activo</th>
                    <th style="padding:8px 12px;">Código</th>
                    <th style="padding:8px 12px;text-align:right;">Pedido</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($manual as $i => $line)
                    <tr style="border-top:1px solid rgba(127,127,127,.15);">
                        <td style="padding:8px 12px;opacity:.6;">{{ $i + 1 }}</td>
                        <td style="padding:8px 12px;font-weight:600;">{{ $line['name'] ?? '—' }}</td>
                        <td style="padding:8px 12px;">{{ $line['active_ingredient'] ?? '—' }}</td>
                        <td style="padding:8px 12px;font-family:ui-monospace,monospace;font-size:12px;">{{ $line['code'] ?? '—' }}</td>
                        <td style="padding:8px 12px;text-align:right;font-weight:600;">{{ number_format($line['quantity'], 0, ',', '.') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
