<?php

declare(strict_types=1);

namespace App\Support\Telemedicine;

use App\Models\OperationInventory;
use App\Models\TelemedicineCase;
use App\Models\TelemedicineDoctor;
use App\Models\TelemedicineInventoryShortage;
use App\Models\TelemedicinePatient;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * Registra las fallas de inventario de una consulta al guardarla (dentro de su transacción).
 *
 * Es falla:
 * - un medicamento agregado a mano (no está en la lista del inventario);
 * - uno del inventario TDG sin existencia, o con menos existencia que la cantidad indicada.
 *
 * La existencia sale de la sucursal del Inventario TDG (Farmadoc) que eligió el médico; se lee de
 * la última copia guardada, sin llamar a Farmadoc dentro de la transacción. Sin sucursal (médico
 * de proveedor) se compara con el catálogo local y solo se registran los que no existen. Lo que el médico de un proveedor
 * escribe en «Cubierto por …» no es falla: lo cubre su proveedor. Un medicamento repetido
 * en la misma consulta deja una sola falla.
 */
final class TelemedicineInventoryShortageRecorder
{
    private static ?bool $tableExists = null;

    /**
     * @param  array<int, mixed>  $rows  filas del repeater de medicamentos
     * @return list<array{row: int, medicine: string, reason: string, is_covered: bool, operation_inventory_id: int|null, existence: int|null, requested_quantity: int|null}>
     */
    public static function detect(array $rows, ?string $warehouse, bool $providerCoverage, ?int $farmadocBranchId = null): array
    {
        $farmadocItems = $farmadocBranchId !== null ? TelemedicineFarmadocMedicationPicker::items($farmadocBranchId, cachedOnly: true) : [];
        $stock = $farmadocBranchId !== null
            ? TelemedicineFarmadocMedicationPicker::stockByName($farmadocBranchId, cachedOnly: true)
            : TelemedicineMedicationPicker::stockByName($warehouse);
        $shortages = [];

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $row = TelemedicineMedicationCoverage::canonicalRow($row);
            $quantity = TelemedicineMedicationsPdfRows::quantityFromRow($row);
            $shortage = null;

            $farmadocInventoryId = (int) ($row['farmadoc_inventory_id'] ?? 0);

            if ($farmadocBranchId !== null && $farmadocInventoryId > 0) {
                $shortage = self::fromFarmadoc(
                    $farmadocItems[$farmadocInventoryId] ?? null,
                    TelemedicineMedicationCoverage::medicineNameFromRow($row),
                    $quantity,
                    TelemedicineMedicationCoverage::rowHasCoveredWithoutInventory($row),
                );
            } elseif (TelemedicineMedicationCoverage::rowHasInventory($row)) {
                $shortage = self::fromInventory((int) $row['operation_inventory_id'], $quantity, $warehouse);
            } elseif (TelemedicineMedicationCoverage::rowHasCoveredWithoutInventory($row)) {
                if (! $providerCoverage) {
                    $shortage = self::fromName(TelemedicineMedicationCoverage::medicineNameFromRow($row), $quantity, $stock, true);
                }
            } elseif (TelemedicineMedicationCoverage::rowHasUncoveredManual($row)) {
                $shortage = self::fromName(TelemedicineMedicationCoverage::medicineNameFromRow($row), $quantity, $stock, false);
            }

            if ($shortage === null) {
                continue;
            }

            $key = TelemedicineMedicationPicker::nameKey($shortage['medicine']);

            if ($key === '' || isset($shortages[$key])) {
                continue;
            }

            $shortages[$key] = [
                'row' => (int) $index,
                ...$shortage,
                'farmadoc_inventory_id' => (int) ($row['farmadoc_inventory_id'] ?? 0) > 0 ? (int) $row['farmadoc_inventory_id'] : null,
                'farmadoc_product_id' => (int) ($row['farmadoc_product_id'] ?? 0) > 0 ? (int) $row['farmadoc_product_id'] : null,
            ];
        }

