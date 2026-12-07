<?php

declare(strict_types=1);

namespace App\Support\Operations\Reports;

use App\Models\Log;
use App\Support\Operations\OperationServiceOrderDocuments;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Quién finalizó cada orden de servicio y cuándo, según la auditoría de seguridad
 * (`AUDIT_OPERATIONS_SERVICE_ORDER_FINALIZED`, registrada desde el 20/10/2026).
 *
 * Es el respaldo de los reportes para órdenes cuyos documentos no guardaron quién los
 * cargó o que no tienen comprobante. La tabla `logs` no tiene índice por acción: se lee
 * una sola vez por reporte (llamar a {@see reset()} al empezar a armarlo).
 */
final class ServiceOrderFinalizationAudit
{
    /** @var array<int, array{by: string|null, at: Carbon|null}>|null */
    private static ?array $finalizations = null;

    public static function reset(): void
    {
        self::$finalizations = null;
    }

    /**
     * @return array{by: string|null, at: Carbon|null}|null
     */
    public static function for(int $orderId): ?array
    {
        return self::all()[$orderId] ?? null;
    }

    /**
     * @return array<int, array{by: string|null, at: Carbon|null}> id de la orden → última finalización
     */
    public static function all(): array
    {
        if (self::$finalizations !== null) {
            return self::$finalizations;
        }

        $map = [];
        $timezone = (string) config('app.timezone');

        Log::query()
            ->where('action', OperationServiceOrderDocuments::AUDIT_FINALIZED)
            ->select(['id', 'response', 'created_at'])
            ->orderBy('id')
            ->chunkById(500, function (Collection $logs) use (&$map, $timezone): void {
                foreach ($logs as $log) {
                    $response = (string) $log->response;
                    $payload = json_decode($response, true);
                    $orderId = is_array($payload) ? (int) ($payload['details']['operation_service_order_id'] ?? 0) : 0;

                    if ($orderId <= 0 && preg_match('/"operation_service_order_id":(\d+)/', $response, $match) === 1) {
                        $orderId = (int) $match[1];
                    }

                    if ($orderId <= 0) {
                        continue;
                    }

                    $name = is_array($payload) ? trim((string) ($payload['user']['name'] ?? '')) : '';
                    $at = null;

                    try {
                        $at = is_array($payload) && is_string($payload['timestamp'] ?? null)
                            ? Carbon::parse($payload['timestamp'])->timezone($timezone)
                            : ($log->created_at !== null ? Carbon::parse($log->created_at)->timezone($timezone) : null);
                    } catch (Throwable) {
                        $at = null;
                    }

                    $map[$orderId] = ['by' => $name !== '' ? $name : null, 'at' => $at];
                }
            });

        return self::$finalizations = $map;
    }
}
