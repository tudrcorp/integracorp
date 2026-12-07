<?php

declare(strict_types=1);

namespace App\Support\Operations\Reports;

use App\Enums\OperationReportType;
use App\Models\OperationServiceOrder;
use App\Support\Operations\OperationServiceOrderDocuments;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Reporte «Entrega de medicamentos»: una fila por orden de servicio de medicamentos emitida en el
 * periodo, con cuánto se tardó en entregar.
 *
 * - Emisión: cuándo se creó la orden.
 * - Entrega: solo las órdenes FINALIZADAS. Es la carga del comprobante de entrega (al finalizar se
 *   carga en el mismo paso); sin comprobante, la finalización registrada en la auditoría.
 * - Las órdenes en gestión salen «Sin entregar» con el tiempo que llevan esperando; las caducadas,
 *   «Caducada sin entrega». Las canceladas no entran.
 */
final class MedicationDeliveryReportBuilder
{
    public const SERVICE_TYPE = 'MEDICAMENTOS';

    public const STATUS_FINALIZED = 'FINALIZADO';

    public const STATUS_EXPIRED = 'CADUCADA';

    /** @var list<string> */
    public const EXCLUDED_STATUSES = ['CANCELADA', 'CANCELADO'];

    public const PENDING_LABEL = 'Sin entregar';

    public const EXPIRED_LABEL = 'Caducada sin entrega';

    public const UNKNOWN_DELIVERY_LABEL = 'Finalizada sin fecha registrada';

    /**
     * Excel y CSV traen además las horas en número; el PDF muestra el tiempo legible.
     *
     * @var list<int>
     */
    private const PDF_COLUMNS = [0, 1, 2, 3, 4, 5, 6, 7];

    private const CHUNK = 250;

