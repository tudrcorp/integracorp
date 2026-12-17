<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use Filament\Support\ArrayRecord;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Inventario de la sucursal «MENE GRANDE - MAPFRE TDG» de Farmadoc, tal como lo ve Operaciones:
 * existencias, el precio de venta que se cobra en la sucursal y el costo (en USD). El costo solo se
 * muestra a quien tiene el permiso {@see \App\Support\Filament\BusinessFilamentActionPermissionRegistry::VIEW_MENE_GRANDE_COSTS}.
 *
 * Todo lo que llega del API pasa por {@see normalize()}: solo se guardan las claves conocidas, con su
 * tipo y largo acotados. Un campo nuevo o inesperado de Farmadoc nunca llega a la vista.
 */
final class FarmadocMeneGrandeInventory
{
    public const PATH = '/api/external/inventory/mene-grande';

    /** Filas máximas que se aceptan de una respuesta. */
    public const MAX_ROWS = 20000;

    public const STATUS_LOW = 'low';

    public const STATUS_STABLE = 'stable';

    public const STATUS_OUT = 'out';

    /** @var list<int> */
    public const PER_PAGE_OPTIONS = [10, 25, 50, 100];

    public const PRICE_SPECIAL = 'special';

    public const PRICE_DIRECT = 'direct';

    public const PRICE_CALCULATED = 'calculated';

    /** Precio del cliente del API: costo + su % de ganancia (+ IVA si aplica), calculado en Farmadoc. */
    public const PRICE_CLIENT_MARGIN = 'client_margin';

    /** El cliente del API no tiene % de ganancia configurado en Farmadoc: no hay precio. */
    public const PRICE_MISSING_MARGIN = 'missing_margin';

    /** El producto no tiene costo en Farmadoc: no hay precio. */
    public const PRICE_MISSING_COST = 'missing_cost';

    /** Columnas que solo puede ver (ni ordenar) quien tiene el permiso de costos. */
    public const COST_COLUMNS = ['cost_price', 'cost_with_vat'];

    /** @var list<string> */
    private const SORTABLE = ['name', 'code', 'category', 'quantity', 'available_quantity', 'reserved_quantity', 'last_movement_at', 'sale_price', 'sale_price_with_vat', 'cost_price', 'cost_with_vat'];

    private const NUMERIC_SORT = ['quantity', 'available_quantity', 'reserved_quantity', 'sale_price', 'sale_price_with_vat', 'cost_price', 'cost_with_vat'];

