<?php

declare(strict_types=1);

namespace App\Services\Farmadoc;

use App\Models\FarmadocTransferOrder;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocManualOrderItems;
use App\Support\Farmadoc\FarmadocMeneGrandeCatalog;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Pedido de Medicamentos en el API de Farmadoc: catálogo por sucursal destino, crear, consultar, aprobar
 * el traslado y reportar diferencias. Permiso «pedidos-mene-grande» en el cliente API de Farmadoc, que
 * además solo deja usar las sucursales visibles para la clave.
 *
 * Los errores llegan como {@see FarmadocException} con el código HTTP de Farmadoc (0 si no hubo
 * respuesta): 422 significa que Farmadoc no acepta esos datos y reintentar no sirve.
 */
final class FarmadocMeneGrandeOrdersClient
{
    public const CATALOG_CACHE_KEY = 'farmadoc.mene-grande.catalog';

    public const CATALOG_STALE_KEY = 'farmadoc.mene-grande.catalog.stale';

    private const CATALOG_CACHE_SECONDS = 120;

    private const CATALOG_STALE_HOURS = 24;

    private const ORDERS_PATH = '/api/external/mene-grande/orders';

    public function __construct(private readonly FarmadocMeneGrandeHttp $http) {}

    public function isConfigured(): bool
    {
        return $this->http->isConfigured();
    }

    /**
     * Catálogo de Las Delicias con las existencias de la sucursal destino. Caché propia por sucursal.
     *
     * @return array{origin_name: string|null, destination_id: int|null, destination_name: string|null, rows: list<array<string, mixed>>, fetched_at: string|null, stale: bool, error: string|null}
     */
    public function catalog(int $branchId, bool $refresh = false): array
    {
        $cacheKey = self::CATALOG_CACHE_KEY.'.'.$branchId;
        $staleKey = self::CATALOG_STALE_KEY.'.'.$branchId;

        if (! $refresh) {
            $cached = $this->cachedCatalog($cacheKey, $branchId);

            if ($cached !== null) {
                return $cached;
            }
        }

        try {
            return Cache::lock('farmadoc.mene-grande.catalog.fetch.'.$branchId, 40)->block(35, function () use ($refresh, $branchId, $cacheKey, $staleKey): array {
                $cached = $this->cachedCatalog($cacheKey, $branchId);

                if ($cached !== null && ! $refresh) {
                    return $cached;
                }

                $response = $this->http->send('get', FarmadocMeneGrandeCatalog::PATH, ['branch_id' => $branchId]);

                if ($response['status'] !== 200) {
                    throw new FarmadocException(FarmadocMeneGrandeHttp::failureMessage($response['status'], $response['json'], 'Farmadoc no pudo entregar el catálogo.'), $response['status']);
                }

                $normalized = FarmadocMeneGrandeCatalog::normalize($response['json']);

                if ($normalized['destination_id'] !== $branchId) {
                    throw new FarmadocException('Farmadoc respondió con el catálogo de otra sucursal. Intente de nuevo.');
                }

                $snapshot = [...$normalized, 'fetched_at' => now()->toIso8601String(), 'stale' => false, 'error' => null];

                Cache::put($cacheKey, $snapshot, now()->addSeconds(self::CATALOG_CACHE_SECONDS));
                Cache::put($staleKey, $snapshot, now()->addHours(self::CATALOG_STALE_HOURS));

                return $snapshot;
            });
        } catch (Throwable $exception) {
            if (! $exception instanceof FarmadocException) {
                report($exception);
            }

            $message = $exception instanceof FarmadocException ? $exception->getMessage() : 'Farmadoc está tardando en responder. Intente de nuevo en unos segundos.';

            // Sin acceso a la sucursal no se sigue mostrando el catálogo viejo.
            $stale = $exception->getCode() === 403 ? null : $this->cachedCatalog($staleKey, $branchId);

            if ($stale === null) {
                Cache::forget($staleKey);

                return ['origin_name' => null, 'destination_id' => $branchId, 'destination_name' => null, 'rows' => [], 'fetched_at' => null, 'stale' => false, 'error' => $message];
            }

            $snapshot = [...$stale, 'stale' => true, 'error' => $message];
            Cache::put($cacheKey, $snapshot, now()->addSeconds(60));

            return $snapshot;
        }
    }