        return array_values($shortages);
    }

    /**
     * @param  array<int, mixed>  $rows
     * @param  array<int, int>  $medicationIdsByRow  índice de la fila → id del medicamento guardado
     */
    public static function recordForConsultation(
        int $consultationId,
        ?TelemedicineCase $case,
        ?TelemedicineDoctor $doctor,
        ?TelemedicinePatient $patient,
        array $rows,
        array $medicationIdsByRow = [],
        ?string $patientName = null,
        ?string $patientIdentification = null,
        ?array $farmadocBranch = null,
    ): int {
        if (! self::tableExists()) {
            return 0;
        }

        $providerCoverage = TelemedicineMedicationInventoryOptions::prescriberUsesProviderCoverage($doctor);
        $farmadocBranchId = isset($farmadocBranch['id']) ? (int) $farmadocBranch['id'] : null;
        $warehouse = $farmadocBranchId !== null
            ? self::limit($farmadocBranch['name'] ?? null, 100)
            : TelemedicineMedicationPicker::warehouseFor($case);
        $shortages = self::detect($rows, $warehouse, $providerCoverage, $farmadocBranchId);

        if ($shortages === []) {
            return 0;
        }

        $user = Auth::user();

        foreach ($shortages as $shortage) {
            TelemedicineInventoryShortage::query()->create([
                'medicine' => $shortage['medicine'],
                'reason' => $shortage['reason'],
                'is_covered' => $shortage['is_covered'],
                'operation_inventory_id' => $shortage['operation_inventory_id'],
                'existence' => $shortage['existence'],
                'requested_quantity' => $shortage['requested_quantity'],
                'warehouse' => $warehouse,
                // Sucursal y producto de Farmadoc: con ellos la falla se registra también allá.
                'farmadoc_branch_id' => $farmadocBranchId,
                'farmadoc_inventory_id' => $farmadocBranchId !== null ? ($shortage['farmadoc_inventory_id'] ?? null) : null,
                'farmadoc_product_id' => $farmadocBranchId !== null ? ($shortage['farmadoc_product_id'] ?? null) : null,
                'telemedicine_case_id' => $case?->id,
                'case_code' => $case?->code,
                'telemedicine_patient_id' => $patient?->id ?? $case?->telemedicine_patient_id,
                'patient_name' => self::limit($patientName ?? $patient?->full_name, 255),
                'patient_identification' => self::limit($patientIdentification ?? $patient?->nro_identificacion, 50),
                'telemedicine_doctor_id' => $doctor?->id,
                'doctor_name' => self::limit($doctor?->full_name, 255),
                'telemedicine_consultation_patient_id' => $consultationId,
                'telemedicine_patient_medication_id' => $medicationIdsByRow[$shortage['row']] ?? null,
                'status' => TelemedicineInventoryShortage::STATUS_PENDING,
                'created_by' => self::limit($user?->name, 255),
            ]);
        }

        return count($shortages);
    }

    /**
     * @return array{medicine: string, reason: string, is_covered: bool, operation_inventory_id: int|null, existence: int|null, requested_quantity: int|null}|null
     */
    private static function fromInventory(int $inventoryId, ?int $quantity, ?string $warehouse): ?array
    {
        if ($warehouse === null) {
            return null;
        }

        $inventory = OperationInventory::query()->whereKey($inventoryId)->first(['id', 'name', 'existence', 'is_covered']);

        if ($inventory === null) {
            return null;
        }

        $existence = (int) ($inventory->existence ?? 0);
        $reason = self::stockReason($existence, $quantity);

        if ($reason === null) {
            return null;
        }

        return [
            'medicine' => TelemedicineMedicationCoverage::normalizeManualName($inventory->name),
            'reason' => $reason,
            'is_covered' => (bool) ($inventory->is_covered ?? false),
            'operation_inventory_id' => (int) $inventory->id,
            'existence' => $existence,
            'requested_quantity' => $quantity,
        ];
    }

    /**
     * @param  array<string, int|null>  $stock
     * @return array{medicine: string, reason: string, is_covered: bool, operation_inventory_id: int|null, existence: int|null, requested_quantity: int|null}|null
     */
    private static function fromName(string $name, ?int $quantity, array $stock, bool $covered): ?array
    {
        $medicine = TelemedicineMedicationCoverage::normalizeManualName($name);

        if ($medicine === '') {
            return null;
        }

        $key = TelemedicineMedicationPicker::nameKey($medicine);

        if (! array_key_exists($key, $stock)) {
            $reason = TelemedicineInventoryShortage::REASON_NOT_IN_INVENTORY;
            $existence = null;
        } else {
            $existence = $stock[$key];
            $reason = $existence === null ? null : self::stockReason($existence, $quantity);
        }

        if ($reason === null) {
            return null;
        }

        return [
            'medicine' => $medicine,
            'reason' => $reason,
            'is_covered' => $covered,
            'operation_inventory_id' => null,
            'existence' => $existence,
            'requested_quantity' => $quantity,
        ];
    }

    /**
     * Producto de la sucursal: falla si está en cero o no alcanza. Si ya no está en la copia del
     * inventario (o no hay copia) no se puede afirmar nada y no se registra.
     *
     * @param  array{name: string, product_id: int|null, available: int}|null  $item
     * @return array{medicine: string, reason: string, is_covered: bool, operation_inventory_id: int|null, existence: int|null, requested_quantity: int|null}|null
     */
    private static function fromFarmadoc(?array $item, string $name, ?int $quantity, bool $covered): ?array
    {
        if ($item === null) {
            return null;
        }

        $reason = self::stockReason($item['available'], $quantity);

        if ($reason === null) {
            return null;
        }

        return [
            'medicine' => TelemedicineMedicationCoverage::normalizeManualName($item['name'] !== '' ? $item['name'] : $name),
            'reason' => $reason,
            'is_covered' => $covered,
            'operation_inventory_id' => null,
            'existence' => $item['available'],
            'requested_quantity' => $quantity,
        ];
    }

    private static function stockReason(int $existence, ?int $quantity): ?string
    {
        if ($existence <= 0) {
            return TelemedicineInventoryShortage::REASON_OUT_OF_STOCK;
        }

        if ($quantity !== null && $quantity > $existence) {
            return TelemedicineInventoryShortage::REASON_INSUFFICIENT_STOCK;
        }

        return null;
    }

    private static function tableExists(): bool
    {
        return self::$tableExists ??= Schema::hasTable('telemedicine_inventory_shortages');
    }

    private static function limit(mixed $value, int $length): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
