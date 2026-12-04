<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/**
 * Catálogo del Pedido de Medicamentos: productos activos de Las Delicias, con lo disponible en Las
 * Delicias y lo que hay en la sucursal destino. Sin costos ni precios. Todo lo que llega del API pasa
 * por {@see normalize()} (claves conocidas, tipos y largos acotados).
 */
final class FarmadocMeneGrandeCatalog
{
    public const PATH = '/api/external/mene-grande/catalog';

    public const MAX_ROWS = 30000;

    /** Productos distintos máximos por pedido (mismo tope que Farmadoc). */
    public const MAX_LINES = 200;

    public const MAX_QUANTITY = 100000;

    /** @var list<int> */
    public const PER_PAGE_OPTIONS = [10, 25, 50];

    private const SORTABLE = ['name', 'code', 'category', 'origin_available', 'destination_quantity'];

    /**
     * @return array{origin_name: string|null, destination_id: int|null, destination_name: string|null, rows: list<array<string, mixed>>}
     *
     * @throws FarmadocException
     */
    public static function normalize(mixed $payload): array
    {
        if (! is_array($payload) || ! is_array($payload['data'] ?? null) || ! array_is_list($payload['data'])) {
            throw new FarmadocException('Farmadoc respondió con un formato inesperado.');
        }

        if (count($payload['data']) > self::MAX_ROWS) {
            throw new FarmadocException('Farmadoc devolvió más productos de los que se pueden mostrar.');
        }

        $rows = [];

        foreach ($payload['data'] as $raw) {
            $row = is_array($raw) ? self::row($raw) : null;

            if ($row !== null && ! isset($rows[$row['key']])) {
                $rows[$row['key']] = $row;
            }
        }

        return [
            'origin_name' => self::text(is_array($payload['origin'] ?? null) ? ($payload['origin']['name'] ?? null) : null, 255),
            'destination_id' => FarmadocVisibleBranches::positiveInt(is_array($payload['destination'] ?? null) ? ($payload['destination']['id'] ?? null) : null),
            'destination_name' => self::text(is_array($payload['destination'] ?? null) ? ($payload['destination']['name'] ?? null) : null, 255),
            'rows' => array_values($rows),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>|null  $filters
     * @param  array<int, int>  $cart  product_id → cantidad
     */
    public static function paginate(array $rows, ?array $filters, array $cart, ?string $search, int $page, int $perPage, ?string $sortColumn, ?string $sortDirection): LengthAwarePaginator
    {
        $perPage = in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : 25;
        $filtered = self::search(self::applyFilters($rows, $filters, $cart), $search);
        $sorted = self::sort($filtered, $sortColumn, $sortDirection);
        $total = count($sorted);
        $page = min(max(1, $page), max(1, (int) ceil($total / $perPage)));

        return new LengthAwarePaginator(array_slice($sorted, ($page - 1) * $perPage, $perPage), $total, $perPage, $page, ['path' => '/']);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>|null  $filters
     * @param  array<int, int>  $cart
     * @return list<array<string, mixed>>
     */
    public static function applyFilters(array $rows, ?array $filters, array $cart): array
    {
        $withStock = (bool) ($filters['with_stock']['isActive'] ?? false);
        $inCart = (bool) ($filters['in_cart']['isActive'] ?? false);
        $category = $filters['category']['value'] ?? null;
        $category = is_string($category) && $category !== '' ? $category : null;

        if (! $withStock && ! $inCart && $category === null) {
            return $rows;
        }

        return array_values(array_filter($rows, static fn (array $row): bool => (! $withStock || $row['origin_available'] > 0)
            && (! $inCart || isset($cart[$row['product_id']]))
            && ($category === null || $row['category'] === $category)));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function search(array $rows, ?string $search): array
    {
        $terms = array_values(array_filter(explode(' ', Str::lower(trim((string) $search))), fn (string $term): bool => $term !== ''));

        if ($terms === []) {
            return $rows;
        }

        return array_values(array_filter($rows, static function (array $row) use ($terms): bool {
            foreach ($terms as $term) {
                if (! str_contains($row['search_text'], $term)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string>
     */
    public static function categoryOptions(array $rows): array
    {
        $options = [];

        foreach ($rows as $row) {
            if (is_string($row['category']) && $row['category'] !== '') {
                $options[$row['category']] = $row['category'];
            }
        }

        ksort($options, SORT_NATURAL | SORT_FLAG_CASE);

        return $options;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public static function indexByProduct(array $rows): array
    {
        $index = [];

        foreach ($rows as $row) {
            $index[$row['product_id']] = $row;
        }

        return $index;
    }

    /**
     * Cantidad válida para el pedido, o null si no lo es.
     */
    public static function quantity(mixed $value): ?int
    {
        if (is_string($value)) {
            $value = trim($value);
        }

        if (is_int($value)) {
            $quantity = $value;
        } elseif (is_string($value) && ctype_digit($value) && strlen($value) <= 6) {
            $quantity = (int) $value;
        } elseif (is_float($value) && floor($value) === $value) {
            $quantity = (int) $value;
        } else {
            return null;
        }

        return $quantity >= 1 && $quantity <= self::MAX_QUANTITY ? $quantity : null;
    }

    public static function formatQuantity(mixed $value): string
    {
        return FarmadocMeneGrandeInventory::quantity($value);
    }

    /**
     * @param  array<mixed>  $raw
     * @return array<string, mixed>|null
     */
    private static function row(array $raw): ?array
    {
        $productId = $raw['product_id'] ?? null;
        $productId = is_int($productId) && $productId > 0 ? $productId : null;

        if ($productId === null) {
            return null;
        }

        $ingredients = [];

        if (is_array($raw['active_ingredients'] ?? null)) {
            foreach (array_slice($raw['active_ingredients'], 0, 20) as $ingredient) {
                $clean = self::text($ingredient, 120);

                if ($clean !== null) {
                    $ingredients[] = $clean;
                }
            }
        }

        $row = [
            'key' => (string) $productId,
            'product_id' => $productId,
            'name' => self::text($raw['name'] ?? null, 255) ?? 'Producto #'.$productId,
            'code' => self::text($raw['code'] ?? null, 64) ?? '000'.$productId,
            'category' => self::text($raw['category'] ?? null, 120),
            'concentration' => self::text($raw['concentration'] ?? null, 120),
            'presentation_type' => self::text($raw['presentation_type'] ?? null, 120),
            'active_ingredients' => $ingredients === [] ? null : implode(', ', $ingredients),
            'requires_prescription' => ($raw['requires_prescription'] ?? false) === true,
            'is_controlled_substance' => ($raw['is_controlled_substance'] ?? false) === true,
            'origin_available' => self::number($raw['origin_available'] ?? null),
            'destination_quantity' => self::number($raw['destination_quantity'] ?? null),
        ];

        $row['search_text'] = Str::lower(implode(' ', array_filter(
            [$row['name'], $row['code'], $row['category'], $row['active_ingredients'], $row['concentration'], $row['presentation_type'], self::text($raw['sku'] ?? null, 64)],
            static fn (mixed $value): bool => is_string($value) && $value !== '',
        )));

        return $row;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function sort(array $rows, ?string $column, ?string $direction): array
    {
        $column = in_array($column, self::SORTABLE, true) ? $column : 'name';
        $numeric = in_array($column, ['origin_available', 'destination_quantity'], true);
        $descending = $direction === 'desc';

        usort($rows, static function (array $left, array $right) use ($column, $numeric, $descending): int {
            $comparison = $numeric
                ? $left[$column] <=> $right[$column]
                : strnatcasecmp((string) ($left[$column] ?? ''), (string) ($right[$column] ?? ''));

            if ($comparison === 0) {
                $comparison = $left['product_id'] <=> $right['product_id'];
            }

            return $descending ? -$comparison : $comparison;
        });

        return $rows;
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value));

        return $clean === '' ? null : mb_substr($clean, 0, $max);
    }

    private static function number(mixed $value): float
    {
        if (! is_numeric($value)) {
            return 0.0;
        }

        $number = (float) $value;

        return is_finite($number) && abs($number) < 1e12 ? max(0.0, round($number, 3)) : 0.0;
    }
}
