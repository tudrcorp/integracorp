<?php

declare(strict_types=1);

namespace App\Support\Telemedicine;

use App\Models\OperationInventory;
use App\Models\TelemedicinePatientMedications;
use Illuminate\Database\Eloquent\Builder;

final class TelemedicineMedicationCoverage
{
    /**
     * Valor del selector «Inventario TDC» cuando el médico agrega a mano un medicamento
     * que no está en la lista: se guarda como cubierto sin inventario (y queda como falla).
     */
    public const MANUAL_OPTION_PREFIX = 'manual:';

    public const MANUAL_NAME_MAX_LENGTH = 255;

    /**
     * Valor de los selectores cuando el médico elige un producto del Inventario TDG (Farmadoc):
     * `fd:{id de inventario}:{id de producto}:{NOMBRE}`. Lleva el nombre para que la receta, la
     * revisión y el cupo no dependan de volver a consultar a Farmadoc; al guardar se verifica
     * contra la sucursal.
     */
    public const FARMADOC_OPTION_PREFIX = 'fd:';

    public static function farmadocOptionValue(int $inventoryId, ?int $productId, string $name): string
    {
        return self::FARMADOC_OPTION_PREFIX.$inventoryId.':'.($productId ?? 0).':'.self::normalizeManualName($name);
    }

    /**
     * @return array{inventory_id: int, product_id: int|null, name: string}|null
     */
    public static function farmadocPickFromValue(mixed $value): ?array
    {
        if (! is_string($value) || ! str_starts_with($value, self::FARMADOC_OPTION_PREFIX)) {
            return null;
        }

        $parts = explode(':', substr($value, strlen(self::FARMADOC_OPTION_PREFIX)), 3);

        if (count($parts) !== 3 || ! ctype_digit($parts[0]) || (int) $parts[0] <= 0 || ! ctype_digit($parts[1])) {
            return null;
        }

        $name = self::normalizeManualName($parts[2]);

        if ($name === '') {
            return null;
        }

        return [
            'inventory_id' => (int) $parts[0],
            'product_id' => (int) $parts[1] > 0 ? (int) $parts[1] : null,
            'name' => $name,
        ];
    }

    /**
     * Nombre escrito a mano: mayúsculas, sin espacios repetidos y con el largo de la columna.
     */
    public static function normalizeManualName(mixed $name): string
    {
        $normalized = mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', (string) $name)));

        return mb_substr($normalized, 0, self::MANUAL_NAME_MAX_LENGTH);
    }

    public static function manualOptionValue(string $name): string
    {
        return self::MANUAL_OPTION_PREFIX.self::normalizeManualName($name);
    }

    /**
     * Nombre del medicamento agregado a mano en el selector de inventario, o null si el
     * valor es un ítem de inventario (o está vacío).
     */
    public static function manualNameFromOption(mixed $value): ?string
    {
        if (! is_string($value) || ! str_starts_with($value, self::MANUAL_OPTION_PREFIX)) {
            return null;
        }

        $name = self::normalizeManualName(substr($value, strlen(self::MANUAL_OPTION_PREFIX)));

        return $name !== '' ? $name : null;
    }

    /**
     * Fila en su forma guardable: el «agregado a mano» del selector de inventario pasa a
     * `covered_medicines` y `operation_inventory_id` queda solo con un id válido.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function canonicalRow(array $row): array
    {
        $coveredPick = self::farmadocPickFromValue($row['operation_inventory_id'] ?? null);

        if ($coveredPick !== null) {
            $row['covered_medicines'] = $coveredPick['name'];
            $row['operation_inventory_id'] = null;
            $row['farmadoc_inventory_id'] = $coveredPick['inventory_id'];
            $row['farmadoc_product_id'] = $coveredPick['product_id'];

            return $row;
        }

        $uncoveredPick = self::farmadocPickFromValue($row['medicines'] ?? null);

        if ($uncoveredPick !== null) {
            $row['medicines'] = $uncoveredPick['name'];
            $row['farmadoc_inventory_id'] = $uncoveredPick['inventory_id'];
            $row['farmadoc_product_id'] = $uncoveredPick['product_id'];
        }

        $manual = self::manualNameFromOption($row['operation_inventory_id'] ?? null);

        if ($manual !== null) {
            if (trim((string) ($row['covered_medicines'] ?? '')) === '') {
                $row['covered_medicines'] = $manual;
            }
            $row['operation_inventory_id'] = null;

            return $row;
        }

        if (array_key_exists('operation_inventory_id', $row) && ! self::rowHasInventory($row)) {
            $row['operation_inventory_id'] = null;
        }

        return $row;
    }

    /**
     * Si hay ítem de inventario, la cobertura proviene del inventario.
     * Sin inventario: respeta `is_covered` (cubierto de gestión Operaciones vs. no cubierto).
     */
    public static function isCovered(TelemedicinePatientMedications $record): bool
    {
        if (self::hasLinkedInventory($record)) {
            if ($record->operationInventory) {
                return (bool) ($record->operationInventory->is_covered ?? false);
            }

            return (bool) ($record->is_covered ?? false);
        }

        return (bool) ($record->is_covered ?? false);
    }

