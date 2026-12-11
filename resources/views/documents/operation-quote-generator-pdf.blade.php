@php
    /** @var \App\Models\OperationQuoteGenerator $quote */
    /** @var \App\Models\OperationCoordinationService $coordination */
    $brandCyan = '#00ADEF';
    $profitPercentage = $quote->porcentaje_ganancia ?? 0;
    $items = \App\Support\Operations\OperationQuoteGeneratorPublicAmounts::itemsWithProfit(
        is_array($quote->items) ? $quote->items : [],
        $profitPercentage
    );
    $usesItemPricing = \App\Support\Operations\QuoteLinePricing::usesItemPricing($quote->items);
    $publicCostoUsd = $usesItemPricing
        ? (float) ($quote->total ?? 0)
        : \App\Support\Operations\OperationQuoteGeneratorPublicAmounts::applyProfit($quote->costo_dolares, $profitPercentage);
    $publicSubtotalUsd = $usesItemPricing
        ? (float) ($quote->total ?? 0)
        : \App\Support\Operations\OperationQuoteGeneratorPublicAmounts::applyProfit($quote->subtotal, $profitPercentage);
    $publicTotalUsd = (float) ($quote->total ?? 0);
    $bcvRateValue = isset($bcvRate) && is_numeric($bcvRate) ? (float) $bcvRate : 0.0;
    $publicTotalVes = (float) ($quote->costo_bolivares ?? 0);
    if ($publicTotalVes <= 0 && $bcvRateValue > 0) {
        $publicTotalVes = round($publicTotalUsd * $bcvRateValue, 2);
    }
    $showsVes = $bcvRateValue > 0 && $publicTotalVes > 0;
    $patientName = \App\Support\Telemedicine\TelemedicinePatientDisplayName::forCoordination($coordination);
    $providerPhone = \App\Support\Operations\OperationServiceOrderProviderContacts::fromModels(
        null,
        $quote->supplier instanceof \App\Models\Supplier ? $quote->supplier : null,
    )['phone'];
    $providerPhone = filled($providerPhone) ? $providerPhone : '—';
    $caseCode = \App\Support\Operations\OperationServiceOrderCaseReference::caseCodeForCoordination($coordination);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Cotización #{{ $quote->id }}</title>
    <style>
        @page { margin: 0; size: A4 portrait; }
        * { box-sizing: border-box; }
        body {
            /* Abajo se reserva el alto del pie fijo: si no, el resumen y el sello se montan sobre él al final de la hoja. */
            margin: 18mm 20mm 34mm 20mm;
            font-family: DejaVu Sans, sans-serif;
            font-size: 8pt;
            color: #374151;
        }
        .header { border-bottom: 1.5px solid {{ $brandCyan }}; padding-bottom: 10px; margin-bottom: 14px; }
        .header table { width: 100%; border-collapse: collapse; }
        .logo { width: 110px; }
        .title { text-align: right; }
        .title h1 { margin: 0; font-size: 12.5pt; color: {{ $brandCyan }}; }
        .title p { margin: 2px 0 0 0; font-size: 7.5pt; color: #6b7280; }
        .section-title {
            margin: 12px 0 8px 0;
            font-size: 9pt;
            font-weight: bold;
            color: #0c4a6e;
            border-left: 3px solid {{ $brandCyan }};
            padding-left: 8px;
        }
        .meta-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .meta-table td { width: 50%; padding: 5px 10px 5px 0; vertical-align: top; }
        .label { font-size: 6.5pt; color: #9ca3af; text-transform: uppercase; margin-bottom: 2px; }
        .value { font-size: 8pt; color: #111827; font-weight: 600; }
        .items-table { width: 100%; border-collapse: collapse; margin-top: 6px; table-layout: fixed; }
        .items-table th, .items-table td {
            border: 1px solid #e5e7eb;
            padding: 6px;
            font-size: 7.5pt;
            vertical-align: top;
            word-wrap: break-word;
        }
        .items-table th { background: #f8fafc; text-align: left; }
        .items-table th.num, .items-table td.num { text-align: right; }
        .items-table--ves th, .items-table--ves td { padding: 5px 4px; font-size: 7pt; }
        .section-title--observations {
            margin-top: 22px;
        }
        .observations-box {
            width: 100%;
            max-width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            margin: 0 0 4px 0;
        }
        .observations-box td {
            padding: 8px 10px;
            background: #f8fafc;
            border: 1px solid #e5e7eb;
            font-size: 7.5pt;
            line-height: 1.45;
            color: #374151;
        }
        .summary {
            width: 100%;
            max-width: 100%;
            margin-top: 16px;
            border-collapse: collapse;
            table-layout: fixed;
            border: 1px solid #d1d5db;
        }
        .summary-heading {
            background: #f3f4f6;
            color: #111827;
            font-size: 7.5pt;
            font-weight: bold;
            padding: 7px 10px;
            border-bottom: 1px solid #d1d5db;
        }
        .summary-label {
            width: 70%;
            padding: 7px 10px;
            font-size: 7.25pt;
            color: #4b5563;
            border-bottom: 1px solid #e5e7eb;
            background: #ffffff;
        }
        .summary-amount {
            width: 30%;
            padding: 7px 10px;
            font-size: 7.5pt;
            font-weight: 600;
            color: #111827;
            text-align: right;
            border-bottom: 1px solid #e5e7eb;
            background: #ffffff;
        }
        .summary-total .summary-label {
            background: #f9fafb;
            color: #111827;
            font-size: 8pt;
            font-weight: bold;
            border-bottom: none;
        }
        .summary-total .summary-amount {
            background: #f9fafb;
            color: #111827;
            font-size: 9.5pt;
            font-weight: bold;
            border-bottom: none;
        }
        .summary-total.summary-total--first .summary-label,
        .summary-total.summary-total--first .summary-amount {
            border-bottom: 1px solid #e5e7eb;
        }
        .footer {
            position: fixed;
            bottom: 16mm;
            left: 20mm;
            right: 20mm;
            border-top: 1px solid #e5e7eb;
            padding-top: 6px;
            font-size: 6.5pt;
            text-align: center;
            color: #9ca3af;
        }
    </style>
</head>
<body>
    <div class="header">
        <table>
            <tr>
                <td>
                    @if($logoDataUri !== '')
                        <img src="{{ $logoDataUri }}" alt="Tu Doctor en Casa" class="logo">
                    @endif
                </td>
                <td class="title">
                    <h1>Cotización de servicios</h1>
                    <p>Número: <strong>#{{ $quote->id }}</strong></p>
                    <p>{{ \App\Support\Operations\OperationServiceOrderCaseReference::CASE_LABEL }}: <strong>{{ $caseCode ?? '—' }}</strong></p>
                    <p>Fecha: <strong>{{ optional($quote->created_at)->timezone(config('app.timezone'))->format('d/m/Y H:i') ?? now()->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</strong></p>
                </td>
            </tr>
        </table>
    </div>

    <p class="section-title">Información principal</p>
    <table class="meta-table">
        <tr>
            <td>
                <div class="label">Paciente</div>
                <div class="value">{{ $patientName }}</div>
            </td>
            <td>
                <div class="label">Referencia</div>
                <div class="value">{{ $coordination->reference_number ?? '—' }}</div>
            </td>
        </tr>
        <tr>
            <td>
                <div class="label">Tipo de servicio</div>
                <div class="value">{{ $quote->type_service ?? '—' }}</div>
            </td>
            <td>
                <div class="label">Estatus</div>
                <div class="value">{{ $quote->status ?? 'PENDIENTE POR APROBAR' }}</div>
            </td>
        </tr>
        <tr>
            <td>
                <div class="label">Proveedor</div>
                <div class="value">{{ $quote->supplier?->name ?? '—' }}</div>
                <div class="label" style="margin-top: 6px">Teléfono</div>
                <div class="value">{{ $providerPhone }}</div>
            </td>
            <td>
                <div class="label">Dirección del proveedor</div>
                <div class="value">{{ $quote->supplier_address ?? '—' }}</div>
            </td>
        </tr>
    </table>

    <p class="section-title">Ítems cotizados</p>
    <table class="items-table{{ $bcvRateValue > 0 ? ' items-table--ves' : '' }}">
        <thead>
            @php
                $columnWidths = $bcvRateValue > 0
                    ? [12, 17, 9, 11, 6, 9, 10, 13, 13]
                    : [13, 26, 17, 11, 7, 13, 13];
            @endphp
            <tr>
                <th style="width: {{ $columnWidths[0] }}%;">Categoría</th>
                <th style="width: {{ $columnWidths[1] }}%;">Ítem</th>
                <th style="width: {{ $columnWidths[2] }}%;">Detalle</th>
                <th style="width: {{ $columnWidths[3] }}%;">Cobertura</th>
                <th class="num" style="width: {{ $columnWidths[4] }}%;">Cant.</th>
                <th class="num" style="width: {{ $columnWidths[5] }}%;">P. unit. (USD)</th>
                <th class="num" style="width: {{ $columnWidths[6] }}%;">Total (USD)</th>
                @if ($bcvRateValue > 0)
                    <th class="num" style="width: {{ $columnWidths[7] }}%;">P. unit. (Bs)</th>
                    <th class="num" style="width: {{ $columnWidths[8] }}%;">Total (Bs)</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse($items as $item)
                @php
                    $itemQuantity = \App\Support\Operations\QuoteLinePricing::quantity($item) ?? 1;
                    $itemUnitUsd = round((float) ($item['unit_price_usd'] ?? 0), 2);
                    $itemTotalUsd = round($itemUnitUsd * $itemQuantity, 2);
                @endphp
                <tr>
                    <td>{{ $item['category'] ?? '—' }}</td>
                    <td>{{ $item['label'] ?? '—' }}</td>
                    <td>{{ $item['detail'] ?? '—' }}</td>
                    <td>{{ $item['coverage_label'] ?? '—' }}</td>
                    <td class="num">{{ number_format($itemQuantity, 0, ',', '.') }}</td>
                    <td class="num">{{ number_format($itemUnitUsd, 2, ',', '.') }}</td>
                    <td class="num">{{ number_format($itemTotalUsd, 2, ',', '.') }}</td>
                    @if ($bcvRateValue > 0)
                        <td class="num">{{ number_format(round($itemUnitUsd * $bcvRateValue, 2), 2, ',', '.') }}</td>
                        <td class="num">{{ number_format(round($itemTotalUsd * $bcvRateValue, 2), 2, ',', '.') }}</td>
                    @endif
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $bcvRateValue > 0 ? 9 : 7 }}">Sin ítems registrados.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if(filled($quote->observations))
        <p class="section-title section-title--observations">Observaciones</p>
        <table class="observations-box">
            <tr>
                <td>{{ $quote->observations }}</td>
            </tr>
        </table>
    @endif

    <table class="summary">
        <tr>
            <td class="summary-heading" colspan="2">Resumen de cotización</td>
        </tr>
        <tr>
            <td class="summary-label">Costo base</td>
            <td class="summary-amount">US$ {{ number_format($publicCostoUsd, 2, ',', '.') }}</td>
        </tr>
        <tr>
            <td class="summary-label">Subtotal</td>
            <td class="summary-amount">US$ {{ number_format($publicSubtotalUsd, 2, ',', '.') }}</td>
        </tr>
        @if($showsVes)
            <tr>
                <td class="summary-label">Tasa BCV del día de la cotización</td>
                <td class="summary-amount">Bs. {{ number_format($bcvRateValue, 4, ',', '.') }} por US$ 1</td>
            </tr>
        @endif
        <tr class="summary-total{{ $showsVes ? ' summary-total--first' : '' }}">
            <td class="summary-label">Total en dólares (US$)</td>
            <td class="summary-amount">US$ {{ number_format($publicTotalUsd, 2, ',', '.') }}</td>
        </tr>
        @if($showsVes)
            <tr class="summary-total">
                <td class="summary-label">Total en bolívares (VES)</td>
                <td class="summary-amount">Bs. {{ number_format($publicTotalVes, 2, ',', '.') }}</td>
            </tr>
        @endif
    </table>

    @include('documents.partials.operations-seal')

    <div class="footer">
        <strong>TU DOCTOR EN CASA, C. A. RIF.: J-50358368-1</strong><br>
        Dirección Comercial: Av. Francisco de Miranda, Centro Lido, Torre A, Piso 12, Oficina 124. El Rosal, Caracas.<br>
        Teléfono MediChat atención 24 horas: (0424) 213 21 12- Celular Coordinación de servicios: (0414) 901 03 52<br>
        Correo: 24H@tudrencasa.com IG: @tudrencasa WEB: https://tudrencasa.com/
    </div>
</body>
</html>
