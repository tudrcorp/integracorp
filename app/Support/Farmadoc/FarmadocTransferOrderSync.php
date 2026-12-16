<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use App\Models\FarmadocTransferOrder;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Services\Farmadoc\FarmadocMeneGrandeOrdersClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Trae de Farmadoc el estado de un Pedido de Medicamentos (sucursal destino, traslado, líneas, diferencia, aprobación)
 * y lo guarda. Solo acepta valores conocidos: un estado o campo inesperado nunca se guarda tal cual.
 */
final class FarmadocTransferOrderSync
{
    /** Segundos mínimos entre dos consultas automáticas del mismo pedido. */
    public const MIN_INTERVAL_SECONDS = 30;

    private const LINE_STATUSES = ['completo', 'parcial', 'no-disponible', 'pendiente'];

    private const DOCUMENT_TYPES = ['entrega', 'recibido'];

    private const DOCUMENT_LINE_STATUSES = ['completo', 'parcial', 'no-disponible'];

    /**
     * @param  array<string, mixed>  $data  `data` de la respuesta de Farmadoc
     *
     * @throws FarmadocException si los datos son de otro pedido
     */
    public static function apply(FarmadocTransferOrder $order, array $data): FarmadocTransferOrder
    {
        if (($data['order_number'] ?? null) !== $order->order_number) {
            throw new FarmadocException('Farmadoc respondió con los datos de otro pedido. Intente de nuevo.');
        }

        $remoteBranchId = FarmadocVisibleBranches::positiveInt($data['destination_branch_id'] ?? null);

        if ($remoteBranchId !== null && $order->destination_branch_id !== null && $remoteBranchId !== (int) $order->destination_branch_id) {
            throw new FarmadocException('Farmadoc reporta otra sucursal destino para este pedido. Avísale a soporte.');
        }

        $status = is_string($data['status'] ?? null) && in_array($data['status'], FarmadocTransferOrder::remoteStatuses(), true)
            ? $data['status']
            : null;

        $transfer = is_array($data['transfer'] ?? null) ? $data['transfer'] : null;
        $difference = $transfer !== null && is_array($transfer['difference'] ?? null) ? $transfer['difference'] : null;
        $fingerprint = $transfer !== null && is_string($transfer['fingerprint'] ?? null) && preg_match('/^[a-f0-9]{64}$/', $transfer['fingerprint']) === 1
            ? $transfer['fingerprint']
            : null;

        $attributes = [
            'farmadoc_order_id' => is_int($data['order_id'] ?? null) ? $data['order_id'] : $order->farmadoc_order_id,
            'service_order_number' => self::text($data['service_order_number'] ?? null, 60) ?? $order->service_order_number,
            'transfer_code' => self::text($transfer['code'] ?? null, 60),
            'transfer_status' => self::text($transfer['status_label'] ?? null, 30),
            'transfer_fingerprint' => $fingerprint,
            'transfer_lines' => self::lines($data['lines'] ?? null),
            'difference_note' => $difference !== null ? self::text($difference['note'] ?? null, 1000) : null,
            'difference_reported_at' => $difference !== null ? self::date($difference['reported_at'] ?? null) : null,
            'difference_reported_by' => $difference !== null ? self::text($difference['reported_by'] ?? null, 200) : null,
            'difference_current' => $difference !== null && ($difference['current'] ?? false) === true,
            'transfer_in_progress_at' => $transfer !== null ? self::date($transfer['in_progress_at'] ?? null) : null,
            'completed_at' => $transfer !== null ? self::date($transfer['completed_at'] ?? null) : null,
            'farmadoc_updated_at' => self::date($data['updated_at'] ?? null),
            'status_checked_at' => now(),
            'status_check_error' => null,
        ];

        // Pedidos anteriores a la elección de sucursal: Farmadoc confirma a dónde iban.
        if ($remoteBranchId !== null && $order->destination_branch_id === null) {
            $attributes['destination_branch_id'] = $remoteBranchId;
            $attributes['destination_branch_name'] = self::text($data['destination'] ?? null, 255) ?? $order->destination_branch_name;
        }

        if (array_key_exists('manual_resolution', $data)) {
            $resolution = is_array($data['manual_resolution']) ? $data['manual_resolution'] : null;
            $attributes['manual_resolution'] = $resolution !== null && self::date($resolution['resolved_at'] ?? null) !== null ? [
                'resolved_at' => self::date($resolution['resolved_at'])?->toIso8601String(),
                'resolved_by' => self::text($resolution['resolved_by'] ?? null, 200),
                'note' => self::text($resolution['note'] ?? null, 1000),
            ] : null;
        }

        if (array_key_exists('documents', $data)) {
            $attributes['documents'] = self::documents($data['documents']);
        }

        if ($status !== null) {
            $attributes['status'] = $status;
        }

        $wasCompleted = $order->status === FarmadocTransferOrder::STATUS_COMPLETED;
        $order->forceFill($attributes)->save();

        // Pedido recibido en la sucursal destino: su existencia cambió.
        if (! $wasCompleted && $order->status === FarmadocTransferOrder::STATUS_COMPLETED) {
            app(FarmadocMeneGrandeInventoryClient::class)->invalidate($order->destination_branch_id);
        }

        return $order;
    }

