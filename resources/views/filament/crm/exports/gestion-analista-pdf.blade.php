{{-- Gestión de un analista de Atención WhatsApp con su línea de tiempo (DomPDF). --}}
@php
    $dur = fn (?int $s): string => \App\Support\CrmInbox\Audit\CrmAuditCase::duration($s);
    $hrs = fn (int $s): string => \App\Filament\Business\Pages\GestionAnalistasWhatsapp::hours($s);
    $pct = fn (?int $v): string => $v === null ? '—' : $v.' %';
    $tz = \App\Support\CrmInbox\Audit\CrmAuditCase::TIMEZONE;
    $rows = [
        'Atendidos' => [
            ['Casos atendidos (tomados + recibidos)', $analyst['attended'], $team['attended']],
            ['Casos tomados', $analyst['taken'], $team['taken']],
            ['Tomados desde el aviso', $analyst['taken_from_alert'], $team['taken_from_alert']],
            ['Recibidos por traspaso', $analyst['relays_in'], $team['relays_in']],
            ['Asignados por un supervisor', $analyst['assigned_received'], $team['assigned_received']],
        ],
        'Derivados' => [
            ['Derivados a otra área', $analyst['moved_out'], $team['moved_out']],
            ['Traspasados a compañeros', $analyst['relays_out'], $team['relays_out']],
        ],
        'Cierre' => [
            ['Finalizados', $analyst['finished'], $team['finished']],
            ['Devueltos al bot', $analyst['released'], $team['released']],
            ['Cerrados sin atender', $analyst['closed'], $team['closed']],
            ['Cierres forzados', $analyst['force_closed'], $team['force_closed']],
            ['Conversión', $pct($analyst['conversion']), $pct($team['conversion'])],
        ],
        'Avisos' => [
            ['Se le mostraron', $analyst['alerts_shown'], $team['alerts_shown']],
            ['Pospuestos', $analyst['alerts_snoozed'], $team['alerts_snoozed']],
            ['Dejados pasar', $analyst['alerts_missed'], $team['alerts_missed']],
            ['Tomados desde el aviso', $pct($analyst['alert_take_rate']), $pct($team['alert_take_rate'])],
            ['Reacción (mediana)', $dur($analyst['reaction_median']), '—'],
        ],
        'Tiempos y jornada' => [
            ['1.ª respuesta (mediana)', $dur($analyst['first_reply_median']), '—'],
            ['Duración de la atención (mediana)', $dur($analyst['handle_median']), '—'],
            ['Mensajes a clientes', $analyst['messages'], $team['messages']],
            ['Archivos enviados', $analyst['files_sent'] ?? 0, $team['files_sent'] ?? 0],
            ['Derivados a Farmadoc', $analyst['farmadoc'] ?? 0, $team['farmadoc'] ?? 0],
            ['Mensajes no entregados', $analyst['failed'], $team['failed']],
            ['Horas conectado', $hrs($analyst['connected_seconds']), $hrs($team['connected_seconds'])],
            ['Horas ausente', $hrs($analyst['away_seconds']), $hrs($team['away_seconds'])],
            ['Casos por hora conectada', $analyst['per_hour'] ?? '—', $team['per_hour'] ?? '—'],
        ],
    ];
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Gestión · {{ $analyst['name'] }}</title>
    <style>
        @page { margin: 16mm 14mm 18mm 14mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 8.5pt; color: #1f2937; }
        h1 { font-size: 15pt; color: #052F60; margin: 0 0 2px 0; }
        .sub { color: #6b7280; font-size: 8pt; margin-bottom: 10px; }
        h2 { font-size: 10.5pt; color: #052F60; border-bottom: 1px solid #052F60; padding-bottom: 2px; margin: 12px 0 5px 0; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th, td { border: 1px solid #d1d5db; padding: 3px 5px; text-align: left; vertical-align: top; word-wrap: break-word; }
        th { background: #eef2f7; font-size: 8pt; }
        td.num, th.num { text-align: right; }
        .muted { color: #6b7280; }
        .day td { background: #f3f6fa; font-weight: bold; color: #052F60; }
    </style>
</head>
<body>
    <h1>Gestión de {{ $analyst['name'] }}</h1>
    <div class="sub">Atención WhatsApp · {{ $inbox }} · Periodo {{ $period }} · Emitido el {{ $generatedAt }} por {{ $viewer }}</div>

    @foreach ($rows as $section => $lines)
        <h2>{{ $section }}</h2>
        <table>
            <thead><tr><th style="width:60%">Indicador</th><th class="num">{{ $analyst['name'] }}</th><th class="num">Equipo</th></tr></thead>
            <tbody>
                @foreach ($lines as [$label, $mine, $all])
                    <tr><td>{{ $label }}</td><td class="num">{{ $mine }}</td><td class="num">{{ $all }}</td></tr>
                @endforeach
                @if ($section === 'Derivados')
                    @foreach ($analyst['moved_to'] as $area => $count)
                        <tr><td>&nbsp;&nbsp;→ {{ $area }}</td><td class="num">{{ $count }}</td><td class="num"></td></tr>
                    @endforeach
                @endif
                @if ($section === 'Cierre')
                    @foreach ($analyst['outcomes'] as $label => $count)
                        <tr><td>&nbsp;&nbsp;{{ $label }}</td><td class="num">{{ $count }}</td><td class="num"></td></tr>
                    @endforeach
                @endif
            </tbody>
        </table>
    @endforeach

    <h2>Línea de tiempo</h2>
    @if ($timeline['items'] === [])
        <p class="muted">Sin movimientos en el periodo.</p>
    @else
        <table>
            <thead><tr><th style="width:14%">Hora</th><th style="width:26%">Qué hizo</th><th style="width:22%">Caso</th><th>Detalle</th></tr></thead>
            <tbody>
                @php $lastDay = null; @endphp
                @foreach ($timeline['items'] as $item)
                    @php $moment = \Illuminate\Support\Carbon::createFromTimestamp($item['at'])->timezone($tz); @endphp
                    @if ($moment->format('Y-m-d') !== $lastDay)
                        <tr class="day"><td colspan="4">{{ $moment->locale('es')->isoFormat('dddd D [de] MMMM YYYY') }}</td></tr>
                        @php $lastDay = $moment->format('Y-m-d'); @endphp
                    @endif
                    <tr>
                        <td>{{ $moment->format('h:i:s a') }}</td>
                        <td>{{ $item['label'] }}{{ $item['by'] ? ' (por '.$item['by'].')' : '' }}</td>
                        <td>{{ $item['client'] ?? '—' }}{{ $item['area'] ? ' · '.$item['area'] : '' }}</td>
                        <td>{{ $item['detail'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if ($timeline['more'])
            <p class="muted">Se muestran los 1000 movimientos más recientes. Acote el periodo para ver el resto.</p>
        @endif
    @endif
</body>
</html>
