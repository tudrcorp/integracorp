<?php

declare(strict_types=1);

namespace App\Support\Operations\Reports;

use App\Enums\OperationReportType;
use App\Filament\Operations\Resources\OperationMedicationInvoices\OperationMedicationInvoiceResource;
use App\Models\OperationCoordinationService;
use App\Models\OperationMedicationInvoice;
use App\Models\OperationMedicationInvoiceItem;
use App\Models\OperationServiceOrder;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use App\Support\Operations\CoordinationServiceQuoteManager;
use App\Support\Operations\MedicationInvoiceLifecycle;
use App\Support\Operations\MedicationInvoicePayerChange;
use Generator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reporte de facturas a pacientes: el mismo para la acción masiva de la tabla y para el
 * Generador de reportes de Operaciones.
 *
 * Primero un resumen por estatus (facturas, líneas, unidades, US$ y Bs., con su TOTAL) y luego
 * una fila por factura con la totalización al pie. Las anuladas se listan (dejan traza) pero no
 * suman al total. Parte de la consulta del recurso, así que un usuario de proveedor nunca ve
 * más facturas que en la tabla. Tres consultas en total: las filas (cursor, con orden y
 * referencia en subconsultas) y dos agregadas por estatus.
 */
final class MedicationInvoiceReportBuilder
{
    /** Tope de facturas elegidas a mano en una sola acción masiva. */
    public const MAX_SELECTED = 20000;

    /**
     * Columnas que caben en el PDF horizontal; Excel y CSV traen todas.
     *
     * @var list<int>
     */
    private const PDF_COLUMNS = [0, 2, 3, 6, 9, 10, 11, 14, 16];