    /** Un monto unitario por encima de esto es un dato roto, no un precio. */
    private const MAX_AMOUNT = 1_000_000;

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_OUT => 'Sin existencia',
            self::STATUS_LOW => 'Bajo stock',
            self::STATUS_STABLE => 'Estable',
        ];
    }

    public static function statusLabel(?string $status): string
    {
        return self::statusOptions()[$status] ?? 'Estable';
    }

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            self::STATUS_OUT => 'gray',
            self::STATUS_LOW => 'danger',
            default => 'success',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function priceSourceOptions(): array
    {
        return [
            self::PRICE_SPECIAL => 'Precio especial de la sucursal',
            self::PRICE_DIRECT => 'Precio directo del producto',
            self::PRICE_CALCULATED => 'Precio calculado',
            self::PRICE_CLIENT_MARGIN => 'Costo + % de ganancia',
            self::PRICE_MISSING_MARGIN => 'Falta el % de ganancia en Farmadoc',
            self::PRICE_MISSING_COST => 'Sin costo en Farmadoc',
        ];
    }

    /**
     * Segunda línea de la columna de precio: de dónde sale (costo + %) o por qué no hay precio.
     *
     * @param  array<string, mixed>  $row
     */
    public static function priceSourceNote(array $row): ?string
    {
        $source = $row['price_source'] ?? null;

        return match ($source) {
            self::PRICE_CLIENT_MARGIN => is_numeric($row['profit_percentage'] ?? null) ? 'Costo + '.self::percentage((float) $row['profit_percentage']) : self::priceSourceOptions()[$source],
            self::PRICE_MISSING_MARGIN, self::PRICE_MISSING_COST, self::PRICE_SPECIAL, self::PRICE_DIRECT => self::priceSourceOptions()[$source],
            default => null,
        };
    }

    /**
     * Aviso para la pantalla cuando Farmadoc no envía precios porque falta el % del cliente del API.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function missingMarginNotice(array $rows): ?string
    {
        foreach ($rows as $row) {
            if (($row['price_source'] ?? null) === self::PRICE_MISSING_MARGIN) {
                return 'Sin precios: en Farmadoc falta el % de ganancia del cliente del API de IntegraCorp (Clientes API → «Precio para el cliente»). El precio es el costo más ese porcentaje.';
            }
        }

        return null;
    }

    public static function percentage(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',').' %';
    }

    public static function money(mixed $value): string
    {
        if (! is_numeric($value)) {
            return '—';
        }

        return '$ '.number_format((float) $value, 2, ',', '.');
    }

    /**
     * Valida y limpia la respuesta del API.
     *
     * @param  mixed  $payload  JSON ya decodificado
     * @return array{branch_id: int|null, branch_name: string|null, generated_at: string|null, rows: list<array<string, mixed>>}
     *
     * @throws FarmadocException si la respuesta no tiene la forma esperada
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
        $seen = [];

        foreach ($payload['data'] as $raw) {
            $row = is_array($raw) ? self::row($raw) : null;

            if ($row === null || isset($seen[$row['key']])) {
                continue;
            }

            $seen[$row['key']] = true;
            $rows[] = $row;
        }

        $branch = is_array($payload['branch'] ?? null) ? $payload['branch'] : [];

        return [
            'branch_id' => FarmadocVisibleBranches::positiveInt($branch['id'] ?? null),
            'branch_name' => self::text($branch['name'] ?? null, 255),
            'generated_at' => self::date($payload['generated_at'] ?? null),
            'rows' => $rows,
        ];
    }

    /**
     * Fila lista para la tabla de Filament: su llave de registro es el número de inventario.
     *
     * Filament identifica cada fila de una tabla con datos propios por el campo
     * {@see ArrayRecord::getKeyName()} (`__key`). Sin él, numera las filas por su posición
     * en la página (0, 1, 2…) y la selección masiva no se puede relacionar con el producto.
     * Se agrega al entregar la página (no al guardar la copia) para que también sirva con
     * copias del inventario guardadas antes de este cambio.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function asTableRecord(array $row): array
    {
        $row[ArrayRecord::getKeyName()] = (string) ($row['key'] ?? $row['inventory_id'] ?? '');

        return $row;
    }

    /**
     * Filas marcadas en la tabla: las llaves que manda el navegador son números de inventario.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<int|string, mixed>  $keys
     * @return list<array<string, mixed>>
     */
    public static function selectedRows(array $rows, array $keys): array
    {
        $wanted = [];

        foreach ($keys as $key) {
            if (is_int($key) || (is_string($key) && $key !== '')) {
                $wanted[(string) $key] = true;
            }
        }

        if ($wanted === []) {
            return [];
        }

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => isset($wanted[(string) ($row['key'] ?? '')]),
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>|null  $filters  tal cual los guarda Filament
     */
    public static function paginate(
        array $rows,
        ?array $filters,
        ?string $search,
        int $page,
        int $perPage,
        ?string $sortColumn = null,
        ?string $sortDirection = null,
        bool $canSeeCosts = false,
    ): LengthAwarePaginator {
        if (! $canSeeCosts && in_array($sortColumn, self::COST_COLUMNS, true)) {
            $sortColumn = null;
            $sortDirection = null;
        }

        $perPage = in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : 25;
        $sorted = self::sort(self::search(self::applyFilters($rows, $filters), $search), $sortColumn, $sortDirection);
        $total = count($sorted);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);

        return new LengthAwarePaginator(
            array_map(self::asTableRecord(...), array_slice($sorted, ($page - 1) * $perPage, $perPage)),
            $total,
            $perPage,
            $page,
            ['path' => '/'],
        );
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>|null  $filters
     * @return list<array<string, mixed>>
     */
    public static function applyFilters(array $rows, ?array $filters): array
    {
        $status = $filters['stock_status']['value'] ?? null;
        $status = is_string($status) && array_key_exists($status, self::statusOptions()) ? $status : null;

        $category = $filters['category']['value'] ?? null;
        $category = is_string($category) && $category !== '' ? $category : null;

        $onlyActive = (bool) ($filters['only_active']['isActive'] ?? false);

        if ($status === null && $category === null && ! $onlyActive) {
            return $rows;
        }

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => ($status === null || $row['stock_status'] === $status)
                && ($category === null || $row['category'] === $category)
                && (! $onlyActive || $row['product_is_active'] !== false),
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function search(array $rows, ?string $search): array
    {
        $term = Str::lower(trim((string) $search));

        if ($term === '') {
            return $rows;
        }

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => str_contains($row['search_text'], $term),
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string>
     */
    public static function categoryOptions(array $rows): array
    {
        $categories = [];

        foreach ($rows as $row) {
            if (is_string($row['category'] ?? null) && $row['category'] !== '') {
                $categories[$row['category']] = $row['category'];
            }
        }

        ksort($categories, SORT_NATURAL | SORT_FLAG_CASE);

        return $categories;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{products: int, low: int, out: int, units: float}
     */
    public static function summary(array $rows): array
    {
        $summary = ['products' => count($rows), 'low' => 0, 'out' => 0, 'units' => 0.0];

        foreach ($rows as $row) {
            $summary['units'] += max(0.0, (float) $row['quantity']);

            if ($row['stock_status'] === self::STATUS_LOW) {
                $summary['low']++;
            } elseif ($row['stock_status'] === self::STATUS_OUT) {
                $summary['out']++;
            }
        }

        return $summary;
    }

    public static function quantity(mixed $value): string
    {
        if (! is_numeric($value)) {
            return '—';
        }

        $number = (float) $value;
        $decimals = fmod($number, 1.0) === 0.0 ? 0 : 2;

        return number_format($number, $decimals, ',', '.');
    }

    /**
     * Segunda línea de la columna «Producto»: categoría · presentación · concentración.
     *
     * @param  array<string, mixed>  $row
     */
    public static function detailsLine(array $row): ?string
    {
        $parts = array_filter(
            [$row['category'] ?? null, $row['presentation_type'] ?? null, $row['concentration'] ?? null],
            static fn (mixed $value): bool => is_string($value) && $value !== '',
        );

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * @param  array<mixed>  $raw
     * @return array<string, mixed>|null
     */
    private static function row(array $raw): ?array
    {
        $inventoryId = self::positiveInt($raw['inventory_id'] ?? null);

        if ($inventoryId === null) {
            return null;
        }

        $quantity = self::number($raw['quantity'] ?? null) ?? 0.0;
        $available = self::number($raw['available_quantity'] ?? null) ?? $quantity;
        $reorder = self::number($raw['reorder_point'] ?? null);
        $minimum = self::number($raw['minimum_stock'] ?? null);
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
            'key' => (string) $inventoryId,
            'inventory_id' => $inventoryId,
            'product_id' => self::positiveInt($raw['product_id'] ?? null),
            'code' => self::text($raw['code'] ?? null, 64),
            'name' => self::text($raw['name'] ?? null, 255) ?? 'Producto sin nombre',
            'product_is_active' => is_bool($raw['product_is_active'] ?? null) ? $raw['product_is_active'] : null,
            'category' => self::text($raw['category'] ?? null, 120),
            'presentation_type' => self::text($raw['presentation_type'] ?? null, 120),
            'concentration' => self::text($raw['concentration'] ?? null, 120),
            'active_ingredients' => $ingredients === [] ? null : implode(', ', $ingredients),
            'stock_status' => self::status($quantity, $reorder, $minimum),
            'quantity' => $quantity,
            'available_quantity' => $available,
            'reserved_quantity' => self::number($raw['reserved_quantity'] ?? null) ?? 0.0,
            'reorder_point' => $reorder,
            'minimum_stock' => $minimum,
            'maximum_stock' => self::number($raw['maximum_stock'] ?? null),
            'storage_location' => self::text($raw['storage_location'] ?? null, 120),
            'allow_negative_stock' => ($raw['allow_negative_stock'] ?? false) === true,
            'last_movement_at' => self::date($raw['last_movement_at'] ?? null),
            'last_stock_take_at' => self::date($raw['last_stock_take_at'] ?? null),
            'sale_price' => self::amount($raw['sale_price'] ?? null),
            'sale_price_with_vat' => self::amount($raw['sale_price_with_vat'] ?? null),
            'applies_vat' => is_bool($raw['applies_vat'] ?? null) ? $raw['applies_vat'] : null,
            'price_source' => is_string($raw['price_source'] ?? null) && array_key_exists($raw['price_source'], self::priceSourceOptions()) ? $raw['price_source'] : null,
            'cost_price' => self::amount($raw['cost_price'] ?? null),
            'cost_with_vat' => self::amount($raw['cost_with_vat'] ?? null),
            'profit_percentage' => self::amount($raw['profit_percentage'] ?? null),
        ];

        $row['search_text'] = Str::lower(implode(' ', array_filter(
            [$row['name'], $row['code'], $row['category'], $row['active_ingredients'], $row['presentation_type'], $row['concentration'], $row['storage_location']],
            static fn (mixed $value): bool => is_string($value) && $value !== '',
        )));

        return $row;
    }

    /**
     * Misma regla que Farmadoc (existencia ≤ punto de reorden, o ≤ stock mínimo si no hay reorden),
     * más «sin existencia» cuando no queda nada.
     */
    private static function status(float $quantity, ?float $reorder, ?float $minimum): string
    {
        if ($quantity <= 0) {
            return self::STATUS_OUT;
        }

        $threshold = $reorder ?? $minimum ?? 0.0;

        return $threshold > 0 && $quantity <= $threshold ? self::STATUS_LOW : self::STATUS_STABLE;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function sort(array $rows, ?string $sortColumn, ?string $sortDirection): array
    {
        $column = in_array($sortColumn, self::SORTABLE, true) ? $sortColumn : 'name';
        $descending = $sortDirection === 'desc';
        $numeric = in_array($column, self::NUMERIC_SORT, true);

        usort($rows, static function (array $left, array $right) use ($column, $descending, $numeric): int {
            $comparison = $numeric
                ? ((float) ($left[$column] ?? 0)) <=> ((float) ($right[$column] ?? 0))
                : strnatcasecmp((string) ($left[$column] ?? ''), (string) ($right[$column] ?? ''));

            if ($comparison === 0) {
                $comparison = $left['inventory_id'] <=> $right['inventory_id'];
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

    private static function number(mixed $value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        return is_finite($number) && abs($number) < 1e12 ? round($number, 3) : null;
    }

    /**
     * Monto unitario en USD: numérico, finito, no negativo y razonable; si no, no se muestra.
     */
    private static function amount(mixed $value): ?float
    {
        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
            return null;
        }

        $number = (float) $value;

        return is_finite($number) && $number >= 0 && $number < self::MAX_AMOUNT ? round($number, 4) : null;
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && ctype_digit($value) && strlen($value) <= 18) {
            return (int) $value > 0 ? (int) $value : null;
        }

        return null;
    }

    private static function date(mixed $value): ?string
    {
        if (! is_string($value) || $value === '' || strlen($value) > 40) {
            return null;
        }

        try {
            return Carbon::parse($value)->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }
}
