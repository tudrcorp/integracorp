<?php

declare(strict_types=1);

namespace App\Services\Farmadoc;

use App\Models\FarmadocInventoryAdjustment;
use App\Support\Farmadoc\FarmadocException;

/**
 * Ajustes de inventario en el API de Farmadoc: aplicar y consultar. Permiso «ajustes-inventario-tdg»
 * en el cliente API de Farmadoc, que además exige que la sucursal sea visible para la clave.
 *
 * Los errores llegan como {@see FarmadocException} con el código HTTP de Farmadoc (0 si no hubo
 * respuesta): 422 significa que Farmadoc no acepta ese ajuste y reintentar no sirve.
 */
final class FarmadocInventoryAdjustmentsClient
{
    private const PATH = '/api/external/inventory-adjustments';

    public function __construct(private readonly FarmadocMeneGrandeHttp $http) {}

    public function isConfigured(): bool
    {
        return $this->http->isConfigured();
    }

    /**
     * @return array<string, mixed> el ajuste tal como lo devuelve Farmadoc
     *
     * @throws FarmadocException
     */
    public function apply(FarmadocInventoryAdjustment $adjustment): array
    {
        $items = [];

        foreach ($adjustment->items as $item) {
            $items[] = array_filter([
                'product_id' => (int) $item['product_id'],
                'quantity' => (int) $item['quantity'],
                'unit_cost' => isset($item['unit_cost']) && is_numeric($item['unit_cost']) && (float) $item['unit_cost'] > 0 ? round((float) $item['unit_cost'], 2) : null,
            ], fn (mixed $value): bool => $value !== null);
        }

        return $this->data($this->http->send('post', self::PATH, [
            'reference' => $adjustment->adjustment_number,
            'branch_id' => $adjustment->branch_id,
            'reason' => $adjustment->reason,
            'notes' => mb_substr($adjustment->notes, 0, 1000),
            'requested_by' => mb_substr((string) $adjustment->created_by_name, 0, 200),
            'items' => $items,
        ], 30), 'Farmadoc no confirmó el ajuste.');
    }

    /**
     * @return array<string, mixed>
     *
     * @throws FarmadocException
     */
    public function show(string $adjustmentNumber): array
    {
        return $this->data($this->http->send('get', self::PATH.'/'.rawurlencode($adjustmentNumber)), 'Farmadoc no pudo informar el ajuste.');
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

        throw new FarmadocException(FarmadocMeneGrandeHttp::failureMessage($response['status'], $response['json'], $default), $response['status']);
    }
}
