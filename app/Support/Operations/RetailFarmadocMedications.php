<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Support\Telemedicine\TelemedicineFarmadocMedicationPicker;
use App\Support\Telemedicine\TelemedicineMedicationCoverage;
use App\Support\Telemedicine\TelemedicineMedicationPicker;

/**
 * Medicamentos del Inventario TDG (Farmadoc) en el registro de servicios RETAIL.
 *
 * El analista elige la sucursal y busca por código de barras, nombre o principio activo; lo que no
 * está en el inventario lo escribe y elige «➕ Agregar». Registrar no descuenta ni reserva existencia:
 * el disponible es referencia y avisa (sin bloquear) si se pide más de lo que hay. El medicamento
 * guarda la sucursal y el producto de Farmadoc para que la orden de servicio siga el mismo camino
 * que una receta de Telemedicina con Inventario TDG.
 *
 * Valores del selector (los mismos de Telemedicina): `fd:{inventario}:{producto}:{NOMBRE}` para un
 * producto de la sucursal y `manual:NOMBRE` para lo escrito a mano. Un nombre suelto (registros
 * anteriores) se acepta como escrito a mano.
 */
final class RetailFarmadocMedications
{
    /**
     * @return array<int, string>
     */
    public static function branchOptions(): array
    {
        return TelemedicineFarmadocMedicationPicker::branchOptions();
    }

    /**
     * La sucursal queda elegida sola cuando hay una sola.
     */
    public static function defaultBranch(): ?int
    {
        $options = self::branchOptions();

        return count($options) === 1 ? (int) array_key_first($options) : null;
    }

    /**
     * @return array{id: int, name: string}|null
     */
    public static function branch(mixed $branchId): ?array
    {
        return TelemedicineFarmadocMedicationPicker::branch($branchId);
    }

    public static function notice(mixed $branchId): ?string
    {
        $notice = TelemedicineFarmadocMedicationPicker::notice($branchId);

        return $notice === null ? null : str_replace(
            ['Puede recetar escribiendo el nombre y eligiendo «➕ Agregar»; quedará como falla de inventario.', 'Puede recetar escribiendo el nombre y eligiendo «➕ Agregar».'],
            'Puede escribir el nombre del medicamento y elegir «➕ Agregar».',
            $notice,
        );
    }

    /**
     * Medicamentos de la sucursal (también los que están en cero).
     *
     * @return array<string, string>
     */
    public static function options(mixed $branchId): array
    {
        $options = [];

        foreach (TelemedicineFarmadocMedicationPicker::items($branchId) as $inventoryId => $item) {
            $options[self::value($inventoryId, $item)] = self::optionLabel($item);
        }

        return $options;
    }

    /**
     * Coincidencias por código de barras, nombre o principio activo, más «➕ Agregar» con lo escrito
     * si no es exactamente un medicamento de la sucursal.
     *
     * @return array<string, string>
     */
    public static function search(mixed $branchId, string $search): array
    {
        $results = [];

        foreach (TelemedicineFarmadocMedicationPicker::items($branchId) as $inventoryId => $item) {
            if (! TelemedicineMedicationPicker::matchesSearch($search, $item['name'], $item['ingredients'] ?? null, $item['code'] ?? null)) {
                continue;
            }

            $results[self::value($inventoryId, $item)] = self::optionLabel($item);

            if (count($results) >= TelemedicineFarmadocMedicationPicker::SEARCH_LIMIT) {
                break;
            }
        }

        // Un código de barras (solo dígitos) no es un nombre: no se ofrece agregarlo a mano.
        $manual = ctype_digit(str_replace(' ', '', trim($search)))
            ? null
            : TelemedicineFarmadocMedicationPicker::manualCandidate($branchId, $search);

        if ($manual !== null) {
            $results[TelemedicineMedicationCoverage::manualOptionValue($manual)] = TelemedicineMedicationPicker::manualOptionLabel($manual);
        }

        return $results;
    }

