<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

/**
 * Productos que se pueden trasladar desde una sucursal: los de su inventario con disponible (o que
 * permiten negativo). Sirve a la acción masiva «Trasladar seleccionados» de Inventario TDG.
 */
final class FarmadocBranchTransferProducts
{
    public const SEARCH_LIMIT = 50;

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>> product_id → fila
     */
    public static function transferable(array $rows): array
    {
        $out = [];

        foreach ($rows as $row) {
            $productId = FarmadocVisibleBranches::positiveInt($row['product_id'] ?? null);

            if ($productId === null || isset($out[$productId])) {
                continue;
            }

            if ((float) ($row['available_quantity'] ?? 0) >= 1 || ($row['allow_negative_stock'] ?? false) === true) {
                $out[$productId] = $row;
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<int, string> product_id → etiqueta
     */
    public static function search(array $rows, string $search): array
    {
        $needle = mb_strtolower(trim($search));
        $results = [];

        foreach (self::transferable($rows) as $productId => $row) {
            $haystack = mb_strtolower(implode(' ', array_filter([
                (string) ($row['name'] ?? ''),
                (string) ($row['code'] ?? ''),
                (string) ($row['active_ingredients'] ?? ''),
            ])));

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
            .' · disponible '.FarmadocMeneGrandeInventory::quantity((float) ($row['available_quantity'] ?? 0));
    }

    /**
     * Tope que se puede pedir de un producto (null = sin tope por permitir negativo).
     *
     * @param  array<string, mixed>|null  $row
     */
    public static function maxQuantity(?array $row): ?int
    {
        if ($row === null) {
            return null;
        }

        if (($row['allow_negative_stock'] ?? false) === true) {
            return FarmadocBranchTransferSubmitter::MAX_QUANTITY;
        }

        return max(0, min(FarmadocBranchTransferSubmitter::MAX_QUANTITY, (int) floor((float) ($row['available_quantity'] ?? 0) + 0.0001)));
    }
}
