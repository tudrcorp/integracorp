<?php

declare(strict_types=1);

namespace App\Services\Farmadoc;

use App\Support\Farmadoc\FarmadocException;

/**
 * Fallas de existencia de telemedicina en Farmadoc. Exige el permiso «despachos-telemedicina»
 * (despachos y fallas de telemedicina) en la clave del API. Idempotente por referencia: reenviar
 * actualiza la revisión sin duplicar.
 */
final class FarmadocStockFailureClient
{
    public const PATH = '/api/external/stock-failures';

    private const TIMEOUT_SECONDS = 20;

    public function __construct(private readonly FarmadocMeneGrandeHttp $http) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{id: int, created: bool}
     *
     * @throws FarmadocException
     */
    public function send(array $payload): array
    {
        $response = $this->http->send('post', self::PATH, $payload, self::TIMEOUT_SECONDS);

        if (! in_array($response['status'], [200, 201], true)) {
            throw new FarmadocException(
                FarmadocMeneGrandeHttp::failureMessage($response['status'], $response['json'], 'Farmadoc no pudo registrar la falla.'),
                $response['status'],
            );
        }

        $id = (int) ($response['json']['data']['id'] ?? 0);

        if ($id <= 0) {
            throw new FarmadocException('Farmadoc respondió con un formato inesperado al registrar la falla.');
        }

        return ['id' => $id, 'created' => ($response['json']['created'] ?? false) === true];
    }
}