    /**
     * Versión SQL de {@see isCovered()}: misma regla para filtrar en base de datos.
     * Con inventario vinculado manda el inventario (y, si la fila de inventario ya
     * no existe, el `is_covered` del medicamento); sin inventario manda `is_covered`,
     * que es como el médico de un proveedor sin inventario indica que su proveedor lo cubre.
     *
     * @param  Builder<TelemedicinePatientMedications>  $medications
     * @return Builder<TelemedicinePatientMedications>
     */
    public static function whereCovered(Builder $medications): Builder
    {
        return $medications->where(function (Builder $covered): void {
            $covered
                ->where(function (Builder $fromInventory): void {
                    $fromInventory
                        ->whereNotNull('operation_inventory_id')
                        ->whereHas('operationInventory', fn (Builder $inventory): Builder => $inventory->where('is_covered', true));
                })
                ->orWhere(function (Builder $missingInventory): void {
                    $missingInventory
                        ->whereNotNull('operation_inventory_id')
                        ->whereDoesntHave('operationInventory')
                        ->where('is_covered', true);
                })
                ->orWhere(function (Builder $manual): void {
                    $manual
                        ->whereNull('operation_inventory_id')
                        ->where('is_covered', true);
                });
        });
    }

    /**
     * Negación exacta de {@see whereCovered()}: los medicamentos NO CUBIERTOS.
     *
     * @param  Builder<TelemedicinePatientMedications>  $medications
     * @return Builder<TelemedicinePatientMedications>
     */
    public static function whereNotCovered(Builder $medications): Builder
    {
        return $medications->whereNot(fn (Builder $covered): Builder => self::whereCovered($covered));
    }

    public static function hasLinkedInventory(TelemedicinePatientMedications $record): bool
    {
        return filled($record->operation_inventory_id);
    }

    public static function isCoveredWithoutInventory(TelemedicinePatientMedications $record): bool
    {
        return ! self::hasLinkedInventory($record) && (bool) ($record->is_covered ?? false);
    }

    public static function isManualMedication(TelemedicinePatientMedications $record): bool
    {
        return ! self::hasLinkedInventory($record);
    }

    public static function coverageLabel(TelemedicinePatientMedications $record): string
    {
        if (self::isCoveredWithoutInventory($record)) {
            return 'Cubierto (gestión Operaciones)';
        }

        return self::isCovered($record) ? 'Cubierto' : 'No cubierto';
    }

    public static function originLabel(TelemedicinePatientMedications $record): string
    {
        if (self::hasLinkedInventory($record)) {
            return 'Inventario TDC';
        }

        if (self::isCoveredWithoutInventory($record)) {
            return 'Cubierto sin inventario';
        }

        return 'No cubierto';
    }

    /**
     * Etiqueta corta para el PDF que ve el paciente.
     *
     * @param  array<string, mixed>  $row
     */
    public static function pdfCoverageLabelFromRow(array $row, ?bool $inventoryIsCovered = null): string
    {
        if (isset($row['coverage']) && is_string($row['coverage']) && $row['coverage'] !== '') {
            return self::shortPdfCoverageLabel($row['coverage']);
        }

        if (array_key_exists('is_covered', $row)) {
            return filter_var($row['is_covered'], FILTER_VALIDATE_BOOLEAN) ? 'Cubierto' : 'No cubierto';
        }

        if (self::rowHasCoveredWithoutInventory($row)) {
            return 'Cubierto';
        }

        if (self::rowHasUncoveredManual($row) && ! self::rowHasInventory($row)) {
            return 'No cubierto';
        }

        if (self::rowHasInventory($row)) {
            return $inventoryIsCovered === true ? 'Cubierto' : 'No cubierto';
        }

        return 'No cubierto';
    }

    public static function shortPdfCoverageLabel(string $coverage): string
    {
        $normalized = mb_strtolower(trim($coverage));

        if (str_contains($normalized, 'no cubierto')) {
            return 'No cubierto';
        }

        if (str_starts_with($normalized, 'cubierto')) {
            return 'Cubierto';
        }

        return $coverage;
    }

