<?php

declare(strict_types=1);

namespace App\Services\Farmadoc;

use App\Support\Farmadoc\FarmadocException;

/**
 * Despachos de telemedicina en Farmadoc: descontar de una sucursal lo entregado al paciente.
 * Exige el permiso «despachos-telemedicina» en la clave del API. Idempotente por referencia.
 */
final class FarmadocBranchDispatchClient
{
    public const PATH = '/api/external/branch-dispatches';

    private const TIMEOUT_SECONDS = 30;

    public function __construct(private readonly FarmadocMeneGrandeHttp $http) {}

    /**
     * @param  array{reference: string, branch_id: int, requested_by: string, context: array<string, string|null>, lines: list<array{inventory_id: int, product_id: int|null, quantity: int, line_reference: string}>}  $payload
     * @return array{duplicate: bool, lines: list<array<string, mixed>>}
     *
     * @throws FarmadocException
     */
    public function dispatch(array $payload): array
    {
        $response = $this->http->send('post', self::PATH, $payload, self::TIMEOUT_SECONDS);

        if (! in_array($response['status'], [200, 201], true)) {
            throw new FarmadocException(
                FarmadocMeneGrandeHttp::failureMessage($response['status'], $response['json'], 'Farmadoc no pudo registrar el descuento.'),
                $response['status'],
            );
        }

        $data = is_array($response['json']['data'] ?? null) ? $response['json']['data'] : null;

        if ($data === null || ! is_array($data['lines'] ?? null)) {
            throw new FarmadocException('Farmadoc respondió con un formato inesperado al registrar el descuento.');
        }

        return [
            'duplicate' => ($response['json']['duplicate'] ?? false) === true,
            'lines' => array_values(array_filter($data['lines'], 'is_array')),
        ];
    }
}
