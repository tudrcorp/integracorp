<?php

declare(strict_types=1);

namespace App\Support\Telemedicine;

use App\Models\OperationInventory;
use App\Models\OperationInventoryPrincipleActive;
use App\Models\TelemedicineCase;
use App\Models\TelemedicineDoctor;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Opciones de los selectores de medicamentos de la consulta («Inventario TDC» y «No cubierto»).
 *
 * - Con almacén TDG (médico TDG y caso de Diagnomóvil o 3 de Febrero) lista todos los
 *   medicamentos del almacén, también los que están en cero, con su existencia a la vista.
 * - Sin almacén (médico de proveedor o caso sin almacén) lista el catálogo único, sin existencia.
 * - Si lo buscado no está, la búsqueda ofrece «➕ Agregar …» como última opción.
 *
 * «Inventario TDC» usa el id del inventario como valor (o `manual:NOMBRE` si se agrega a mano);
 * «No cubierto» usa el nombre, que es lo que se guarda.
 */
final class TelemedicineMedicationPicker
{
    public const SEARCH_LIMIT = 60;

    public const MANUAL_MIN_LENGTH = 3;

    /**
     * Almacén del que salen las opciones, o null si se usa el catálogo único.
     */
    public static function warehouseFor(?TelemedicineCase $case, ?TelemedicineDoctor $doctor = null): ?string
    {
        $doctor ??= $case?->telemedicineDoctor;

        if (! TelemedicineMedicationInventoryOptions::shouldDeductInventory($doctor, $case)) {
            return null;
        }

        return TelemedicineMedicationInventoryOptions::warehouseNameForBelongsTo($case?->belongs_to);
    }

    /**
     * Medicamentos disponibles para elegir, con su existencia (null en el catálogo único).
     *
     * @return array<int, array{name: string, existence: int|null, ingredients?: string|null}>
     */
    public static function items(?string $warehouse): array
    {
        return once(static function () use ($warehouse): array {
            if ($warehouse === null) {
                return collect(TelemedicineMedicationInventoryOptions::uniqueMedicationCatalogOptions())
                    ->map(fn (string $name): array => ['name' => self::cleanName($name), 'existence' => null])
                    ->filter(fn (array $item): bool => $item['name'] !== '')
                    ->all();
            }

            /** @var Collection<int, OperationInventory> $rows */
            $rows = TelemedicineMedicationInventoryOptions::medicamentoInventoriesQuery()
                ->where(function ($query) use ($warehouse): void {
                    TelemedicineMedicationInventoryOptions::constrainInventoryToWarehouse($query, $warehouse);
                })
                ->orderBy('name')
                ->get(['id', 'name', 'existence', 'operation_inventory_principle_active_id']);

            $principles = OperationInventoryPrincipleActive::query()
                ->whereIn('id', $rows->pluck('operation_inventory_principle_active_id')->filter()->unique()->values())
                ->pluck('name', 'id');

            return $rows
                ->mapWithKeys(fn (OperationInventory $inventory): array => [
                    (int) $inventory->id => [
                        'name' => self::cleanName($inventory->name),
                        'existence' => (int) ($inventory->existence ?? 0),
                        'ingredients' => self::cleanIngredients($principles[$inventory->operation_inventory_principle_active_id] ?? null),
                    ],
                ])
                ->filter(fn (array $item): bool => $item['name'] !== '')
                ->all();
        });
    }

    /**
     * Existencia por nombre (mayúsculas). En el catálogo único la existencia es null.
     * Si el mismo nombre está repetido en el almacén se suman las existencias.
     *
     * @return array<string, int|null>
     */
    public static function stockByName(?string $warehouse): array
    {
        $stock = [];

        foreach (self::items($warehouse) as $item) {
            $key = self::nameKey($item['name']);

            if ($item['existence'] === null) {
                $stock[$key] ??= null;

                continue;
            }

            $stock[$key] = ($stock[$key] ?? 0) + max(0, $item['existence']);
        }

        return $stock;
    }

