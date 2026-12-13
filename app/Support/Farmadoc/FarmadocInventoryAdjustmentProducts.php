<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

/**
 * Productos de una sucursal para el formulario de Ajustes de Inventario: todos los de su inventario
 * (se puede aumentar lo que está en cero), buscables por nombre, código o principio activo.
 */
final class FarmadocInventoryAdjustmentProducts
{
    public const SEARCH_LIMIT = 50;

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>> product_id → fila
     */
    public static function index(array $rows): array
    {
        $out = [];

        foreach ($rows as $row) {
            $productId = FarmadocVisibleBranches::positiveInt($row['product_id'] ?? null);

            if ($productId !== null && ! isset($out[$productId])) {
                $out[$productId] = $row;
            }
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $index
     * @return array<int, string> product_id → etiqueta
     */
    public static function search(array $index, string $search): array
    {
        $needle = mb_strtolower(trim($search));
        $results = [];

        foreach ($index as $productId => $row) {
            $haystack = (string) ($row['search_text'] ?? mb_strtolower(implode(' ', array_filter([
                (string) ($row['name'] ?? ''),
                (string) ($row['code'] ?? ''),
                (string) ($row['active_ingredients'] ?? ''),
            ]))));

            if ($needle === '' || str_contains($haystack, $needle)) {
                $results[$productId] = self::label($row);
            }

            if (count($results) >= self::SEARCH_LIMIT) {
                break;
            }
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function label(array $row): string
    {
        return trim((string) ($row['name'] ?? 'Producto'))
            .(filled($row['code'] ?? null) ? ' · '.$row['code'] : '')
            .' · existencia '.FarmadocMeneGrandeInventory::quantity((float) ($row['quantity'] ?? 0));
    }
}