    public static function allows(): bool
    {
        return OperationMedicationInvoiceResource::canViewAny()
            && BusinessFilamentActionAccess::userCan(BusinessFilamentActionPermissionRegistry::REPORT_MEDICATION_INVOICES);
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            OperationMedicationInvoice::STATUS_PENDING_PAYMENT => MedicationInvoiceLifecycle::statusLabel(OperationMedicationInvoice::STATUS_PENDING_PAYMENT),
            OperationMedicationInvoice::STATUS_INVOICED => MedicationInvoiceLifecycle::statusLabel(OperationMedicationInvoice::STATUS_INVOICED),
            OperationMedicationInvoice::STATUS_PAID => MedicationInvoiceLifecycle::statusLabel(OperationMedicationInvoice::STATUS_PAID),
            OperationMedicationInvoice::STATUS_ANNULLED => MedicationInvoiceLifecycle::statusLabel(OperationMedicationInvoice::STATUS_ANNULLED),
        ];
    }

    /**
     * @return Builder<OperationMedicationInvoice>
     */
    public static function query(OperationReportFilters $filters): Builder
    {
        $query = OperationMedicationInvoiceResource::getEloquentQuery();

        if ($filters->invoiceIds !== []) {
            return $query->whereIn('operation_medication_invoices.id', $filters->invoiceIds);
        }

        return $query
            ->whereBetween('operation_medication_invoices.issued_at', [$filters->from->startOfDay(), $filters->to->endOfDay()])
            ->when($filters->invoiceStatuses !== [], fn (Builder $q): Builder => $q->whereIn('operation_medication_invoices.status', $filters->invoiceStatuses))
            ->when($filters->invoiceTypes !== [], fn (Builder $q): Builder => $q->whereIn('operation_medication_invoices.invoice_type', $filters->invoiceTypes));
    }

    public static function count(OperationReportFilters $filters): int
    {
        return self::query($filters)->count();
    }

    public static function build(OperationReportType $type, OperationReportFilters $filters, ?int $rowLimit = null): OperationReportData
    {
        $summary = self::summary($filters);

        // El select va antes de withCount/withSum: si va después, borra esas columnas calculadas.
        $rowsQuery = self::query($filters)
            ->select([
                'operation_medication_invoices.id', 'invoice_number', 'manual_invoice_number', 'issued_at', 'patient_name', 'patient_identification',
                'payer_type', 'payer_name', 'case_code', 'claim_number', 'operation_coordination_service_id', 'operation_service_order_id',
                'operation_quote_generator_id', 'status', 'invoice_type', 'total_usd', 'bcv_rate', 'total_ves',
                'issued_by_name', 'paid_at', 'payment_method', 'payment_reference',
            ])
            ->addSelect([
                'report_order_number' => OperationServiceOrder::query()
                    ->withoutGlobalScopes()
                    ->select('order_number')
                    ->whereColumn('operation_service_orders.id', 'operation_medication_invoices.operation_service_order_id')
                    ->limit(1),
                'report_case_reference' => OperationCoordinationService::query()
                    ->withoutGlobalScopes()
                    ->select('reference_number')
                    ->whereColumn('operation_coordination_services.id', 'operation_medication_invoices.operation_coordination_service_id')
                    ->limit(1),
            ])
            ->withCount('items')
            ->withSum('items as units', 'quantity')
            ->orderBy('operation_medication_invoices.issued_at')
            ->orderBy('operation_medication_invoices.id');

        if ($rowLimit !== null) {
            $rowsQuery->limit($rowLimit);
        }

        $rows = (static function () use ($rowsQuery): Generator {
            foreach ($rowsQuery->cursor() as $invoice) {
                $payerType = MedicationInvoicePayerChange::currentType($invoice);

                yield [
                    $invoice->displayNumber(),
                    OperationMedicationInvoice::typeLabel($invoice->invoice_type),
                    $invoice->issued_at?->format('d/m/Y H:i'),
                    (string) $invoice->patient_name,
                    $invoice->patient_identification,
                    MedicationInvoicePayerChange::currentName($invoice).($payerType === OperationMedicationInvoice::PAYER_CORPORATE ? ' (grupo corporativo)' : ''),
                    $invoice->case_code,
                    filled($invoice->report_case_reference) ? (string) $invoice->report_case_reference : null,
                    filled($invoice->claim_number) ? (string) $invoice->claim_number : null,
                    filled($invoice->report_order_number) ? (string) $invoice->report_order_number : null,
                    $invoice->operation_quote_generator_id ? CoordinationServiceQuoteManager::formatCoordinationQuoteNumber((int) $invoice->operation_quote_generator_id) : null,
                    MedicationInvoiceLifecycle::statusLabel($invoice->status),
                    (int) $invoice->items_count,
                    (int) $invoice->units,
                    round((float) $invoice->total_usd, 2),
                    round((float) $invoice->bcv_rate, 2),
                    round((float) $invoice->total_ves, 2),
                    $invoice->issued_by_name,
                    $invoice->paid_at?->format('d/m/Y'),
                    filled($invoice->payment_method) ? MedicationInvoiceLifecycle::paymentMethodLabel($invoice->payment_method) : null,
                    $invoice->payment_reference,
                ];
            }
        })();

        $valid = $summary['count'] - $summary['annulled_count'];

        return new OperationReportData(
            title: $type->label(),
            headings: [
                'N.º factura', 'Tipo', 'Emisión', 'Paciente', 'Cédula', 'A nombre de', 'N.º de caso', 'Referencia del caso', 'N.º de siniestro',
                'N.º orden de servicio', 'N.º cotización', 'Estado', 'Líneas', 'Unidades', 'Total (US$)', 'Tasa BCV', 'Total (Bs.)',
                'Emitida por', 'Cobrada el', 'Forma de pago', 'Referencia de pago',
            ],
            rows: $rows,
            totals: $summary['count'] === 0 ? null : [
                'TOTAL (sin anuladas)', '', '', '', '', '', '', '', '', '', '',
                $valid.' '.($valid === 1 ? 'factura' : 'facturas'),
                $summary['lines'],
                $summary['units'],
                $summary['total_usd'],
                '',
                $summary['total_ves'],
                '', '', '', '',
            ],
            numericColumns: [12, 13, 14, 15, 16],
            criteria: [...self::criteria($filters), ...self::summaryLines($summary)],
            pdfColumns: self::PDF_COLUMNS,
            totalRows: $summary['count'],
            leadingSections: $summary['count'] === 0 ? [] : [self::statusSection($summary)],
            detailTitle: 'Detalle de facturas',
        );
    }

    /**
     * Totales: una consulta agrupada por estatus para las facturas y otra para sus líneas.
     * Montos, líneas y unidades del total excluyen las anuladas; `by_status` las trae aparte.
     *
     * @return array{count: int, annulled_count: int, pending_count: int, invoiced_count: int, paid_count: int, pending_usd: float, invoiced_usd: float, paid_usd: float, annulled_usd: float, total_usd: float, total_ves: float, lines: int, units: int, by_status: array<string, array{count: int, lines: int, units: int, usd: float, ves: float}>}
     */
    public static function summary(OperationReportFilters $filters): array
    {
        $annulled = OperationMedicationInvoice::STATUS_ANNULLED;
        $invoiceIds = self::query($filters)->select('operation_medication_invoices.id');

        $invoiceRows = OperationMedicationInvoice::query()
            ->whereIn('id', $invoiceIds)
            ->toBase()
            ->select('status')
            ->selectRaw('COUNT(*) AS invoice_count')
            ->selectRaw('COALESCE(SUM(total_usd), 0) AS sum_usd')
            ->selectRaw('COALESCE(SUM(total_ves), 0) AS sum_ves')
            ->groupBy('status')
            ->get();

        $itemRows = OperationMedicationInvoiceItem::query()
            ->join('operation_medication_invoices as report_invoice', 'report_invoice.id', '=', 'operation_medication_invoice_items.operation_medication_invoice_id')
            ->whereIn('report_invoice.id', self::query($filters)->select('operation_medication_invoices.id'))
            ->toBase()
            ->select('report_invoice.status')
            ->selectRaw('COUNT(*) AS sum_lines')
            ->selectRaw('COALESCE(SUM(operation_medication_invoice_items.quantity), 0) AS sum_units')
            ->groupBy('report_invoice.status')
            ->get()
            ->keyBy('status');

        $byStatus = [];

        foreach (array_keys(self::statusOptions()) as $status) {
            $byStatus[$status] = ['count' => 0, 'lines' => 0, 'units' => 0, 'usd' => 0.0, 'ves' => 0.0];
        }

        foreach ($invoiceRows as $row) {
            $status = (string) $row->status;
            $items = $itemRows->get($status);

            $byStatus[$status] = [
                'count' => (int) $row->invoice_count,
                'lines' => (int) ($items->sum_lines ?? 0),
                'units' => (int) ($items->sum_units ?? 0),
                'usd' => round((float) $row->sum_usd, 2),
                'ves' => round((float) $row->sum_ves, 2),
            ];
        }

        $valid = array_filter($byStatus, static fn (string $status): bool => $status !== $annulled, ARRAY_FILTER_USE_KEY);
        $sum = static fn (array $rows, string $key): float|int => array_sum(array_column($rows, $key));

        return [
            'count' => (int) $sum($byStatus, 'count'),
            'annulled_count' => $byStatus[$annulled]['count'],
            'pending_count' => $byStatus[OperationMedicationInvoice::STATUS_PENDING_PAYMENT]['count'],
            'invoiced_count' => $byStatus[OperationMedicationInvoice::STATUS_INVOICED]['count'],
            'paid_count' => $byStatus[OperationMedicationInvoice::STATUS_PAID]['count'],
            'pending_usd' => $byStatus[OperationMedicationInvoice::STATUS_PENDING_PAYMENT]['usd'],
            'invoiced_usd' => $byStatus[OperationMedicationInvoice::STATUS_INVOICED]['usd'],
            'paid_usd' => $byStatus[OperationMedicationInvoice::STATUS_PAID]['usd'],
            'annulled_usd' => $byStatus[$annulled]['usd'],
            'total_usd' => round((float) $sum($valid, 'usd'), 2),
            'total_ves' => round((float) $sum($valid, 'ves'), 2),
            'lines' => (int) $sum($valid, 'lines'),
            'units' => (int) $sum($valid, 'units'),
            'by_status' => $byStatus,
        ];
    }

    /**
     * Resumen por estatus: solo los estatus con facturas; las anuladas se muestran pero no suman.
     *
     * @param  array{by_status: array<string, array{count: int, lines: int, units: int, usd: float, ves: float}>, count: int, annulled_count: int, lines: int, units: int, total_usd: float, total_ves: float}  $summary
     * @return array{title: string, headings: list<string>, rows: list<list<scalar|null>>, totals: list<scalar|null>, numericColumns: list<int>}
     */
    private static function statusSection(array $summary): array
    {
        $rows = [];

        foreach ($summary['by_status'] as $status => $row) {
            if ($row['count'] === 0) {
                continue;
            }

            $label = self::statusOptions()[$status] ?? MedicationInvoiceLifecycle::statusLabel($status);

            $rows[] = [
                $status === OperationMedicationInvoice::STATUS_ANNULLED ? $label.' (no suma)' : $label,
                $row['count'],
                $row['lines'],
                $row['units'],
                $row['usd'],
                $row['ves'],
            ];
        }

        return [
            'title' => 'Resumen por estatus',
            'headings' => ['Estatus', 'Facturas', 'Líneas', 'Unidades', 'Total (US$)', 'Total (Bs.)'],
            'rows' => $rows,
            'totals' => ['TOTAL (sin anuladas)', $summary['count'] - $summary['annulled_count'], $summary['lines'], $summary['units'], $summary['total_usd'], $summary['total_ves']],
            'numericColumns' => [1, 2, 3, 4, 5],
        ];
    }

    /**
     * @return list<string>
     */
    private static function criteria(OperationReportFilters $filters): array
    {
        if ($filters->invoiceIds !== []) {
            return ['Facturas seleccionadas en la tabla: '.number_format(count($filters->invoiceIds), 0, ',', '.')];
        }

        $lines = ['Emitidas del '.$filters->from->format('d/m/Y').' al '.$filters->to->format('d/m/Y')];

        if ($filters->invoiceTypes !== []) {
            $lines[] = 'Tipo: '.implode(', ', array_map(fn (string $type): string => OperationMedicationInvoice::typeLabel($type), $filters->invoiceTypes));
        }

        if ($filters->invoiceStatuses !== []) {
            $labels = array_map(fn (string $status): string => self::statusOptions()[$status] ?? $status, $filters->invoiceStatuses);
            $lines[] = 'Estado: '.implode(', ', $labels);
        }

        return $lines;
    }

    /**
     * @param  array{count: int, annulled_count: int, pending_count: int, invoiced_count: int, paid_count: int, pending_usd: float, invoiced_usd: float, paid_usd: float, annulled_usd: float, total_usd: float, total_ves: float, lines: int, units: int, by_status: array<string, array{count: int, lines: int, units: int, usd: float, ves: float}>}  $summary
     * @return list<string>
     */
    private static function summaryLines(array $summary): array
    {
        $usd = static fn (float $amount): string => 'US$ '.number_format($amount, 2, ',', '.');

        return [
            'Pendientes por cobrar: '.$summary['pending_count'].' ('.$usd($summary['pending_usd']).') · Facturadas: '.$summary['invoiced_count'].' ('.$usd($summary['invoiced_usd']).') · Cobradas: '.$summary['paid_count'].' ('.$usd($summary['paid_usd']).')'
                .' · Anuladas: '.$summary['annulled_count'].' ('.$usd($summary['annulled_usd']).', no suman)',
            'Total facturado: '.$usd($summary['total_usd']).' · Bs. '.number_format($summary['total_ves'], 2, ',', '.').' · '.$summary['units'].($summary['units'] === 1 ? ' unidad.' : ' unidades.'),
        ];
    }
}