    /**
     * Opciones del selector «Inventario TDC»: id del inventario → etiqueta con existencia.
     *
     * @return array<int|string, string>
     */
    public static function coveredOptions(?string $warehouse): array
    {
        $options = [];

        foreach (self::items($warehouse) as $id => $item) {
            $options[$id] = self::label($item['name'], $item['existence'], $item['ingredients'] ?? null);
        }

        return $options;
    }

    /**
     * @return array<int|string, string>
     */
    public static function coveredSearch(?string $warehouse, string $search): array
    {
        $results = self::filter(self::coveredOptions($warehouse), self::items($warehouse), $search);
        $manual = self::manualCandidate($warehouse, $search);

        if ($manual !== null) {
            $results[TelemedicineMedicationCoverage::manualOptionValue($manual)] = self::manualOptionLabel($manual);
        }

        return $results;
    }

    public static function coveredLabel(?string $warehouse, mixed $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        $manual = TelemedicineMedicationCoverage::manualNameFromOption($value);

        if ($manual !== null) {
            return self::manualSelectedLabel($manual);
        }

        $item = self::items($warehouse)[(int) $value] ?? null;

        if ($item !== null) {
            return self::label($item['name'], $item['existence'], $item['ingredients'] ?? null);
        }

        $name = OperationInventory::query()->whereKey((int) $value)->value('name');

        return filled($name) ? self::cleanName((string) $name) : null;
    }

