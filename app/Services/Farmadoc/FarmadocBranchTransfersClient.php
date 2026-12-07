<?php

declare(strict_types=1);

namespace App\Services\Farmadoc;

use App\Models\FarmadocBranchTransfer;
use App\Support\Farmadoc\FarmadocException;

/**
 * Traslados entre sucursales TDG en el API de Farmadoc: crear y consultar. Permiso
 * «traslados-sucursales-tdg» en el cliente API de Farmadoc, que además exige que origen y destino
 * sean sucursales visibles para la clave.
 *
 * Los errores llegan como {@see FarmadocException} con el código HTTP de Farmadoc (0 si no hubo
 * respuesta): 422 significa que Farmadoc no acepta esos datos y reintentar no sirve.
 */
final class FarmadocBranchTransfersClient
{
    private const PATH = '/api/external/branch-transfers';

    public function __construct(private readonly FarmadocMeneGrandeHttp $http) {}

    public function isConfigured(): bool
    {
        return $this->http->isConfigured();
    }

    /**
     * @return array<string, mixed> datos del traslado tal como los devuelve Farmadoc
     *
     * @throws FarmadocException
     */
    public function place(FarmadocBranchTransfer $transfer): array
    {
        $items = [];

        foreach ($transfer->items as $item) {
            $items[] = ['product_id' => (int) $item['product_id'], 'quantity' => (int) $item['quantity']];
        }

        return $this->data($this->http->send('post', self::PATH, [
            'transfer_number' => $transfer->transfer_number,
            'from_branch_id' => $transfer->origin_branch_id,
            'to_branch_id' => $transfer->destination_branch_id,
            'requested_by' => mb_substr((string) $transfer->created_by_name, 0, 200),
            'notes' => $transfer->notes !== null ? mb_substr($transfer->notes, 0, 1000) : null,
            'items' => $items,
        ], 30), 'Farmadoc no confirmó el traslado.');
    }

    /**
     * @return array<string, mixed>
     *
     * @throws FarmadocException
     */
    public function status(string $transferNumber): array
    {
        return $this->data($this->http->send('get', self::PATH.'/'.rawurlencode($transferNumber)), 'Farmadoc no pudo informar el estado del traslado.');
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