    /**
     * @return Builder<OperationServiceOrder>
     */
    public static function query(OperationReportFilters $filters): Builder
    {
        return OperationServiceOrder::query()
            ->where('operation_service_orders.service_type', self::SERVICE_TYPE)
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('operation_service_orders.status')
                ->orWhereNotIn('operation_service_orders.status', self::EXCLUDED_STATUSES))
            ->whereBetween('operation_service_orders.created_at', [
                $filters->from->startOfDay(),
                $filters->to->endOfDay(),
            ]);
    }

    public static function count(OperationReportFilters $filters): int
    {
        return self::query($filters)->count();
    }

    public static function build(OperationReportType $type, OperationReportFilters $filters, ?int $rowLimit = null): OperationReportData
    {
        ServiceOrderFinalizationAudit::reset();

        $now = Carbon::now();
        $deliveries = self::deliveries($filters);
        $summary = self::summary($deliveries, $now);

        $rowsQuery = self::query($filters)
            ->select([
                'operation_service_orders.id',
                'operation_service_orders.operation_coordination_service_id',
                'operation_service_orders.order_number',
                'operation_service_orders.status',
                'operation_service_orders.created_at',
            ])
            ->with([
                'operationCoordinationService:id,telemedicine_case_id,telemedicine_patient_id,patient,ci_patient',
                'operationCoordinationService.telemedicineCase:id,code',
                'operationCoordinationService.telemedicinePatient:id,full_name,nro_identificacion',
                'operationServiceOrderItems:id,operation_service_order_id,item_name,quantity',
            ])
            ->orderBy('operation_service_orders.id');

        if ($rowLimit !== null) {
            $rowsQuery->limit($rowLimit);
        }

        $rows = (static function () use ($rowsQuery, $deliveries, $now): Generator {
            foreach ($rowsQuery->lazyById(self::CHUNK, 'operation_service_orders.id', 'id') as $order) {
                yield self::row($order, $deliveries[(int) $order->id] ?? null, $now);
            }
        })();

        $totals = $summary['count'] === 0 ? null : [
            'TOTAL',
            $summary['count'].' '.($summary['count'] === 1 ? 'orden' : 'órdenes'),
            '',
            '',
            '',
            '',
            $summary['delivered'].' '.($summary['delivered'] === 1 ? 'entregada' : 'entregadas'),
            $summary['average_minutes'] !== null ? 'Promedio '.self::duration($summary['average_minutes']) : '',
            $summary['average_minutes'] !== null ? self::hours($summary['average_minutes']) : '',
        ];

        return new OperationReportData(
            title: $type->label(),
            headings: [
                'Nro. de caso',
                'Nro. de orden de servicio',
                'Paciente',
                'Cédula de identidad',
                'Fecha y hora de solicitud (emisión)',
                'Medicamentos',
                'Fecha y hora de entrega',
                'Tiempo de entrega',
                'Tiempo de entrega (horas)',
            ],
            rows: $rows,
            totals: $totals,
            numericColumns: [8],
            criteria: [...self::criteria($filters), ...self::summaryLines($summary)],
            pdfColumns: self::PDF_COLUMNS,
            totalRows: $summary['count'],
        );
    }

    /**
     * «2 d 3 h», «5 h 20 min» o «35 min».
     */
    public static function duration(int $minutes): string
    {
        $minutes = max(0, $minutes);
        $days = intdiv($minutes, 1440);
        $hours = intdiv($minutes % 1440, 60);
        $rest = $minutes % 60;

        if ($days > 0) {
            return $days.' d'.($hours > 0 ? ' '.$hours.' h' : '');
        }

        if ($hours > 0) {
            return $hours.' h'.($rest > 0 ? ' '.$rest.' min' : '');
        }

        return $rest.' min';
    }

    public static function hours(int $minutes): float
    {
        return round(max(0, $minutes) / 60, 2);
    }

    /**
     * Entrega de cada orden del periodo, en una sola lectura liviana (para el resumen y las filas).
     *
     * @return array<int, array{status: string, issued_at: Carbon, delivered_at: Carbon|null}>
     */
    private static function deliveries(OperationReportFilters $filters): array
    {
        $map = [];

        self::query($filters)
            ->select(['operation_service_orders.id', 'operation_service_orders.status', 'operation_service_orders.created_at', 'operation_service_orders.uploaded_documents'])
            ->chunkById(self::CHUNK, function (Collection $orders) use (&$map): void {
                foreach ($orders as $order) {
                    $status = mb_strtoupper(trim((string) $order->status));
                    $issuedAt = $order->created_at instanceof Carbon ? $order->created_at : Carbon::parse($order->created_at);

                    $map[(int) $order->id] = [
                        'status' => $status,
                        'issued_at' => $issuedAt,
                        'delivered_at' => $status === self::STATUS_FINALIZED ? self::deliveredAt($order) : null,
                    ];
                }
            }, 'operation_service_orders.id', 'id');

        return $map;
    }

    private static function deliveredAt(OperationServiceOrder $order): ?Carbon
    {
        $receipt = OperationServiceOrderDocuments::latestMedicationDeliveryReceipt($order->uploaded_documents);

        if ($receipt !== null && $receipt['uploaded_at'] !== null) {
            try {
                return Carbon::parse($receipt['uploaded_at'], (string) config('app.timezone'));
            } catch (Throwable) {
                // Fecha ilegible: se usa la auditoría.
            }
        }

        return ServiceOrderFinalizationAudit::for((int) $order->id)['at'] ?? null;
    }

    /**
     * @param  array{status: string, issued_at: Carbon, delivered_at: Carbon|null}|null  $delivery
     * @return list<scalar|null>
     */
    private static function row(OperationServiceOrder $order, ?array $delivery, Carbon $now): array
    {
        $coordination = $order->operationCoordinationService;
        $patient = $coordination?->telemedicinePatient;
        $issuedAt = $delivery['issued_at'] ?? $order->created_at;
        $status = $delivery['status'] ?? mb_strtoupper(trim((string) $order->status));
        $deliveredAt = $delivery['delivered_at'] ?? null;

        [$deliveryLabel, $timeLabel, $hours] = match (true) {
            $deliveredAt !== null => [
                $deliveredAt->format('d/m/Y H:i'),
                self::duration(self::minutesBetween($issuedAt, $deliveredAt)),
                self::hours(self::minutesBetween($issuedAt, $deliveredAt)),
            ],
            $status === self::STATUS_FINALIZED => [self::UNKNOWN_DELIVERY_LABEL, null, null],
            $status === self::STATUS_EXPIRED => [self::EXPIRED_LABEL, null, null],
            default => [self::PENDING_LABEL, $issuedAt !== null ? 'Lleva '.self::duration(self::minutesBetween($issuedAt, $now)) : null, null],
        };

        return [
            $coordination?->telemedicineCase?->code,
            $order->order_number,
            $patient?->full_name ?: $coordination?->patient,
            $patient?->nro_identificacion ?: $coordination?->ci_patient,
            $issuedAt?->format('d/m/Y H:i'),
            self::medications($order),
            $deliveryLabel,
            $timeLabel,
            $hours,
        ];
    }

    private static function medications(OperationServiceOrder $order): ?string
    {
        $lines = $order->operationServiceOrderItems
            ->sortBy('id')
            ->map(static function ($item): string {
                $quantity = is_numeric($item->quantity) ? (float) $item->quantity : null;
                $quantityLabel = $quantity === null ? '' : ' ×'.rtrim(rtrim(number_format($quantity, 2, ',', ''), '0'), ',');

                return trim((string) $item->item_name).$quantityLabel;
            })
            ->filter(static fn (string $line): bool => $line !== '')
            ->values()
            ->all();

        return $lines === [] ? null : implode(' · ', $lines);
    }

    private static function minutesBetween(Carbon $from, Carbon $to): int
    {
        return max(0, (int) floor(($to->getTimestamp() - $from->getTimestamp()) / 60));
    }

    /**
     * @param  array<int, array{status: string, issued_at: Carbon, delivered_at: Carbon|null}>  $deliveries
     * @return array{count: int, delivered: int, pending: int, expired: int, unknown: int, average_minutes: int|null, longest_minutes: int|null, longest_wait_minutes: int|null}
     */
    private static function summary(array $deliveries, Carbon $now): array
    {
        $delivered = [];
        $waits = [];
        $expired = 0;
        $unknown = 0;

        foreach ($deliveries as $delivery) {
            if ($delivery['delivered_at'] !== null) {
                $delivered[] = self::minutesBetween($delivery['issued_at'], $delivery['delivered_at']);
            } elseif ($delivery['status'] === self::STATUS_FINALIZED) {
                $unknown++;
            } elseif ($delivery['status'] === self::STATUS_EXPIRED) {
                $expired++;
            } else {
                $waits[] = self::minutesBetween($delivery['issued_at'], $now);
            }
        }

        return [
            'count' => count($deliveries),
            'delivered' => count($delivered),
            'pending' => count($waits),
            'expired' => $expired,
            'unknown' => $unknown,
            'average_minutes' => $delivered === [] ? null : (int) round(array_sum($delivered) / count($delivered)),
            'longest_minutes' => $delivered === [] ? null : max($delivered),
            'longest_wait_minutes' => $waits === [] ? null : max($waits),
        ];
    }

    /**
     * @return list<string>
     */
    private static function criteria(OperationReportFilters $filters): array
    {
        return ['Órdenes de medicamentos emitidas del '.$filters->from->format('d/m/Y').' al '.$filters->to->format('d/m/Y').' (sin canceladas)'];
    }

    /**
     * @param  array{count: int, delivered: int, pending: int, expired: int, unknown: int, average_minutes: int|null, longest_minutes: int|null, longest_wait_minutes: int|null}  $summary
     * @return list<string>
     */
    private static function summaryLines(array $summary): array
    {
        $lines = ['Órdenes: '.$summary['count'].' · Entregadas: '.$summary['delivered'].' · Sin entregar: '.$summary['pending']
            .($summary['expired'] > 0 ? ' · Caducadas: '.$summary['expired'] : '')
            .($summary['unknown'] > 0 ? ' · Finalizadas sin fecha: '.$summary['unknown'] : '')];

        if ($summary['average_minutes'] !== null) {
            $lines[] = 'Tiempo de entrega: promedio '.self::duration($summary['average_minutes'])
                .' · más largo '.self::duration((int) $summary['longest_minutes']);
        }

        if ($summary['longest_wait_minutes'] !== null) {
            $lines[] = 'La orden sin entregar más antigua lleva '.self::duration($summary['longest_wait_minutes']);
        }

        return $lines;
    }
}