    /**
     * Opciones del selector «No cubierto»: nombre → etiqueta con existencia (sin repetir nombres).
     *
     * @return array<string, string>
     */
    public static function uncoveredOptions(?string $warehouse): array
    {
        $options = [];
        $ingredients = self::ingredientsByName($warehouse);

        foreach (self::uncoveredItems($warehouse) as $name => $existence) {
            $options[$name] = self::label($name, $existence, $ingredients[$name] ?? null);
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    public static function uncoveredSearch(?string $warehouse, string $search): array
    {
        $items = [];
        $ingredients = self::ingredientsByName($warehouse);

        foreach (self::uncoveredItems($warehouse) as $name => $existence) {
            $items[$name] = ['name' => $name, 'existence' => $existence, 'ingredients' => $ingredients[$name] ?? null];
        }

        $results = self::filter(self::uncoveredOptions($warehouse), $items, $search);
        $manual = self::manualCandidate($warehouse, $search);

        if ($manual !== null) {
            $results[$manual] = self::manualOptionLabel($manual);
        }

        return $results;
    }

    public static function uncoveredLabel(?string $warehouse, mixed $value): ?string
    {
        $name = TelemedicineMedicationCoverage::normalizeManualName($value);

        if ($name === '') {
            return null;
        }

        $stock = self::stockByName($warehouse);
        $key = self::nameKey($name);

        if (! array_key_exists($key, $stock)) {
            return self::manualSelectedLabel($name);
        }

        return self::label($name, $stock[$key], self::ingredientsByName($warehouse)[$key] ?? null);
    }

    /**
     * «NOMBRE · PRINCIPIO ACTIVO · Existencia: N». El principio activo solo si el nombre no lo incluye.
     */
    public static function label(string $name, ?int $existence, ?string $ingredients = null): string
    {
        $text = self::nameWithIngredients($name, $ingredients);

        if ($existence === null) {
            return $text;
        }

        return $existence > 0
            ? $text.' · Existencia: '.$existence
            : $text.' · Sin existencia (queda como falla)';
    }

    public static function nameWithIngredients(string $name, ?string $ingredients): string
    {
        $ingredients = self::cleanIngredients($ingredients);

        // Si el nombre ya lo dice («ACETAMINOFEN 500MG» / «ACETAMINOFEN») no se repite.
        return $ingredients !== null && ! str_contains(self::searchKey($name), self::searchKey($ingredients))
            ? $name.' · '.$ingredients
            : $name;
    }

    /**
     * Texto comparable para buscar: mayúsculas y sin tildes («acetaminofén» = «ACETAMINOFEN»).
     */
    public static function searchKey(mixed $text): string
    {
        return mb_strtoupper(Str::ascii(trim((string) preg_replace('/\s+/u', ' ', (string) $text))));
    }

    /**
     * ¿Cada palabra buscada aparece en el nombre o en el principio activo? Con código (el de barras
     * de Farmadoc), también coincide si lo escrito, sin espacios y de 3 caracteres o más, es parte de él.
     */
    public static function matchesSearch(string $search, string $name, ?string $ingredients = null, ?string $code = null): bool
    {
        $needles = array_values(array_filter(explode(' ', self::searchKey($search))));

        if ($needles === []) {
            return true;
        }

        $compact = implode('', $needles);

        if ($code !== null && mb_strlen($compact) >= 3 && str_contains(str_replace(' ', '', self::searchKey($code)), $compact)) {
            return true;
        }

        $haystack = self::searchKey($name.' '.($ingredients ?? ''));

        foreach ($needles as $needle) {
            if (! str_contains($haystack, $needle)) {
                return false;
            }
        }

        return true;
    }

    public static function cleanIngredients(mixed $ingredients): ?string
    {
        $text = mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) $ingredients)));

        return $text !== '' ? mb_substr($text, 0, 200) : null;
    }

    public static function manualOptionLabel(string $name): string
    {
        return '➕ Agregar «'.$name.'» (no está en el inventario)';
    }

    public static function manualSelectedLabel(string $name): string
    {
        return $name.' · Agregado a mano (queda como falla)';
    }

    public static function nameKey(string $name): string
    {
        return TelemedicineMedicationCoverage::normalizeManualName($name);
    }

    /**
     * Nombre que se ofrece para agregar a mano, o null si lo buscado es muy corto o ya
     * está en la lista con ese mismo nombre.
     */
    public static function manualCandidate(?string $warehouse, string $search): ?string
    {
        $name = TelemedicineMedicationCoverage::normalizeManualName($search);

        if (mb_strlen($name) < self::MANUAL_MIN_LENGTH) {
            return null;
        }

        return array_key_exists(self::nameKey($name), self::stockByName($warehouse)) ? null : $name;
    }

    /**
     * @return array<string, int|null>
     */
    private static function uncoveredItems(?string $warehouse): array
    {
        $items = [];

        foreach (self::stockByName($warehouse) as $key => $existence) {
            $items[$key] = $existence;
        }

        ksort($items, SORT_NATURAL);

        return $items;
    }

    /**
     * @param  array<int|string, string>  $options
     * @param  array<int|string, array{name: string, existence: int|null, ingredients?: string|null}>  $items
     * @return array<int|string, string>
     */
    private static function filter(array $options, array $items, string $search): array
    {
        $results = [];

        foreach ($options as $value => $label) {
            $name = (string) ($items[$value]['name'] ?? $label);

            if (! self::matchesSearch($search, $name, $items[$value]['ingredients'] ?? null)) {
                continue;
            }

            $results[$value] = $label;

            if (count($results) >= self::SEARCH_LIMIT) {
                break;
            }
        }

        return $results;
    }

    /**
     * Principio activo por nombre de medicamento (el primero que aparezca si el nombre se repite).
     *
     * @return array<string, string>
     */
    private static function ingredientsByName(?string $warehouse): array
    {
        $map = [];

        foreach (self::items($warehouse) as $item) {
            $ingredients = $item['ingredients'] ?? null;

            if ($ingredients !== null) {
                $map[self::nameKey($item['name'])] ??= $ingredients;
            }
        }

        return $map;
    }

    private static function cleanName(mixed $name): string
    {
        return TelemedicineMedicationCoverage::normalizeManualName($name);
    }
}
