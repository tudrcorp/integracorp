<?php

declare(strict_types=1);

namespace App\Support\Telemedicine;

use App\Services\Farmadoc\FarmadocBranchesClient;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\Farmadoc\FarmadocVisibleBranches;
use Throwable;

/**
 * Medicamentos del Inventario TDG (Farmadoc) para la consulta de telemedicina, por sucursal.
 *
 * El médico indica primero la sucursal desde la que se entregan los medicamentos y los selectores
 * «Inventario TDC (cubierto)» y «No cubierto» listan los productos de categoría Medicamentos de
 * esa sucursal, también los que están en cero, con su disponible a la vista. Lo que no está se
 * agrega a mano («➕ Agregar») y queda como falla de inventario.
 *
 * Valores: un producto es `fd:{inventario}:{producto}:{NOMBRE}` ({@see TelemedicineMedicationCoverage::farmadocOptionValue()});
 * lo agregado a mano es `manual:NOMBRE` en cubierto y el NOMBRE en no cubierto.
 */
final class TelemedicineFarmadocMedicationPicker
{
    public const SEARCH_LIMIT = 60;

    public const MANUAL_MIN_LENGTH = 3;

    /**
     * Sucursales TDG que Farmadoc deja ver para inventario: id → «Nombre · Ciudad».
     *
     * @return array<int, string>
     */
    public static function branchOptions(): array
    {
        return FarmadocVisibleBranches::options(self::branchList()['branches'], FarmadocVisibleBranches::PURPOSE_INVENTORY);
    }

    /**
     * @return array{id: int, name: string}|null
     */
    public static function branch(mixed $branchId): ?array
    {
        $branch = FarmadocVisibleBranches::find(self::branchList()['branches'], $branchId, FarmadocVisibleBranches::PURPOSE_INVENTORY);

        return $branch === null ? null : ['id' => (int) $branch['id'], 'name' => (string) $branch['name']];
    }

    /**
     * Aviso para el médico cuando Farmadoc no responde (lista de sucursales o inventario).
     */
    public static function notice(mixed $branchId): ?string
    {
        $branches = self::branchList();

        if ($branches['branches'] === [] || self::branchOptions() === []) {
            return 'No se pudo cargar la lista de sucursales del Inventario TDG'.($branches['error'] !== null ? ' ('.$branches['error'].')' : '').'. Puede recetar escribiendo el nombre y eligiendo «➕ Agregar»; quedará como falla de inventario.';
        }

        $branch = self::branch($branchId);

        if ($branch === null) {
            return null;
        }

        $snapshot = self::snapshot($branch['id']);

        if ($snapshot['error'] !== null && $snapshot['rows'] === []) {
            return 'No se pudo cargar el inventario de '.$branch['name'].': '.$snapshot['error'].' Puede recetar escribiendo el nombre y eligiendo «➕ Agregar».';
        }

        if ($snapshot['stale']) {
            return 'Farmadoc no respondió: se muestra la última copia del inventario de '.$branch['name'].'. Las existencias pueden haber cambiado.';
        }

        return null;
    }