    /**
     * Consulta Farmadoc y guarda. Devuelve el error para el analista, o null si salió bien.
     */
    public static function refresh(FarmadocTransferOrder $order, FarmadocMeneGrandeOrdersClient $client, bool $force = false): ?string
    {
        if ($order->status === FarmadocTransferOrder::STATUS_SENDING || $order->status === FarmadocTransferOrder::STATUS_REJECTED) {
            return null;
        }

        if (! $force && (($order->isClosed() && ! $order->isMissingDocuments()) || ($order->status_checked_at !== null && $order->status_checked_at->gt(now()->subSeconds(self::MIN_INTERVAL_SECONDS))))) {
            return null;
        }

        $lock = Cache::lock('farmadoc-transfer-order-sync:'.$order->getKey(), 30);

        if (! $lock->get()) {
            return null;
        }

        try {
            self::apply($order, $client->status($order->order_number));

            return null;
        } catch (FarmadocException $exception) {
            $order->forceFill([
                'status_checked_at' => now(),
                'status_check_error' => mb_substr($exception->getMessage(), 0, 500),
            ])->save();

            return $exception->getMessage();
        } catch (Throwable $exception) {
            report($exception);

            return 'No se pudo consultar el estado en Farmadoc.';
        } finally {
            $lock->release();
        }
    }

    /**
     * Nombre visible de un estado de línea.
     */
    public static function lineLabel(?string $status): string
    {
        return match ($status) {
            'completo' => 'Completo',
            'parcial' => 'Parcial',
            'no-disponible' => 'No disponible',
            default => 'Pendiente',
        };
    }

    public static function lineColor(?string $status): string
    {
        return match ($status) {
            'completo' => 'success',
            'parcial' => 'warning',
            'no-disponible' => 'danger',
            default => 'gray',
        };
    }

    /**
     * @return list<array{product_id: int, name: string, code: string|null, ordered: float, transferred: float|null, status: string}>|null
     */
    private static function lines(mixed $lines): ?array
    {
        if (! is_array($lines) || ! array_is_list($lines)) {
            return null;
        }

        $clean = [];

        foreach (array_slice($lines, 0, 400) as $line) {
            if (! is_array($line) || ! is_int($line['product_id'] ?? null)) {
                continue;
            }

            $clean[] = [
                'product_id' => $line['product_id'],
                'name' => self::text($line['name'] ?? null, 255) ?? 'Producto #'.$line['product_id'],
                'code' => self::text($line['code'] ?? null, 64),
                'ordered' => is_numeric($line['ordered'] ?? null) ? round((float) $line['ordered'], 3) : 0.0,
                'transferred' => is_numeric($line['transferred'] ?? null) ? round((float) $line['transferred'], 3) : null,
                'status' => in_array($line['status'] ?? null, self::LINE_STATUSES, true) ? $line['status'] : 'pendiente',
            ];
        }

        return $clean;
    }

