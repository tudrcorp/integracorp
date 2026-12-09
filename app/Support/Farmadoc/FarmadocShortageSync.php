<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use App\Jobs\SyncTelemedicineShortageToFarmadocJob;
use App\Models\OperationServiceOrder;
use App\Models\TelemedicineInventoryShortage;
use App\Models\TelemedicinePatientMedications;
use App\Services\Farmadoc\FarmadocStockFailureClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fallas de inventario de IntegraCorp → «Fallas de existencia» de Farmadoc (08/12/2026).
 *
 * - Solo las de una sucursal de Farmadoc (Inventario TDG); las del inventario local quedan «No aplica».
 * - Se envían en cola al confirmar la transacción en que nacen o se revisan: nunca frenan al médico ni
 *   al analista. Cada envío lleva el estado actual de la falla (alta y revisión), así el último gana.
 * - Farmadoc no duplica: la referencia IC-FALLA-{id} es única allá. Si no responde, se reintenta; el
 *   estado, los intentos y el último error quedan en la falla.
 */
final class FarmadocShortageSync
{
    public static function reference(int $shortageId): string
    {
        return 'IC-FALLA-'.$shortageId;
    }

    /**
     * Marca la falla para enviar y la pone en cola al confirmar la transacción actual.
     */
    public static function queue(TelemedicineInventoryShortage $shortage): void
    {
        if (! self::isAvailable() || ! $shortage->exists) {
            return;
        }

        $farmadoc = self::resolveFarmadoc($shortage);
        $id = (int) $shortage->getKey();

        if ($farmadoc === null) {
            if ($shortage->farmadoc_sync_status !== TelemedicineInventoryShortage::SYNC_NOT_APPLICABLE) {
                TelemedicineInventoryShortage::query()->whereKey($id)->update(['farmadoc_sync_status' => TelemedicineInventoryShortage::SYNC_NOT_APPLICABLE]);
            }

            return;
        }

        // Sin eventos: la falla no se vuelve a encolar por su propio estado de envío.
        TelemedicineInventoryShortage::query()->whereKey($id)->update([
            ...$farmadoc,
            'farmadoc_sync_status' => TelemedicineInventoryShortage::SYNC_PENDING,
        ]);

        DB::afterCommit(fn () => SyncTelemedicineShortageToFarmadocJob::dispatch($id));
    }

    /**
     * Envía la falla a Farmadoc con su estado actual. Idempotente.
     *
     * @throws FarmadocException si Farmadoc no respondió o la rechazó (la cola reintenta)
     */
    public static function push(int $shortageId): void
    {
        $shortage = TelemedicineInventoryShortage::query()->find($shortageId);

        if (! $shortage instanceof TelemedicineInventoryShortage || $shortage->farmadoc_sync_status === TelemedicineInventoryShortage::SYNC_NOT_APPLICABLE) {
            return;
        }

        $farmadoc = self::resolveFarmadoc($shortage);

        if ($farmadoc === null) {
            TelemedicineInventoryShortage::query()->whereKey($shortageId)->update(['farmadoc_sync_status' => TelemedicineInventoryShortage::SYNC_NOT_APPLICABLE]);

            return;
        }

        TelemedicineInventoryShortage::query()->whereKey($shortageId)->increment('farmadoc_sync_attempts');

        try {
            $result = app(FarmadocStockFailureClient::class)->send(self::payload($shortage, $farmadoc));
        } catch (FarmadocException $exception) {
            TelemedicineInventoryShortage::query()->whereKey($shortageId)->update([
                'farmadoc_sync_error' => mb_substr($exception->getMessage(), 0, 2000),
            ]);

            throw $exception;
        }

        TelemedicineInventoryShortage::query()->whereKey($shortageId)->update([
            'farmadoc_sync_status' => TelemedicineInventoryShortage::SYNC_DONE,
            'farmadoc_synced_at' => now(),
            'farmadoc_failure_id' => $result['id'],
            'farmadoc_sync_error' => null,
        ]);
    }

    /**
     * Farmadoc la rechazó o se agotaron los reintentos.
     */
    public static function markFailed(int $shortageId, string $message): void
    {
        TelemedicineInventoryShortage::query()
            ->whereKey($shortageId)
            ->where('farmadoc_sync_status', '!=', TelemedicineInventoryShortage::SYNC_DONE)
            ->update([
                'farmadoc_sync_status' => TelemedicineInventoryShortage::SYNC_FAILED,
                'farmadoc_sync_error' => mb_substr($message, 0, 2000),
            ]);
    }

