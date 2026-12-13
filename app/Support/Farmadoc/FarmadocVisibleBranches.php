<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

/**
 * Sucursales de Farmadoc que la clave de IntegraCorp puede ver (las marca el administrador de Farmadoc
 * en la clave del API). Cada una dice si se puede consultar su inventario (Inventario TDG), si se le
 * puede hacer un Pedido de Medicamentos, si puede ser origen o destino de un traslado entre sucursales y si
 * se puede ajustar su inventario (Ajustes de Inventario).
 * Todo lo que llega pasa por {@see normalize()}.
 */
final class FarmadocVisibleBranches
{
    public const PATH = '/api/external/visible-branches';

    public const PURPOSE_INVENTORY = 'inventory';

    public const PURPOSE_ORDERS = 'orders';

    /** Origen o destino de un traslado entre sucursales TDG. */
    public const PURPOSE_TRANSFERS = 'transfers';

    /** Sucursal cuyo inventario se puede ajustar (Ajustes de Inventario). */
    public const PURPOSE_ADJUSTMENTS = 'adjustments';

    private const MAX_BRANCHES = 200;

    /**
     * @return array{origin_name: string|null, branches: list<array{id: int, name: string, code: string|null, city: string|null, state: string|null, inventory: bool, orders: bool, transfers: bool, adjustments: bool}>}
     *
     * @throws FarmadocException
     */
    public static function normalize(mixed $payload): array
    {
        if (! is_array($payload) || ! is_array($payload['data'] ?? null) || ! array_is_list($payload['data']) || count($payload['data']) > self::MAX_BRANCHES) {
            throw new FarmadocException('Farmadoc respondió con un formato inesperado al listar las sucursales.');
        }

        $branches = [];

        foreach ($payload['data'] as $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $id = self::positiveInt($raw['id'] ?? null);
            $name = self::text($raw['name'] ?? null, 255);

            if ($id === null || $name === null || isset($branches[$id])) {
                continue;
            }

            $branches[$id] = [
                'id' => $id,
                'name' => $name,
                'code' => self::text($raw['code'] ?? null, 60),
                'city' => self::text($raw['city'] ?? null, 100),
                'state' => self::text($raw['state'] ?? null, 100),
                'inventory' => ($raw['inventory'] ?? false) === true,
                'orders' => ($raw['orders'] ?? false) === true,
                'transfers' => ($raw['transfers'] ?? false) === true,
                'adjustments' => ($raw['adjustments'] ?? false) === true,
            ];
        }

        return [
            'origin_name' => self::text(is_array($payload['origin'] ?? null) ? ($payload['origin']['name'] ?? null) : null, 255),
            'branches' => array_values($branches),
        ];
    }

    /**
     * Sucursales para un uso (inventario o pedidos).
     *
     * @param  list<array<string, mixed>>  $branches
     * @return list<array{id: int, name: string, code: string|null, city: string|null, state: string|null, inventory: bool, orders: bool, transfers: bool, adjustments: bool}>
     */
    public static function for(array $branches, string $purpose): array
    {
        $key = match ($purpose) {
            self::PURPOSE_ORDERS => 'orders',
            self::PURPOSE_TRANSFERS => 'transfers',
            self::PURPOSE_ADJUSTMENTS => 'adjustments',
            default => 'inventory',
        };

        return array_values(array_filter($branches, fn (array $branch): bool => ($branch[$key] ?? false) === true));
    }

    /**
     * @param  list<array<string, mixed>>  $branches
     * @return array{id: int, name: string, code: string|null, city: string|null, state: string|null, inventory: bool, orders: bool, transfers: bool, adjustments: bool}|null
     */
    public static function find(array $branches, mixed $id, string $purpose): ?array
    {
        $id = self::positiveInt($id);

        if ($id === null) {
            return null;
        }

        foreach (self::for($branches, $purpose) as $branch) {
            if ($branch['id'] === $id) {
                return $branch;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $branches
     * @return array<int, string> id → «Nombre · Ciudad»
     */
    public static function options(array $branches, string $purpose): array
    {
        $options = [];

        foreach (self::for($branches, $purpose) as $branch) {
            $options[$branch['id']] = $branch['name'].($branch['city'] !== null ? ' · '.$branch['city'] : '');
        }

        return $options;
    }

    public static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/^[1-9]\d{0,17}$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value));
        $clean = (string) preg_replace('/\s+/u', ' ', $clean);

        return $clean === '' ? null : mb_substr($clean, 0, $max);
    }
}
