@php
    use App\Support\Farmadoc\FarmadocInventoryLogbook as Logbook;

    $product = $logbook['product'];
    $summary = $logbook['summary'];
    $kardex = $logbook['kardex'];
    $accent = '#052F60';
    $logoPath = public_path('image/logoNewTDG.png');
    $logo = is_file($logoPath) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoPath)) : null;
    $q = fn (?float $value): string => $value === null ? '—' : Logbook::quantity($value);
    $sources = ['farmadoc' => 'Kardex Farmadoc', 'integracorp' => 'IntegraCorp', 'ambos' => 'Farmadoc + IntegraCorp'];
    $levels = ['danger' => ['#b42318', '#fdeceb'], 'warning' => ['#b54708', '#fef4e6'], 'info' => ['#1f6fa8', '#eaf3fb']];
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Bitácora · {{ $product['name'] }}</title>
    <style>
        * { box-sizing: border-box; }
        @page { margin: 14mm 13mm 16mm; }
        body { font-family: DejaVu Sans, sans-serif; color: #1c2833; font-size: 8.5pt; margin: 0; }
        table { border-collapse: collapse; }
        .head { width: 100%; table-layout: fixed; border-bottom: 3px solid {{ $accent }}; }
        .head td { vertical-align: middle; padding: 0 0 10px; }
        .muted { color: #6b7a83; font-size: 7.5pt; line-height: 1.45; }
        .k { font-size: 7pt; letter-spacing: 1px; text-transform: uppercase; color: {{ $accent }}; font-weight: 700; }
        h1 { font-size: 14pt; margin: 12px 0 2px; color: {{ $accent }}; }
        .lead { margin: 0 0 10px; color: #52616b; font-size: 8.5pt; }
        .cards { width: 100%; table-layout: fixed; margin-bottom: 10px; }
        .cards td { border: 1px solid #dfe6ea; background: #f7f9fa; padding: 7px 9px; vertical-align: top; }
        .cards .v { font-size: 12pt; font-weight: 700; margin-top: 2px; }
        .alert { width: 100%; table-layout: fixed; margin-bottom: 5px; }
        .alert td { padding: 6px 9px; border-left: 4px solid; font-size: 8pt; }
        table.ev { width: 100%; table-layout: fixed; }
        table.ev th { background: #12343b; color: #fff; font-size: 7pt; text-align: left; padding: 5px 6px; text-transform: uppercase; }
        table.ev td { border-bottom: 1px solid #e6ecee; padding: 6px; vertical-align: top; word-wrap: break-word; }
        .num { text-align: right; white-space: nowrap; }
        .in { color: #067647; font-weight: 700; } .out { color: #b42318; font-weight: 700; }
        .det { font-size: 7.3pt; color: #3d4b53; line-height: 1.45; margin-top: 2px; }
        .det b { color: #1c2833; }
        .flag { font-size: 7.3pt; color: #b54708; font-weight: 700; margin-top: 2px; }
        .foot { margin-top: 12px; font-size: 7pt; color: #6b7a83; line-height: 1.5; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td style="width: 60%">
                @if ($logo)<img src="{{ $logo }}" style="height: 40px" alt="Tu Dr Group"><br>@endif
                <span class="muted">Tu Dr. Group · IntegraCorp · Operaciones · Inventario TDG</span>
            </td>
            <td style="width: 40%; text-align: right">
                <div class="k">Bitácora del medicamento</div>
                <div class="muted">Emitido el {{ $issuedAt->format('d/m/Y h:i a') }}@if ($issuedBy !== '') por {{ $issuedBy }}@endif</div>
            </td>
        </tr>
    </table>

    <h1>{{ $product['name'] }}</h1>
    <p class="lead">
        {{ $product['branch_name'] ?? 'Sucursal' }}
        @if ($product['code']) · Cód. {{ $product['code'] }}@endif
        @if ($product['ingredients']) · {{ $product['ingredients'] }}@endif
        · Inventario #{{ $product['inventory_id'] }}
        @if ($filters !== []) <br>Filtros: {{ implode(' · ', $filters) }}@endif
    </p>

    <table class="cards">
        <tr>
            <td><div class="k">Existencia</div><div class="v">{{ $q($product['quantity']) }}</div></td>
            <td><div class="k">Disponible</div><div class="v">{{ $q($product['available']) }}</div></td>
            <td><div class="k">Entradas / salidas</div><div class="v"><span class="in">+{{ Logbook::quantity((float) $summary['in']) }}</span> / <span class="out">−{{ Logbook::quantity((float) $summary['out']) }}</span></div></td>
            <td><div class="k">Entregado</div><div class="v">{{ Logbook::quantity((float) $summary['delivered']) }}</div><div class="muted">a {{ $summary['patients'] }} {{ $summary['patients'] === 1 ? 'paciente' : 'pacientes' }}</div></td>
            <td><div class="k">Kardex</div><div class="v" style="color: {{ $kardex['available'] ? ($kardex['balanced'] ? '#067647' : '#b42318') : '#6b7a83' }}">{{ $kardex['available'] ? ($kardex['balanced'] ? 'Cuadra' : 'No cuadra') : 'Sin datos' }}</div><div class="muted">{{ $kardex['count'] }} movimientos</div></td>
        </tr>
    </table>

    @forelse ($logbook['alerts'] as $alert)
        @php([$color, $background] = $levels[$alert['level']] ?? $levels['info'])
        <table class="alert"><tr><td style="border-color: {{ $color }}; background: {{ $background }}"><b style="color: {{ $color }}">{{ $alert['title'] }}.</b> {{ $alert['detail'] }}</td></tr></table>
    @empty
        <table class="alert"><tr><td style="border-color: #067647; background: #e7f6ec"><b style="color: #067647">Todo cuadra.</b> El kardex de Farmadoc coincide con la existencia y con lo registrado en IntegraCorp.</td></tr></table>
    @endforelse

    <table class="ev" style="margin-top: 8px">
        <thead>
            <tr>
                <th style="width: 15%">Fecha</th>
                <th style="width: 59%">Evento</th>
                <th style="width: 13%" class="num">Movimiento</th>
                <th style="width: 13%" class="num">Saldo</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($events as $event)
                <tr>
                    <td>{{ $event['date'] ?? '—' }}<br><span class="muted">{{ $event['time'] }}</span></td>
                    <td>
                        <b>{{ $event['title'] }}</b>
                        <div class="muted">{{ $event['kind_label'] }} · {{ $sources[$event['source']] ?? $event['source'] }}@if ($event['subtitle']) · {{ $event['subtitle'] }}@endif</div>
                        @if ($event['flag'])<div class="flag">{{ $event['flag'] }}</div>@endif
                        @if ($event['details'] !== [])
                            <div class="det">
                                @foreach ($event['details'] as $label => $value)
                                    <b>{{ $label }}:</b> {{ \Illuminate\Support\Str::limit((string) $value, 300) }}@if (! $loop->last) · @endif
                                @endforeach
                            </div>
                        @endif
                        @if ($event['proofs'] !== [])
                            <div class="det"><b>Comprobantes:</b>
                                @foreach ($event['proofs'] as $proof)
                                    {{ $proof['name'] }} ({{ $proof['type'] ?? 'archivo' }}{{ $proof['uploaded_at'] ? ', '.$proof['uploaded_at'] : '' }}{{ $proof['uploaded_by'] ? ', '.$proof['uploaded_by'] : '' }})@if (! $loop->last); @endif
                                @endforeach
                            </div>
                        @endif
                    </td>
                    <td class="num">
                        @if ($event['quantity'] !== null)
                            <span class="{{ $event['quantity'] >= 0 ? 'in' : 'out' }}">{{ Logbook::signed((float) $event['quantity']) }}</span>
                        @elseif ($event['pending'] !== null)
                            <span class="muted">{{ Logbook::signed((float) $event['pending']) }}<br>sin kardex</span>
                        @else
                            <span class="muted">—</span>
                        @endif
                    </td>
                    <td class="num">{{ $event['balance'] !== null ? Logbook::quantity((float) $event['balance']) : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="4" style="text-align: center; padding: 14px" class="muted">No hay eventos con estos filtros.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="foot">
        @if ($truncated)<b>Se muestran los {{ count($events) }} eventos más recientes.</b> Use los filtros de fecha para ver períodos anteriores.<br>@endif
        Fuentes: kardex de Farmadoc{{ $kardex['available'] ? ' ('.$kardex['shown'].' de '.$kardex['count'].' movimientos)' : ' (no disponible: '.($kardex['error'] ?? 'sin respuesta').')' }} y registros de IntegraCorp.
        «Movimiento» y «Saldo» son los del kardex de Farmadoc; un evento sin movimiento no cambió la existencia.
        Documento con datos de pacientes: uso interno.
    </div>
</body>
</html>
