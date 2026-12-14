<?php

declare(strict_types=1);

namespace App\Services\Farmadoc;

use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocVisibleBranches;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Kardex de un producto en una sucursal TDG, leído de Farmadoc (solo lectura) para la bitácora de
 * Inventario TDG. Exige el permiso «kardex-inventario-tdg» en el cliente API de Farmadoc.
 *
 * Guarda 30 s la respuesta por producto: abrir la bitácora, filtrar o exportar el PDF no vuelve a
 * consultar Farmadoc cada vez. «Actualizar» en la bitácora la pide de nuevo.
 *
 * Un rechazo también se guarda (60 s si es 403/404, 15 s si Farmadoc falló): mientras Farmadoc no
 * habilite el kardex, cada bitácora no paga una llamada que ya se sabe que no va a responder.
 */
final class FarmadocInventoryKardexClient
{
    public const PATH = '/api/external/inventory-kardex/';

    public const CACHE_SECONDS = 30;

    public const LIMIT = 300;

    public const ERROR_CACHE_SECONDS = 60;

    public const FAILURE_CACHE_SECONDS = 15;

    private const CACHE_KEY = 'farmadoc.inventory-kardex.';

    public function __construct(private readonly FarmadocMeneGrandeHttp $http) {}

    /**
     * @return array{
     *     inventory_id: int,
     *     product_id: int|null,
     *     product_name: string|null,
     *     code: string|null,
     *     branch_id: int|null,
     *     branch_name: string|null,
     *     quantity: float,
     *     reserved_quantity: float,
     *     movements_count: int,
     *     movements_total: float,
     *     balanced: bool,
     *     first_movement_at: string|null,
     *     truncated: bool,
     *     generated_at: string|null,
     *     movements: list<array{id: int, type: string, type_label: string, quantity: float, balance_after: float, unit_cost: float|null, batch_number: string|null, expiry_date: string|null, reference: string|null, reference_kind: string|null, notes: string|null, created_by: string|null, created_at: string|null}>
     * }
     *
     * @param  string  $scope  versión de la sucursal ({@see \App\Support\Farmadoc\FarmadocInventoryLogbookLoader}):
     *                         un movimiento confirmado la cambia y el kardex guardado deja de servir
     *
     * @throws FarmadocException con el código HTTP de Farmadoc (403 si no tiene el permiso del kardex)
     */
    public function kardex(int $inventoryId, bool $refresh = false, string $scope = ''): array
    {
        $key = self::CACHE_KEY.($scope !== '' ? $scope.'.' : '').$inventoryId;

        if (! $refresh) {
            if (is_array($cached = Cache::get($key))) {
                return $cached;
            }

            if (is_array($failure = Cache::get($key.'.error')) && is_string($failure['message'] ?? null)) {
                throw new FarmadocException($failure['message'], (int) ($failure['status'] ?? 502));
            }
        }

        try {
            $response = $this->http->send('get', self::PATH.$inventoryId, ['limit' => self::LIMIT], 20);
        } catch (FarmadocException $exception) {
            Cache::put($key.'.error', ['status' => $exception->getCode() ?: 502, 'message' => $exception->getMessage()], now()->addSeconds(self::FAILURE_CACHE_SECONDS));

            throw $exception;
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $message = match ($response['status']) {
                403 => 'Farmadoc todavía no habilita el kardex para IntegraCorp: en Farmadoc, marque el permiso «kardex-inventario-tdg» en el cliente API de IntegraCorp.',
                404 => 'Farmadoc ya no tiene ese producto en el inventario de la sucursal.',
                default => FarmadocMeneGrandeHttp::failureMessage($response['status'], $response['json'], 'Farmadoc no pudo entregar el kardex. Intente de nuevo en unos minutos.'),
            };

            Cache::put($key.'.error', ['status' => $response['status'], 'message' => $message], now()->addSeconds(
                in_array($response['status'], [403, 404], true) ? self::ERROR_CACHE_SECONDS : self::FAILURE_CACHE_SECONDS,
            ));

            throw new FarmadocException($message, $response['status']);
        }

        $data = self::normalize($response['json']['data'] ?? null, $inventoryId);
        Cache::put($key, $data, now()->addSeconds(self::CACHE_SECONDS));
        Cache::forget($key.'.error');

        return $data;
    }

    /**
     * Respuesta de Farmadoc a una forma conocida: tipos, textos acotados y nada que no se use.
     *
     * @return array<string, mixed>
     *
     * @throws FarmadocException
     */
    public static function normalize(mixed $data, int $inventoryId): array
    {
        if (! is_array($data) || (int) ($data['inventory_id'] ?? 0) !== $inventoryId || ! is_array($data['movements'] ?? null)) {
            throw new FarmadocException('Farmadoc respondió el kardex con una forma inesperada. Avísele a soporte.', 502);
        }

        $movements = [];

        foreach (array_slice($data['movements'], 0, 500) as $movement) {
            if (! is_array($movement) || ! is_numeric($movement['quantity'] ?? null) || ! is_numeric($movement['balance_after'] ?? null)) {
                continue;
            }

            $movements[] = [
                'id' => (int) ($movement['id'] ?? 0),
                'type' => self::text($movement['type'] ?? null, 40) ?? 'otro',
                'type_label' => self::text($movement['type_label'] ?? null, 60) ?? 'Movimiento',
                'quantity' => round((float) $movement['quantity'], 3),
                'balance_after' => round((float) $movement['balance_after'], 3),
                'unit_cost' => is_numeric($movement['unit_cost'] ?? null) ? round((float) $movement['unit_cost'], 4) : null,
                'batch_number' => self::text($movement['batch_number'] ?? null, 80),
                'expiry_date' => self::text($movement['expiry_date'] ?? null, 10),
                'reference' => self::text($movement['reference'] ?? null, 160),
                'reference_kind' => self::text($movement['reference_kind'] ?? null, 40),
                'notes' => self::text($movement['notes'] ?? null, 1000),
                'created_by' => self::text($movement['created_by'] ?? null, 255),
                'created_at' => self::text($movement['created_at'] ?? null, 40),
            ];
        }

        return [
            'inventory_id' => $inventoryId,
            'product_id' => FarmadocVisibleBranches::positiveInt($data['product_id'] ?? null),
            'product_name' => self::text($data['product_name'] ?? null, 255),
            'code' => self::text($data['code'] ?? null, 64),
            'branch_id' => FarmadocVisibleBranches::positiveInt($data['branch_id'] ?? null),
            'branch_name' => self::text($data['branch_name'] ?? null, 255),
            'quantity' => round((float) ($data['quantity'] ?? 0), 3),
            'reserved_quantity' => round((float) ($data['reserved_quantity'] ?? 0), 3),
            'movements_count' => max(0, (int) ($data['movements_count'] ?? count($movements))),
            'movements_total' => round((float) ($data['movements_total'] ?? 0), 3),
            'balanced' => ($data['balanced'] ?? false) === true,
            'first_movement_at' => self::text($data['first_movement_at'] ?? null, 40),
            'truncated' => ($data['truncated'] ?? false) === true,
            'generated_at' => self::text($data['generated_at'] ?? null, 40),
            'movements' => $movements,
        ];
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $clean = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value) ?? '') ?? '');

        return $clean === '' ? null : Str::limit($clean, $max, '…');
    }
}