    /**
     * @return array<string, mixed> datos del pedido tal como los devuelve Farmadoc
     *
     * @throws FarmadocException
     */
    public function place(FarmadocTransferOrder $order): array
    {
        $partner = trim((string) config('services.farmadoc.partner_company'));
        $clientId = (int) config('services.farmadoc.client_id');

        if ($partner === '' || $clientId < 1) {
            throw new FarmadocException('Falta configurar el aliado o el cliente de IntegraCorp en Farmadoc. Avísale a soporte.');
        }

        $items = [];

        foreach ($order->items as $item) {
            $items[] = ['product_id' => (int) $item['product_id'], 'quantity' => (int) $item['quantity']];
        }

        $payload = [
            'partner_company' => $partner,
            'client_id' => $clientId,
            'order_number' => $order->order_number,
            'branch_id' => $order->destination_branch_id,
            'requested_by' => mb_substr((string) $order->created_by_name, 0, 200),
            'notes' => $order->notes !== null ? mb_substr($order->notes, 0, 1000) : null,
            'items' => $items,
        ];

        // Productos no catalogados: solo informativos, Farmadoc los muestra a su analista.
        $manual = FarmadocManualOrderItems::clean($order->manual_items);

        if ($manual !== []) {
            $payload['manual_items'] = $manual;
        }

        return $this->data($this->http->send('post', self::ORDERS_PATH, $payload, 30), 'Farmadoc no confirmó el pedido.');
    }

    /**
     * Agrega productos (del catálogo y/o no catalogados) a un pedido pendiente. Idempotente por
     * referencia: reintentar el mismo envío no agrega dos veces. Farmadoc lo rechaza (409) si ya creó el
     * traslado o el pedido dejó de estar pendiente.
     *
     * @param  list<array{product_id: int, quantity: int}>  $items
     * @param  list<array{name: string|null, active_ingredient: string|null, code: string|null, quantity: int}>  $manualItems
     * @return array<string, mixed>
     *
     * @throws FarmadocException
     */
    public function appendItems(FarmadocTransferOrder $order, array $items, array $manualItems, string $reference, string $requestedBy): array
    {
        return $this->data($this->http->send('post', self::ORDERS_PATH.'/'.rawurlencode($order->order_number).'/items', [
            'reference' => $reference,
            'requested_by' => mb_substr($requestedBy, 0, 200),
            'items' => $items,
            'manual_items' => $manualItems,
        ], 30), 'Farmadoc no confirmó los productos agregados.');
    }

    /**
     * @return array<string, mixed>
     *
     * @throws FarmadocException
     */
    public function status(string $orderNumber): array
    {
        return $this->data($this->http->send('get', self::ORDERS_PATH.'/'.rawurlencode($orderNumber)), 'Farmadoc no pudo informar el estado del pedido.');
    }

    /**
     * @return array<string, mixed>
     *
     * @throws FarmadocException
     */
    public function approve(string $orderNumber, string $fingerprint, string $reviewedBy): array
    {
        return $this->data($this->http->send('post', self::ORDERS_PATH.'/'.rawurlencode($orderNumber).'/approve', [
            'fingerprint' => $fingerprint,
            'reviewed_by' => mb_substr($reviewedBy, 0, 200),
        ], 40), 'Farmadoc no pudo aprobar el traslado.');
    }

    /**
     * @return array<string, mixed>
     *
     * @throws FarmadocException
     */
    public function reportDifference(string $orderNumber, string $fingerprint, string $note, string $reviewedBy): array
    {
        return $this->data($this->http->send('post', self::ORDERS_PATH.'/'.rawurlencode($orderNumber).'/difference', [
            'fingerprint' => $fingerprint,
            'note' => mb_substr($note, 0, 1000),
            'reviewed_by' => mb_substr($reviewedBy, 0, 200),
        ]), 'Farmadoc no pudo registrar la diferencia.');
    }

    /**
     * @param  array{status: int, json: mixed}  $response
     * @return array<string, mixed>
     *
     * @throws FarmadocException
     */
    private function data(array $response, string $default): array
    {
        $data = is_array($response['json']) ? ($response['json']['data'] ?? null) : null;

        if ($response['status'] >= 200 && $response['status'] < 300 && is_array($data)) {
            return $data;
        }

        $exception = new FarmadocException(FarmadocMeneGrandeHttp::failureMessage($response['status'], $response['json'], $default), $response['status']);

        // En un 409 Farmadoc devuelve el estado actual del pedido para refrescar la vista.
        if (is_array($data)) {
            $exception->remoteData = $data;
        }

        throw $exception;
    }

    /**
     * @return array{origin_name: string|null, destination_id: int|null, destination_name: string|null, rows: list<array<string, mixed>>, fetched_at: string|null, stale: bool, error: string|null}|null
     */
    private function cachedCatalog(string $key, int $branchId): ?array
    {
        try {
            $value = Cache::get($key);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        if (! is_array($value) || ! is_array($value['rows'] ?? null) || ($value['destination_id'] ?? null) !== $branchId) {
            return null;
        }

        return [
            'origin_name' => is_string($value['origin_name'] ?? null) ? $value['origin_name'] : null,
            'destination_id' => $branchId,
            'destination_name' => is_string($value['destination_name'] ?? null) ? $value['destination_name'] : null,
            'rows' => $value['rows'],
            'fetched_at' => is_string($value['fetched_at'] ?? null) ? $value['fetched_at'] : null,
            'stale' => (bool) ($value['stale'] ?? false),
            'error' => is_string($value['error'] ?? null) ? $value['error'] : null,
        ];
    }
}