    /**
     * Notas de Farmadoc: solo tipos, números y campos conocidos. Lo inesperado se descarta.
     *
     * @return list<array<string, mixed>>
     */
    private static function documents(mixed $documents): array
    {
        if (! is_array($documents) || ! array_is_list($documents)) {
            return [];
        }

        $clean = [];

        foreach (array_slice($documents, 0, 30) as $document) {
            if (! is_array($document)
                || ! in_array($document['type'] ?? null, self::DOCUMENT_TYPES, true)
                || ! is_string($document['number'] ?? null)
                || preg_match('/^N[ER]-\d{6,9}$/', $document['number']) !== 1
                || ! in_array($document['status'] ?? null, ['vigente', 'anulado'], true)) {
                continue;
            }

            $payload = is_array($document['payload'] ?? null) ? $document['payload'] : [];
            $totals = is_array($payload['totals'] ?? null) ? $payload['totals'] : [];

            $clean[] = [
                'type' => $document['type'],
                'number' => $document['number'],
                'status' => $document['status'],
                'issued_at' => self::date($document['issued_at'] ?? null)?->toIso8601String(),
                'issued_by' => self::text($document['issued_by'] ?? null, 200),
                'reconstructed' => ($document['reconstructed'] ?? false) === true,
                'voided_at' => self::date($document['voided_at'] ?? null)?->toIso8601String(),
                'void_reason' => self::text($document['void_reason'] ?? null, 255),
                'payload' => [
                    'order_number' => self::text($payload['order_number'] ?? null, 60),
                    'service_order_number' => self::text($payload['service_order_number'] ?? null, 60),
                    'transfer_code' => self::text($payload['transfer_code'] ?? null, 60),
                    'origin' => self::text($payload['origin'] ?? null, 120),
                    'destination' => self::text($payload['destination'] ?? null, 120),
                    'delivery_person' => self::text($payload['delivery_person'] ?? null, 200),
                    'approved_by' => self::text($payload['approved_by'] ?? null, 200),
                    'approved_at' => self::date($payload['approved_at'] ?? null)?->toIso8601String(),
                    'completed_at' => self::date($payload['completed_at'] ?? null)?->toIso8601String(),
                    'delivery_number' => self::text($payload['delivery_number'] ?? null, 20),
                    'difference_note' => self::text($payload['difference_note'] ?? null, 1000),
                    'difference_reported_by' => self::text($payload['difference_reported_by'] ?? null, 200),
                    'difference_reported_at' => self::date($payload['difference_reported_at'] ?? null)?->toIso8601String(),
                    'lines' => self::documentLines($payload['lines'] ?? null),
                    'totals' => [
                        'lines' => is_numeric($totals['lines'] ?? null) ? (int) $totals['lines'] : 0,
                        'ordered_units' => self::number($totals['ordered_units'] ?? null),
                        'sent_units' => self::number($totals['sent_units'] ?? null),
                        'received_units' => self::number($totals['received_units'] ?? null),
                        'incomplete_lines' => is_numeric($totals['incomplete_lines'] ?? null) ? (int) $totals['incomplete_lines'] : 0,
                    ],
                ],
            ];
        }

        return $clean;
    }

    /**
     * @return list<array{product_id: int, name: string, code: string|null, ordered: float, sent: float, received: float|null, status: string}>
     */
    private static function documentLines(mixed $lines): array
    {
        if (! is_array($lines) || ! array_is_list($lines)) {
            return [];
        }

        $clean = [];

        foreach (array_slice($lines, 0, 400) as $line) {
            if (! is_array($line) || ! is_int($line['product_id'] ?? null)) {
                continue;
            }

            $clean[] = [
                'product_id' => $line['product_id'],
                'name' => self::text($line['name'] ?? null, 255) ?? 'Producto #'.$line['product_id'],
                'code' => self::text($line['code'] ?? null, 64),
                'ordered' => self::number($line['ordered'] ?? null),
                'sent' => self::number($line['sent'] ?? null),
                'received' => is_numeric($line['received'] ?? null) ? self::number($line['received']) : null,
                'status' => in_array($line['status'] ?? null, self::DOCUMENT_LINE_STATUSES, true) ? $line['status'] : 'no-disponible',
            ];
        }

        return $clean;
    }

    private static function number(mixed $value): float
    {
        return is_numeric($value) ? max(0.0, round((float) $value, 3)) : 0.0;
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value));

        return $clean === '' ? null : mb_substr($clean, 0, $max);
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '' || strlen($value) > 40) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