    /**
     * Medicamentos de la sucursal: id de inventario → nombre, producto y disponible.
     *
     * @return array<int, array{name: string, product_id: int|null, available: int, ingredients: string|null, code: string|null, price: float|null}>
     */
    public static function items(mixed $branchId, bool $cachedOnly = false): array
    {
        $branchId = FarmadocVisibleBranches::positiveInt($branchId);

        if ($branchId === null) {
            return [];
        }

        return once(static function () use ($branchId, $cachedOnly): array {
            $rows = $cachedOnly
                ? (app(FarmadocMeneGrandeInventoryClient::class)->peek($branchId)['rows'] ?? [])
                : self::snapshot($branchId)['rows'];

            $items = [];

            foreach ($rows as $row) {
                if (! is_array($row) || ! self::isMedication($row['category'] ?? null)) {
                    continue;
                }

                $inventoryId = (int) ($row['inventory_id'] ?? 0);
                $name = TelemedicineMedicationCoverage::normalizeManualName($row['name'] ?? '');

                if ($inventoryId <= 0 || $name === '') {
                    continue;
                }

                $items[$inventoryId] = [
                    'name' => $name,
                    'product_id' => (int) ($row['product_id'] ?? 0) > 0 ? (int) $row['product_id'] : null,
                    'available' => max(0, (int) floor((float) ($row['available_quantity'] ?? 0))),
                    'ingredients' => TelemedicineMedicationPicker::cleanIngredients($row['active_ingredients'] ?? null),
                    'code' => filled($row['code'] ?? null) ? mb_substr(trim((string) $row['code']), 0, 64) : null,
                    // Precio de Farmadoc a TDG en USD: costo + % del cliente del API (con IVA si aplica), como en las entregas directas.
                    'price' => self::price($row['sale_price_with_vat'] ?? null) ?? self::price($row['sale_price'] ?? null),
                ];
            }

            uasort($items, fn (array $left, array $right): int => strnatcmp($left['name'], $right['name']));

            return $items;
        });
    }

    /**
     * Disponible por nombre (mayúsculas); si el nombre se repite, se suma.
     *
     * @return array<string, int>
     */
    public static function stockByName(mixed $branchId, bool $cachedOnly = false): array
    {
        $stock = [];

        foreach (self::items($branchId, $cachedOnly) as $item) {
            $stock[$item['name']] = ($stock[$item['name']] ?? 0) + $item['available'];
        }

        return $stock;
    }

    /**
     * @return array<string, string>
     */
    public static function coveredOptions(mixed $branchId): array
    {
        return self::options($branchId);
    }

    /**
     * @return array<string, string>
     */
    public static function coveredSearch(mixed $branchId, string $search): array
    {
        $results = self::filter($branchId, $search);
        $manual = self::manualCandidate($branchId, $search);

        if ($manual !== null) {
            $results[TelemedicineMedicationCoverage::manualOptionValue($manual)] = TelemedicineMedicationPicker::manualOptionLabel($manual);
        }

        return $results;
    }

    /**
     * @return array<string, string>
     */
    public static function uncoveredOptions(mixed $branchId): array
    {
        return self::options($branchId);
    }

    /**
     * @return array<string, string>
     */
    public static function uncoveredSearch(mixed $branchId, string $search): array
    {
        $results = self::filter($branchId, $search);
        $manual = self::manualCandidate($branchId, $search);

        if ($manual !== null) {
            $results[$manual] = TelemedicineMedicationPicker::manualOptionLabel($manual);
        }

        return $results;
    }

    /**
     * Etiqueta del valor elegido (producto de la sucursal o agregado a mano).
     */
    public static function label(mixed $branchId, mixed $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        $pick = TelemedicineMedicationCoverage::farmadocPickFromValue($value);

        if ($pick !== null) {
            $item = self::items($branchId)[$pick['inventory_id']] ?? null;

            return $item !== null
                ? self::optionLabel($item['name'], $item['available'], $item['ingredients'] ?? null)
                : $pick['name'];
        }

        $name = TelemedicineMedicationCoverage::manualNameFromOption($value) ?? TelemedicineMedicationCoverage::normalizeManualName($value);

        return $name !== '' ? TelemedicineMedicationPicker::manualSelectedLabel($name) : null;
    }

    /**
     * «NOMBRE · PRINCIPIO ACTIVO · Disponible: N». El principio activo solo si el nombre no lo incluye.
     */
    public static function optionLabel(string $name, int $available, ?string $ingredients = null): string
    {
        $text = TelemedicineMedicationPicker::nameWithIngredients($name, $ingredients);

        return $available > 0
            ? $text.' · Disponible: '.$available
            : $text.' · Sin existencia (queda como falla)';
    }