    public static function coverageForPersist(?int $operationInventoryId, bool $coveredWithoutInventory = false): bool
    {
        if ($coveredWithoutInventory) {
            return true;
        }

        if (! filled($operationInventoryId)) {
            return false;
        }

        $inventory = OperationInventory::query()->find($operationInventoryId);

        return (bool) ($inventory?->is_covered ?? false);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function rowHasInventory(array $row): bool
    {
        $value = $row['operation_inventory_id'] ?? null;

        if (is_int($value)) {
            return $value > 0;
        }

        $value = trim((string) $value);

        return $value !== '' && ctype_digit($value) && (int) $value > 0;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function rowHasCoveredWithoutInventory(array $row): bool
    {
        return trim((string) ($row['covered_medicines'] ?? '')) !== ''
            || self::manualNameFromOption($row['operation_inventory_id'] ?? null) !== null
            || self::farmadocPickFromValue($row['operation_inventory_id'] ?? null) !== null;
    }

    /**
     * Fila que consume cupo de medicamentos: inventario TDC o cubierto sin inventario.
     *
     * @param  array<string, mixed>  $row
     */
    public static function rowIsCovered(array $row): bool
    {
        return self::rowHasInventory($row) || self::rowHasCoveredWithoutInventory($row);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function rowHasUncoveredManual(array $row): bool
    {
        return trim((string) ($row['medicines'] ?? '')) !== '';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function exclusiveSourceError(array $row, int $rowNumber): ?string
    {
        $sources = (int) self::rowHasInventory($row)
            + (int) self::rowHasCoveredWithoutInventory($row)
            + (int) self::rowHasUncoveredManual($row);

        if ($sources > 1) {
            return "En la fila {$rowNumber} use solo una fuente: inventario TDC, cubierto (gestión Operaciones) o no cubierto.";
        }

        return null;
    }

    public static function providerInventoryError(int $rowNumber, string $coveredColumnLabel = 'Cubierto por el proveedor'): string
    {
        return "En la fila {$rowNumber} no puede usar el inventario TDC: como médico de un proveedor registre el medicamento en «{$coveredColumnLabel}» o en «No cubierto».";
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function medicineNameFromRow(array $row): string
    {
        $covered = trim((string) ($row['covered_medicines'] ?? ''));
        if ($covered !== '') {
            return $covered;
        }

        $manual = self::manualNameFromOption($row['operation_inventory_id'] ?? null)
            ?? self::farmadocPickFromValue($row['operation_inventory_id'] ?? null)['name'] ?? null;
        if ($manual !== null) {
            return $manual;
        }

        return self::farmadocPickFromValue($row['medicines'] ?? null)['name'] ?? trim((string) ($row['medicines'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{operation_inventory_id: int|null, medicine: string, is_covered: bool, should_deduct_inventory: bool}|null
     */
    public static function persistPayloadFromRow(array $row): ?array
    {
        $row = self::canonicalRow($row);
        $coveredWithoutInventory = self::rowHasCoveredWithoutInventory($row);
        $inventoryId = (! $coveredWithoutInventory && self::rowHasInventory($row))
            ? (int) $row['operation_inventory_id']
            : null;
        $medicine = self::medicineNameFromRow($row);

        if ($medicine === '' && $inventoryId === null) {
            return null;
        }

        if ($medicine === '' && $inventoryId !== null) {
            $medicine = trim((string) (OperationInventory::query()->whereKey($inventoryId)->value('name') ?? ''));
        }

        return [
            'operation_inventory_id' => $inventoryId,
            'medicine' => $medicine,
            'is_covered' => self::coverageForPersist($inventoryId, $coveredWithoutInventory),
            'should_deduct_inventory' => $inventoryId !== null,
        ];
    }

    /**
     * Producto del Inventario TDG (Farmadoc) que eligió el médico en la fila, si eligió uno.
     *
     * @param  array<string, mixed>  $row
     * @return array{farmadoc_inventory_id: int|null, farmadoc_product_id: int|null}
     */
    public static function farmadocIdsFromRow(array $row): array
    {
        $row = self::canonicalRow($row);
        $inventoryId = (int) ($row['farmadoc_inventory_id'] ?? 0);
        $productId = (int) ($row['farmadoc_product_id'] ?? 0);

        return [
            'farmadoc_inventory_id' => $inventoryId > 0 ? $inventoryId : null,
            'farmadoc_product_id' => $inventoryId > 0 && $productId > 0 ? $productId : null,
        ];
    }
}