    public static function label(mixed $branchId, mixed $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        $pick = TelemedicineMedicationCoverage::farmadocPickFromValue($value);

        if ($pick !== null) {
            $item = TelemedicineFarmadocMedicationPicker::items($branchId)[$pick['inventory_id']] ?? null;

            return $item !== null ? self::optionLabel($item) : $pick['name'];
        }

        $name = self::manualName($value);

        return $name !== '' ? $name.' · Escrito a mano' : null;
    }

    /**
     * Nombre del medicamento elegido, para el resumen y la bitácora.
     */
    public static function name(mixed $value): string
    {
        return TelemedicineMedicationCoverage::farmadocPickFromValue($value)['name'] ?? self::manualName($value);
    }

    /**
     * Producto de la sucursal elegido, o null si se escribió a mano.
     *
     * @return array{inventory_id: int, product_id: int|null, name: string}|null
     */
    public static function pick(mixed $value): ?array
    {
        return TelemedicineMedicationCoverage::farmadocPickFromValue($value);
    }

    /**
     * ¿El producto sigue en el inventario de la sucursal? Si Farmadoc no respondió (inventario vacío)
     * se acepta lo elegido: el registro no depende de Farmadoc.
     */
    public static function belongsToBranch(mixed $branchId, int $inventoryId): bool
    {
        $items = TelemedicineFarmadocMedicationPicker::items($branchId);

        return $items === [] || array_key_exists($inventoryId, $items);
    }

    /**
     * Producto de la sucursal tal como está en la copia del inventario, o null (escrito a mano,
     * o Farmadoc no respondió).
     *
     * @return array{name: string, product_id: int|null, available: int, ingredients: string|null, code: string|null, price: float|null}|null
     */
    public static function item(mixed $branchId, mixed $value): ?array
    {
        $pick = self::pick($value);

        return $pick === null ? null : (TelemedicineFarmadocMedicationPicker::items($branchId)[$pick['inventory_id']] ?? null);
    }

    /**
     * Precio de venta de Farmadoc (USD): referencia de solo lectura; si el analista deja el costo en
     * blanco, se cotiza con este.
     */
    public static function referencePrice(mixed $branchId, mixed $value): ?float
    {
        return self::item($branchId, $value)['price'] ?? null;
    }

    /**
     * Avisos (no bloquean) de las filas que piden más de lo disponible en la sucursal.
     *
     * @return list<string>
     */
    public static function stockWarnings(mixed $branchId, mixed $rows): array
    {
        $items = TelemedicineFarmadocMedicationPicker::items($branchId);
        $warnings = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $pick = self::pick(data_get($row, 'name'));
            $quantity = filter_var(data_get($row, 'quantity'), FILTER_VALIDATE_INT);
            $item = $pick !== null ? ($items[$pick['inventory_id']] ?? null) : null;

            if ($item === null || $quantity === false || $quantity <= $item['available']) {
                continue;
            }

            $warnings[] = $item['available'] > 0
                ? '«'.$item['name'].'»: pide '.$quantity.' y hay '.$item['available'].' disponibles.'
                : '«'.$item['name'].'»: sin existencia en la sucursal.';
        }

        return $warnings;
    }

    /**
     * @param  array{name: string, product_id: int|null, available: int, ingredients: string|null, code: string|null, price: float|null}  $item
     */
    private static function value(int $inventoryId, array $item): string
    {
        return TelemedicineMedicationCoverage::farmadocOptionValue($inventoryId, $item['product_id'], $item['name']);
    }

    /**
     * «NOMBRE · PRINCIPIO ACTIVO · Cód. 759… · Disponible: N».
     *
     * @param  array{name: string, product_id: int|null, available: int, ingredients: string|null, code: string|null, price: float|null}  $item
     */
    private static function optionLabel(array $item): string
    {
        $text = TelemedicineMedicationPicker::nameWithIngredients($item['name'], $item['ingredients'] ?? null)
            .(filled($item['code'] ?? null) ? ' · Cód. '.$item['code'] : '');

        return $item['available'] > 0
            ? $text.' · Disponible: '.$item['available']
            : $text.' · Sin existencia';
    }

    private static function manualName(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return TelemedicineMedicationCoverage::manualNameFromOption($value)
            ?? TelemedicineMedicationCoverage::normalizeManualName($value);
    }
}
