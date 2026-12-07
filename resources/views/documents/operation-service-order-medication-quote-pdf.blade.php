@php
    /** @var \App\Models\OperationServiceOrder $order */
    $coord = $order->operationCoordinationService;
    $brandCyan = '#00ADEF';
    $patientName = \App\Support\Telemedicine\TelemedicinePatientDisplayName::forCoordination($coord);
    $caseCode = \App\Support\Operations\OperationServiceOrderCaseReference::caseCodeForCoordination($coord);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $quoteMeta['quote_number'] ?? 'Cotización' }}</title>
    <style>
        @page { margin: 0; size: A4 portrait; }
        body { margin: 18mm 20mm; font-family: DejaVu Sans, sans-serif; color: #374151; font-size: 9pt; }
        .header { border-bottom: 1px solid {{ $brandCyan }}; padding-bottom: 8px; margin-bottom: 12px; }
        .header table { width: 100%; border-collapse: collapse; }
        .title { text-align: right; }
        .title h1 { margin: 0; font-size: 14pt; color: {{ $brandCyan }}; }
        .title p { margin: 2px 0 0; font-size: 8pt; color: #6b7280; }
        .section-title { font-size: 10pt; font-weight: bold; margin: 10px 0 6px; color: #0f172a; }
        .meta-table, .items-table { width: 100%; border-collapse: collapse; }
        .meta-table td { padding: 4px 8px 4px 0; vertical-align: top; }
        .label { font-size: 7pt; color: #94a3b8; text-transform: uppercase; margin-bottom: 1px; }
        .value { font-size: 9pt; color: #111827; font-weight: 600; }
        .items-table th, .items-table td { border: 1px solid #e5e7eb; padding: 6px; font-size: 8.5pt; }
        .items-table th { background: #f8fafc; text-align: left; }
        .summary { margin-top: 10px; border: 1px solid #dbeafe; background: #eff6ff; border-radius: 8px; padding: 10px; }
        .summary-row { margin: 2px 0; font-size: 9pt; }
        .footer { margin-top: 20px; border-top: 1px solid #e5e7eb; padding-top: 6px; text-align: center; font-size: 7pt; color: #9ca3af; }
    </style>
</head>
<body>
    <div class="header">
        <table>
            <tr>
                <td>
                    @if($logoDataUri !== '')
                        <img src="{{ $logoDataUri }}" alt="Tu Doctor en Casa" style="width:85px;">
                    @endif
                </td>
                <td class="title">
                    <h1>Cotización de medicamentos</h1>
                    <p>Número: <strong>{{ $quoteMeta['quote_number'] ?? '—' }}</strong></p>
                    <p>{{ \App\Support\Operations\OperationServiceOrderCaseReference::CASE_LABEL }}: <strong>{{ $caseCode ?? '—' }}</strong></p>
                    <p>Fecha: <strong>{{ now()->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</strong></p>
                </td>
            </tr>
        </table>
    </div>

    <p class="section-title">Datos generales</p>
    <table class="meta-table">
        <tr>
            <td>
                <div class="label">Orden</div>
                <div class="value">{{ $order->order_number }}</div>
            </td>
            <td>
                <div class="label">Paciente</div>
                <div class="value">{{ $patientName }}</div>
            </td>
            <td>
                <div class="label">Referencia</div>
                <div class="value">{{ $coord?->reference_number ?? '—' }}</div>
            </td>
        </tr>
        <tr>
            <td colspan="3">
                <div class="label">Proveedor</div>
                <div class="value">{{ $quoteMeta['supplier_name'] ?? '—' }}</div>
            </td>
        </tr>
    </table>

    <p class="section-title">Ítems cotizados</p>
    <table class="items-table">
        <thead>
            <tr>
                <th>Medicamento</th>
                <th>Cantidad</th>
                <th>Precio unitario US$</th>
                <th>Subtotal US$</th>
            </tr>
        </thead>
        <tbody>
            @foreach($items as $item)
                <tr>
                    <td>{{ $item['item_name'] ?? '—' }}</td>
                    <td>{{ $item['quantity'] ?? 0 }}</td>
                    <td>{{ number_format((float) ($item['unit_amount_usd'] ?? 0), 2, ',', '.') }}</td>
                    <td>{{ number_format((float) ($item['line_total_usd'] ?? 0), 2, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @php
        $quoteUsd = (float) ($quoteMeta['total_amount_usd'] ?? 0);
        $quoteRate = is_numeric($quoteMeta['bcv_rate'] ?? null) ? (float) $quoteMeta['bcv_rate'] : 0.0;
        $quoteVes = is_numeric($quoteMeta['total_amount_ves'] ?? null) ? (float) $quoteMeta['total_amount_ves'] : 0.0;
        if ($quoteVes <= 0 && $quoteRate > 0) {
            $quoteVes = round($quoteUsd * $quoteRate, 2);
        }
    @endphp
    <div class="summary">
        <div class="summary-row"><strong>Total USD:</strong> US$ {{ number_format($quoteUsd, 2, ',', '.') }}</div>
        @if($quoteRate > 0 && $quoteVes > 0)
            <div class="summary-row"><strong>Tasa BCV del día de la cotización:</strong> Bs. {{ number_format($quoteRate, 4, ',', '.') }} por US$ 1</div>
            <div class="summary-row"><strong>Total VES:</strong> Bs. {{ number_format($quoteVes, 2, ',', '.') }}</div>
        @endif
    </div>

    @include('documents.partials.operations-seal')

    <div class="footer">
        <strong>TU DOCTOR EN CASA, C. A. RIF.: J-50358368-1</strong><br>
        Dirección Comercial: Av. Francisco de Miranda, Centro Lido, Torre A, Piso 12, Oficina 124. El Rosal, Caracas.<br>
        Teléfono MediChat atención 24 horas: (0424) 213 21 12- Celular Coordinación de servicios: (0414) 901 03 52<br>
        Correo: 24H@tudrencasa.com IG: @tudrencasa WEB: https://tudrencasa.com/
    </div>
</body>
</html>