    /**
     * Error si la fila trae un producto que no es de la sucursal elegida. Solo se verifica con
     * el inventario cargado: si Farmadoc no respondió, se acepta lo elegido.
     *
     * @param  array<string, mixed>  $row
     */
    public static function rowBranchError(array $row, mixed $branchId, int $rowNumber): ?string
    {
        $items = self::items($branchId);

        if ($items === []) {
            return null;
        }

        foreach (['operation_inventory_id', 'medicines'] as $field) {
            $pick = TelemedicineMedicationCoverage::farmadocPickFromValue($row[$field] ?? null);

            if ($pick !== null && ! array_key_exists($pick['inventory_id'], $items)) {
                return 'En la fila '.$rowNumber.', «'.$pick['name'].'» no está en el inventario de la sucursal elegida. Vuelva a elegirlo.';
            }
        }

        return null;
    }

    public static function manualCandidate(mixed $branchId, string $search): ?string
    {
        $name = TelemedicineMedicationCoverage::normalizeManualName($search);

        if (mb_strlen($name) < self::MANUAL_MIN_LENGTH) {
            return null;
        }

        return array_key_exists($name, self::stockByName($branchId)) ? null : $name;
    }

    private static function price(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value > 0 ? round((float) $value, 2) : null;
    }

    public static function isMedication(mixed $category): bool
    {
        $normalized = TelemedicineMedicationInventoryOptions::normalizeAlphanumeric((string) $category);

        return str_starts_with($normalized, 'MEDICAMENTO');
    }

    /**
     * @return array<string, string>
     */
    private static function options(mixed $branchId): array
    {
        $options = [];

        foreach (self::items($branchId) as $inventoryId => $item) {
            $options[TelemedicineMedicationCoverage::farmadocOptionValue($inventoryId, $item['product_id'], $item['name'])] = self::optionLabel($item['name'], $item['available'], $item['ingredients'] ?? null);
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private static function filter(mixed $branchId, string $search): array
    {
        $results = [];

        foreach (self::items($branchId) as $inventoryId => $item) {
            if (! TelemedicineMedicationPicker::matchesSearch($search, $item['name'], $item['ingredients'] ?? null, $item['code'] ?? null)) {
                continue;
            }

            $results[TelemedicineMedicationCoverage::farmadocOptionValue($inventoryId, $item['product_id'], $item['name'])] = self::optionLabel($item['name'], $item['available'], $item['ingredients'] ?? null);

            if (count($results) >= self::SEARCH_LIMIT) {
                break;
            }
        }

        return $results;
    }

    /**
     * @return array{branch_id: int|null, branch_name: string|null, generated_at: string|null, fetched_at: string|null, rows: list<array<string, mixed>>, stale: bool, error: string|null}
     */
    private static function snapshot(int $branchId): array
    {
        return once(static function () use ($branchId): array {
            try {
                // Al instante: la copia vigente o la última mientras se refresca en segundo plano.
                return app(FarmadocMeneGrandeInventoryClient::class)->snapshotForDisplay($branchId);
            } catch (Throwable $exception) {
                report($exception);

                return ['branch_id' => $branchId, 'branch_name' => null, 'generated_at' => null, 'fetched_at' => null, 'rows' => [], 'stale' => false, 'error' => 'Farmadoc no respondió.'];
            }
        });
    }

    /**
     * @return array{origin_name: string|null, branches: list<array<string, mixed>>, fetched_at: string|null, stale: bool, error: string|null}
     */
    private static function branchList(): array
    {
        return once(static function (): array {
            try {
                // Al instante: la lista vigente o la última conocida mientras se renueva tras responder.
                return app(FarmadocBranchesClient::class)->listForDisplay();
            } catch (Throwable $exception) {
                report($exception);

                return ['origin_name' => null, 'branches' => [], 'fetched_at' => null, 'stale' => false, 'error' => 'Farmadoc no respondió.'];
            }
        });
    }
}
