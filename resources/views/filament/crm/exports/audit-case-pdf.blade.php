{{-- Expediente de auditoría de un caso de Atención WhatsApp (DomPDF): tablas fijas, una fila por bloque, DejaVu Sans. --}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Expediente {{ $case['handoff_id'] }}</title>
    <style>
        @page { margin: 16mm 14mm 18mm 14mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 8.5pt; color: #1f2937; }
        h1 { font-size: 15pt; color: #052F60; margin: 0 0 2px 0; }
        .sub { color: #6b7280; font-size: 8pt; margin-bottom: 10px; }
        h2 { font-size: 10.5pt; color: #052F60; border-bottom: 1px solid #052F60; padding-bottom: 2px; margin: 12px 0 5px 0; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th, td { border: 1px solid #d1d5db; padding: 3px 5px; text-align: left; vertical-align: top; word-wrap: break-word; }
        th { background: #eef2f7; font-size: 8pt; }
        td.k { width: 30%; background: #f8fafc; font-weight: bold; }
        .muted { color: #6b7280; }
        .in td { background: #ffffff; }
        .out td { background: #f2f7fd; }
        .note td { background: #fffbeb; }
        .flag { color: #b45309; font-weight: bold; }
        .bad { color: #b91c1c; font-weight: bold; }
        .ok { color: #047857; font-weight: bold; }
        .box { border: 1px solid #d1d5db; padding: 6px 8px; margin: 4px 0; }
        .box.bad { border-color: #b91c1c; background: #fef2f2; }
        .box.ok { border-color: #047857; background: #ecfdf5; }
        .verify { margin-top: 12px; border: 1px dashed #052F60; padding: 6px 8px; font-size: 8pt; }
        .body { white-space: pre-wrap; }
    </style>
</head>
<body>
    <h1>Expediente de auditoría · Caso {{ $case['handoff_id'] }}</h1>
    <div class="sub">Atención WhatsApp · Negocios · Emitido el {{ $generatedAt }} por {{ $document->issued_by_name }} · Documento {{ $document->code }}</div>

    @if ($case['integrity']['tampered'])
        <div class="box bad"><b>Integridad comprometida.</b> La verificación encontró registros alterados o borrados:
            @foreach ($case['integrity']['warnings'] as $warning) {{ $warning }} @endforeach
        </div>
    @else
        <div class="box ok"><b>Registros íntegros.</b> {{ $case['integrity']['sealed'] }} evento(s) sellados sin alteraciones.
            @if ($case['integrity']['rebuilt'] > 0) {{ $case['integrity']['rebuilt'] }} evento(s) reconstruidos de antes de la auditoría. @endif
        </div>
    @endif

    <h2>Cliente y caso</h2>
    <table>
        <tr><td class="k">Cliente</td><td>{{ $case['client']['name'] }}</td></tr>
        <tr><td class="k">Teléfono</td><td>{{ $case['client']['phone_label'] }}</td></tr>
        @if ($case['client']['directory'])<tr><td class="k">En IntegraCorp</td><td>{{ $case['client']['directory'] }}</td></tr>@endif
        <tr><td class="k">Área</td><td>{{ $case['area'] }}</td></tr>
        <tr><td class="k">Motivo de la derivación</td><td>{{ $case['motivo'] !== '' ? $case['motivo'] : '—' }}</td></tr>
        <tr><td class="k">Estado</td><td>{{ $case['status'] }}</td></tr>
        <tr><td class="k">Resultado</td><td>{{ $case['outcome'] }}</td></tr>
        @foreach ($case['times'] as $label => $value)
            <tr><td class="k">{{ $label }}</td><td>{{ $value }}</td></tr>
        @endforeach
    </table>

    <h2>Quién tuvo el caso</h2>
    @if ($case['segments'] === [])
        <p class="muted">Nadie tomó el caso.</p>
    @else
        <table>
            <tr><th style="width:24%">Analista</th><th style="width:20%">Cómo lo recibió</th><th style="width:17%">Desde</th><th style="width:17%">Hasta</th><th style="width:22%">Cómo terminó · duración</th></tr>
            @foreach ($case['segments'] as $segment)
                <tr>
                    <td>{{ $segment['name'] }} @if ($segment['source'] !== 'en_vivo')<span class="flag">({{ $segment['source'] }})</span>@endif</td>
                    <td>{{ $segment['via'] }}</td>
                    <td>{{ $segment['from_label'] }}</td>
                    <td>{{ $segment['to_label'] }}</td>
                    <td>{{ $segment['end'] ?? 'En curso' }} · {{ $segment['duration'] }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <h2>Línea de tiempo</h2>
    <table>
        <tr><th style="width:17%">Fecha y hora</th><th style="width:19%">Paso</th><th style="width:20%">Usuario</th><th style="width:44%">Detalle</th></tr>
        @foreach ($case['timeline'] as $row)
            <tr>
                <td>{{ $row['time'] }}</td>
                <td>{{ $row['label'] }} @if ($row['source'] !== 'en_vivo')<br><span class="flag">{{ $row['source'] }}</span>@endif</td>
                <td>{{ $row['actor'] }}@if ($row['ip'])<br><span class="muted">IP {{ $row['ip'] }}</span>@endif</td>
                <td>{{ $row['detail'] }}</td>
            </tr>
        @endforeach
    </table>

    @if ($case['bot'] !== [])
        <h2>Conversación previa con el bot</h2>
        <table>
            <tr><th style="width:10%">Hora</th><th style="width:14%">Quién</th><th style="width:76%">Mensaje</th></tr>
            @foreach ($case['bot'] as $row)
                <tr class="{{ $row['author'] === 'Cliente' ? 'in' : 'out' }}"><td>{{ $row['time'] }}</td><td>{{ $row['author'] }}</td><td class="body">{{ $row['text'] }}</td></tr>
            @endforeach
        </table>
    @endif

    <h2>Conversación con analistas</h2>
    @if ($case['conversation'] === [])
        <p class="muted">No hubo mensajes después de la derivación.</p>
    @else
        <table>
            <tr><th style="width:15%">Fecha y hora</th><th style="width:18%">Quién · tipo</th><th style="width:53%">Mensaje (texto original registrado)</th><th style="width:14%">Estado</th></tr>
            @foreach ($case['conversation'] as $row)
                <tr class="{{ $row['kind'] === 'note' ? 'note' : $row['direction'] }}">
                    <td>{{ $row['time'] }}</td>
                    <td><b>{{ $row['author'] }}</b><br><span class="muted">{{ $row['kind_label'] }}</span></td>
                    <td class="body">{{ $row['body'] !== '' ? $row['body'] : '(sin texto)' }}@if ($row['changed'])<br><span class="flag">En la bandeja hoy aparece otro texto.</span>@endif @if ($row['missing'])<br><span class="flag">Ya no está en la bandeja.</span>@endif</td>
                    <td>{{ $row['status'] }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @if ($case['integrity']['warnings'] !== [])
        <h2>Observaciones de integridad</h2>
        @foreach ($case['integrity']['warnings'] as $warning)
            <div class="box">{{ $warning }}</div>
        @endforeach
    @endif

    <div class="verify">
        <b>Verificación:</b> código <b>{{ $document->code }}</b>. En IntegraCorp → Negocios → Auditoría WhatsApp → «Verificar documento», escriba el código:
        el sistema muestra quién emitió este documento y confirma si su contenido sigue coincidiendo con la bitácora sellada.
        Huella de la cadena: {{ $case['head']['chain'] }} (hasta el registro {{ $case['head']['seq_to'] }}).
    </div>
</body>
</html>
