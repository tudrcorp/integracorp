{{-- Reporte de auditoría de un analista de Atención WhatsApp (DomPDF). --}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Auditoría · {{ $analyst['name'] }}</title>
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
        tr.ok td.v { color: #047857; font-weight: bold; }
        tr.bad td.v { color: #b91c1c; font-weight: bold; }
        .muted { color: #6b7280; }
        .flag { color: #b45309; }
        .verify { margin-top: 12px; border: 1px dashed #052F60; padding: 6px 8px; font-size: 8pt; }
    </style>
</head>
<body>
    <h1>Auditoría de Atención WhatsApp · {{ $analyst['name'] }}</h1>
    <div class="sub">Negocios · Periodo {{ $period }} · Emitido el {{ $generatedAt }} por {{ $document->issued_by_name }} · Documento {{ $document->code }}</div>

    <h2>Indicadores frente a sus pares</h2>
    <p class="muted">Verde: mejor que el promedio por analista en 15 % o más. Rojo: peor en 15 % o más.</p>
    <table>
        <tr><th style="width:34%">Indicador</th><th class="num" style="width:14%">{{ \Illuminate\Support\Str::limit($analyst['name'], 18) }}</th><th class="num" style="width:16%">Promedio por analista</th><th class="num" style="width:12%">Equipo</th><th style="width:24%">Qué mide</th></tr>
        @foreach ($rows as $row)
            <tr class="{{ $row['tone'] }}">
                <td>{{ $row['label'] }}</td>
                <td class="num v">{{ $row['value'] }}</td>
                <td class="num">{{ $row['average'] }}</td>
                <td class="num">{{ $row['team'] }}</td>
                <td class="muted">{{ $row['help'] }}</td>
            </tr>
        @endforeach
    </table>

    <h2>Resultados de sus casos</h2>
    @if ($analyst['outcomes'] === [])
        <p class="muted">No cerró casos con resultado en el periodo.</p>
    @else
        <table>
            @foreach ($analyst['outcomes'] as $outcome)
                <tr><td style="width:70%">{{ $outcome['label'] }}</td><td class="num">{{ $outcome['total'] }}</td></tr>
            @endforeach
        </table>
    @endif

    <h2>Actividad por hora (respuestas enviadas)</h2>
    <table>
        <tr>@foreach (range(7, 20) as $hour)<th class="num">{{ $hour }}h</th>@endforeach</tr>
        <tr>@foreach (range(7, 20) as $hour)<td class="num">{{ $analyst['hours'][$hour] ?? 0 }}</td>@endforeach</tr>
    </table>
    @php
        $offHours = array_sum(array_slice($analyst['hours'], 0, 7)) + array_sum(array_slice($analyst['hours'], 21));
    @endphp
    @if ($offHours > 0)
        <p class="muted">Fuera de 7:00–20:59: {{ $offHours }} respuesta(s).</p>
    @endif

    <h2>Casos atendidos ({{ count($cases) }})</h2>
    <table>
        <tr><th style="width:8%">Caso</th><th style="width:17%">Cliente</th><th style="width:14%">Desde</th><th style="width:14%">Hasta</th><th style="width:17%">Cómo terminó su tramo</th><th style="width:9%">Duración</th><th style="width:13%">Resultado</th><th class="num" style="width:8%">Cliente / resp.</th></tr>
        @foreach ($cases as $case)
            <tr>
                <td>{{ $case['handoff_id'] }}@if ($case['rebuilt'])<br><span class="flag">reconstr.</span>@endif</td>
                <td>{{ $case['client'] }}<br><span class="muted">{{ $case['phone'] }}</span></td>
                <td>{{ $case['from_label'] }}<br><span class="muted">{{ $case['via'] }}</span></td>
                <td>{{ $case['to_label'] }}</td>
                <td>{{ $case['end'] }}@if ($case['unanswered'])<br><span class="flag">Cliente sin respuesta</span>@endif</td>
                <td>{{ $case['duration'] }}</td>
                <td>{{ $case['outcome'] }}</td>
                <td class="num">{{ $case['customer_messages'] }} / {{ $case['human_messages'] }}</td>
            </tr>
        @endforeach
    </table>

    <h2>Cómo se calcula</h2>
    <table>
        @foreach (\App\Support\CrmInbox\Audit\CrmAuditExport::methodology((int) $report['late_minutes']) as [$label, $text])
            <tr><td style="width:28%"><b>{{ $label }}</b></td><td>{{ $text }}</td></tr>
        @endforeach
    </table>

    <div class="verify">
        <b>Verificación:</b> código <b>{{ $document->code }}</b>. En IntegraCorp → Negocios → Auditoría WhatsApp → «Verificar documento», escriba el código para ver quién lo emitió y confirmar que los números siguen coincidiendo con la bitácora.
    </div>
</body>
</html>