    /**
     * @param  array{farmadoc_branch_id: int, farmadoc_inventory_id: int|null, farmadoc_product_id: int|null}  $farmadoc
     * @return array<string, mixed>
     */
    public static function payload(TelemedicineInventoryShortage $shortage, array $farmadoc): array
    {
        $text = static fn (mixed $value, int $max): ?string => filled($value) ? mb_substr(trim((string) $value), 0, $max) : null;
        $reviewed = $shortage->status === TelemedicineInventoryShortage::STATUS_REVIEWED;

        return [
            'reference' => self::reference((int) $shortage->getKey()),
            'branch_id' => $farmadoc['farmadoc_branch_id'],
            'inventory_id' => $farmadoc['farmadoc_inventory_id'],
            'product_id' => $farmadoc['farmadoc_product_id'],
            'product_name' => $text($shortage->medicine, 255) ?? 'MEDICAMENTO',
            'reason' => in_array($shortage->reason, array_keys(TelemedicineInventoryShortage::reasonOptions()), true) ? $shortage->reason : TelemedicineInventoryShortage::REASON_NOT_IN_INVENTORY,
            'stage' => $shortage->origin === TelemedicineInventoryShortage::ORIGIN_DELIVERY ? TelemedicineInventoryShortage::ORIGIN_DELIVERY : TelemedicineInventoryShortage::ORIGIN_PRESCRIPTION,
            'existence' => $shortage->existence !== null ? max(0, (int) $shortage->existence) : null,
            'requested_quantity' => $shortage->requested_quantity !== null ? max(0, (int) $shortage->requested_quantity) : null,
            'is_covered' => (bool) $shortage->is_covered,
            'case_code' => $text($shortage->case_code, 60),
            'patient_name' => $text($shortage->patient_name, 200),
            'patient_identification' => $text($shortage->patient_identification, 40),
            'doctor_name' => $text($shortage->doctor_name, 200),
            'service_order' => filled($shortage->operation_service_order_id)
                ? $text(OperationServiceOrder::query()->whereKey($shortage->operation_service_order_id)->value('order_number') ?: '#'.$shortage->operation_service_order_id, 60)
                : null,
            'reported_by' => $text($shortage->created_by, 200),
            'occurred_at' => $shortage->created_at?->toIso8601String(),
            'review_status' => $reviewed ? 'REVISADA' : 'PENDIENTE',
            'reviewed_at' => $reviewed ? $shortage->reviewed_at?->toIso8601String() : null,
            'reviewed_by' => $reviewed ? $text($shortage->reviewed_by_name, 200) : null,
            'review_notes' => $reviewed ? $text($shortage->review_notes, 2000) : null,
        ];
    }

    /**
     * Sucursal y producto de Farmadoc: los de la falla o, si no los tiene, los del medicamento recetado.
     *
     * @return array{farmadoc_branch_id: int, farmadoc_inventory_id: int|null, farmadoc_product_id: int|null}|null
     */
    public static function resolveFarmadoc(TelemedicineInventoryShortage $shortage): ?array
    {
        $branchId = (int) ($shortage->farmadoc_branch_id ?? 0);
        $inventoryId = $shortage->farmadoc_inventory_id;
        $productId = $shortage->farmadoc_product_id;

        if ($branchId <= 0 && filled($shortage->telemedicine_patient_medication_id)) {
            $medication = TelemedicinePatientMedications::query()
                ->whereKey($shortage->telemedicine_patient_medication_id)
                ->first(['id', 'farmadoc_branch_id', 'farmadoc_inventory_id', 'farmadoc_product_id']);

            $branchId = (int) ($medication?->farmadoc_branch_id ?? 0);
            $inventoryId ??= $medication?->farmadoc_inventory_id;
            $productId ??= $medication?->farmadoc_product_id;
        }

        if ($branchId <= 0) {
            return null;
        }

        return [
            'farmadoc_branch_id' => $branchId,
            'farmadoc_inventory_id' => filled($inventoryId) ? (int) $inventoryId : null,
            'farmadoc_product_id' => filled($productId) ? (int) $productId : null,
        ];
    }

    public static function isAvailable(): bool
    {
        static $available = null;

        return $available ??= Schema::hasColumn('telemedicine_inventory_shortages', 'farmadoc_sync_status');
    }
}
