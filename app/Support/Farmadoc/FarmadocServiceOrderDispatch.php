<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use App\Jobs\ApplyFarmadocBranchDispatchJob;
use App\Models\FarmadocBranchDispatch;
use App\Models\ObservationCase;
use App\Models\OperationCoordinationService;
use App\Models\OperationQuoteGenerator;
use App\Models\OperationServiceOrder;
use App\Models\OperationServiceOrderItem;
use App\Models\TelemedicineInventoryShortage;
use App\Models\TelemedicinePatientMedications;
use App\Services\Farmadoc\FarmadocBranchDispatchClient;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\Operations\CoordinationServiceQuoteManager;
use App\Support\Telemedicine\TelemedicineMedicationCoverage;
use App\Support\Telemedicine\TelemedicinePatientDisplayName;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Descuento en el Inventario TDG (Farmadoc) de los medicamentos entregados en una orden de servicio.
 *
 * Reglas de negocio (08/12/2026):
 * - Se descuenta al finalizar la orden con el comprobante de entrega, nunca al recetar.
 * - Solo las órdenes de TU DOCTOR EN CASA, C.A.: si se compró a otro proveedor, la sucursal no se toca.
 * - El cierre nunca se bloquea: el paciente recibe su medicamento. El descuento se crea dentro de la
 *   transacción del cierre y se envía en cola después de confirmarla; si Farmadoc no responde queda
 *   pendiente y se reintenta. La referencia (una por orden y sucursal) evita descontar dos veces.
 * - Farmadoc descuenta lo disponible e informa lo que faltó; lo que faltó queda en «Fallas de
 *   inventario» con origen «Al entregar».
 */
final class FarmadocServiceOrderDispatch
{
    public const DISPATCH_SOURCE = 'FARMADOC';

    /**
     * Medicamentos de la orden que salen del Inventario TDG y aún no se enviaron a descontar.
     *
     * @return Collection<int, array{medication: TelemedicinePatientMedications, quantity: int}>
     */
    public static function pendingLines(OperationServiceOrder $order, bool $lock = false): Collection
    {
        if (mb_strtoupper(trim((string) $order->service_type)) !== 'MEDICAMENTOS' || ! self::isAvailable()) {
            return collect();
        }

        // Solo lo que entrega TU DOCTOR EN CASA sale del Inventario TDG; lo comprado a otro proveedor no.
        $ownSupplierId = FarmadocDeliveryTrace::ownSupplierId();

        if ($ownSupplierId === null || (int) $order->supplier_id !== $ownSupplierId) {
            return collect();
        }

        $items = OperationServiceOrderItem::query()
            ->where('operation_service_order_id', $order->getKey())
            ->whereNotNull('telemedicine_patient_medication_id')
            ->get(['id', 'telemedicine_patient_medication_id', 'quantity']);

        if ($items->isEmpty()) {
            return collect();
        }

        $medications = TelemedicinePatientMedications::query()
            ->whereIn('id', $items->pluck('telemedicine_patient_medication_id')->map(fn (mixed $id): int => (int) $id)->all())
            ->whereNotNull('farmadoc_branch_id')
            ->whereNotNull('farmadoc_inventory_id')
            ->whereNull('inventory_dispatched_at')
            ->where(fn ($query) => $query->whereNull('inventory_dispatch_source')->orWhere('inventory_dispatch_source', '!=', self::DISPATCH_SOURCE))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->orderBy('id')
            ->get();

        return $medications->map(fn (TelemedicinePatientMedications $medication): array => [
            'medication' => $medication,
            // La del medicamento (recetada o la facturada); la línea de la orden guarda 1 por defecto.
            'quantity' => max(1, (int) ($medication->quantity ?: ($items->firstWhere('telemedicine_patient_medication_id', $medication->getKey())?->quantity ?? 1))),
        ])->values();
    }

    /**
     * «NOMBRE × 2 (SUCURSAL)» para el aviso del cierre.
     */
    public static function pendingSummary(OperationServiceOrder $order): string
    {
        return self::pendingLines($order)
            ->map(fn (array $line): string => trim((string) $line['medication']->medicine).' × '.$line['quantity'].' ('.($line['medication']->farmadoc_branch_name ?: 'sucursal '.$line['medication']->farmadoc_branch_id).')')
            ->implode('; ');
    }

    /**
     * Crea los descuentos de la orden (uno por sucursal) y los envía en cola al confirmar el cierre.
     * Debe llamarse dentro de la transacción de la finalización.
     *
     * @return list<string> líneas para la bitácora
     */
    public static function queue(OperationServiceOrder $order, string $userName): array
    {
        $lines = self::pendingLines($order, lock: true);

        if ($lines->isEmpty()) {
            return [];
        }

        $summary = [];
        $dispatchIds = [];

        foreach ($lines->groupBy(fn (array $line): int => (int) $line['medication']->farmadoc_branch_id) as $branchId => $branchLines) {
            $first = $branchLines->first()['medication'];
            $reference = self::reference($order, (int) $branchId);

            $dispatch = FarmadocBranchDispatch::query()->firstOrCreate(
                ['reference' => $reference],
                [
                    'origin' => FarmadocBranchDispatch::ORIGIN_ORDER,
                    'operation_service_order_id' => $order->getKey(),
                    'operation_coordination_service_id' => $order->operation_coordination_service_id,
                    'farmadoc_branch_id' => (int) $branchId,
                    'farmadoc_branch_name' => $first->farmadoc_branch_name,
                    'status' => FarmadocBranchDispatch::STATUS_PENDING,
                    'lines' => $branchLines->map(fn (array $line): array => [
                        'medication_id' => (int) $line['medication']->getKey(),
                        'inventory_id' => (int) $line['medication']->farmadoc_inventory_id,
                        'product_id' => filled($line['medication']->farmadoc_product_id) ? (int) $line['medication']->farmadoc_product_id : null,
                        'name' => trim((string) $line['medication']->medicine),
                        'quantity' => (int) $line['quantity'],
                    ])->values()->all(),
                    'requested_by' => $userName,
                ],
            );

            foreach ($branchLines as $line) {
                $line['medication']->forceFill([
                    'inventory_dispatch_source' => self::DISPATCH_SOURCE,
                    'inventory_dispatch_order_id' => $order->getKey(),
                ])->save();

                $summary[] = trim((string) $line['medication']->medicine).' × '.$line['quantity'].' — Inventario TDG '.($first->farmadoc_branch_name ?: '#'.$branchId).' (se descuenta en Farmadoc)';
            }

            $dispatchIds[] = (int) $dispatch->getKey();
        }

        DB::afterCommit(function () use ($dispatchIds): void {
            foreach ($dispatchIds as $dispatchId) {
                ApplyFarmadocBranchDispatchJob::dispatch($dispatchId);
            }
        });

        return $summary;
    }

    public static function reference(OperationServiceOrder $order, int $branchId): string
    {
        return 'IC-OS'.$order->getKey().'-B'.$branchId;
    }

    /**
     * Envía el descuento a Farmadoc y registra el resultado. Idempotente: si ya se aplicó, no hace nada.
     * La llamada a Farmadoc va fuera de la transacción; el resultado se guarda dentro de una.
     *
     * @throws FarmadocException si Farmadoc no respondió o rechazó el descuento (la cola reintenta)
     */
    public static function apply(int $dispatchId): void
    {
        $dispatch = FarmadocBranchDispatch::query()->find($dispatchId);

        if (! $dispatch instanceof FarmadocBranchDispatch || $dispatch->isApplied()) {
            return;
        }

        $dispatch->forceFill(['attempts' => (int) $dispatch->attempts + 1])->save();
        $order = filled($dispatch->operation_service_order_id)
            ? OperationServiceOrder::query()->with('operationCoordinationService.telemedicineCase')->find($dispatch->operation_service_order_id)
            : null;
        // La gestión directa del médico no tiene orden: la coordinación viene del propio descuento.
        $coordination = $order?->operationCoordinationService
            ?? OperationCoordinationService::query()->with('telemedicineCase')->find($dispatch->operation_coordination_service_id);

        try {
            $response = app(FarmadocBranchDispatchClient::class)->dispatch([
                'reference' => $dispatch->reference,
                'branch_id' => (int) $dispatch->farmadoc_branch_id,
                'requested_by' => mb_substr((string) ($dispatch->requested_by ?: 'IntegraCorp'), 0, 200),
                'context' => [
                    'case_code' => $coordination?->telemedicineCase?->code ? (string) $coordination->telemedicineCase->code : null,
                    'patient_name' => $coordination instanceof OperationCoordinationService ? mb_substr((string) TelemedicinePatientDisplayName::forCoordination($coordination), 0, 200) : null,
                    'patient_identification' => filled($coordination?->ci_patient) ? mb_substr((string) $coordination->ci_patient, 0, 40) : null,
                    'service_order' => filled($order?->order_number)
                        ? (string) $order->order_number
                        : ($dispatch->origin === FarmadocBranchDispatch::ORIGIN_DIRECT ? 'GESTION DIRECTA DEL MEDICO' : null),
                    // Farmadoc lo muestra en el movimiento de inventario junto con la orden.
                    'quote_number' => self::quoteNumber($order),
                ],
                'lines' => array_map(fn (array $line): array => [
                    'inventory_id' => (int) $line['inventory_id'],
                    'product_id' => $line['product_id'] ?? null,
                    'quantity' => (int) $line['quantity'],
                    'line_reference' => (string) $line['medication_id'],
                ], (array) $dispatch->lines),
            ]);
        } catch (FarmadocException $exception) {
            $dispatch->forceFill(['last_error' => mb_substr($exception->getMessage(), 0, 2000)])->save();

            throw $exception;
        }

        DB::transaction(function () use ($dispatch, $response, $order, $coordination): void {
            $locked = FarmadocBranchDispatch::query()->whereKey($dispatch->getKey())->lockForUpdate()->first();

            if (! $locked instanceof FarmadocBranchDispatch || $locked->isApplied()) {
                return;
            }

            $byMedication = collect($response['lines'])->keyBy(fn (array $line): string => (string) ($line['line_reference'] ?? ''));
            $medicationIds = array_map(fn (array $line): int => (int) $line['medication_id'], (array) $locked->lines);
            $medications = TelemedicinePatientMedications::query()->with('telemedicineDoctor:id,full_name')->whereIn('id', $medicationIds)->get()->keyBy('id');
            $bitacora = [];

            foreach ((array) $locked->lines as $line) {
                $result = $byMedication->get((string) $line['medication_id'], []);
                $dispatched = (float) ($result['dispatched'] ?? 0);
                $shortfall = (float) ($result['shortfall'] ?? $line['quantity']);
                $medication = $medications->get((int) $line['medication_id']);

                if ($medication instanceof TelemedicinePatientMedications) {
                    $medication->forceFill([
                        'inventory_dispatched_at' => now(),
                        'inventory_dispatch_source' => self::DISPATCH_SOURCE,
                        'inventory_dispatch_order_id' => $locked->operation_service_order_id,
                    ])->save();
                }

                if ($shortfall > 0.0001) {
                    self::recordShortage($locked, $line, $result, $medication, $order, $coordination);
                }

                $bitacora[] = $line['name'].': '.self::quantity($dispatched).' de '.self::quantity((float) $line['quantity']).' descontado'
                    .($shortfall > 0.0001 ? '; faltaron '.self::quantity($shortfall).' (registrado en Fallas de inventario)' : '');
            }

            $locked->forceFill([
                'status' => FarmadocBranchDispatch::STATUS_APPLIED,
                'result' => $response['lines'],
                'applied_at' => now(),
                'last_error' => null,
            ])->save();

            self::appendLog(
                $coordination,
                'Descuento en el Inventario TDG ('.($locked->farmadoc_branch_name ?: 'sucursal '.$locked->farmadoc_branch_id).') '
                    .self::sourceLabel($locked, $order).': '.implode('; ', $bitacora).'.',
            );
        });

        // La existencia de la sucursal cambió: Inventario TDG la muestra sin esperar a que venza la copia.
        app(FarmadocMeneGrandeInventoryClient::class)->invalidate((int) $dispatch->farmadoc_branch_id);
    }

    public const RETRY_QUEUED = 'queued';

    public const RETRY_ALREADY_APPLIED = 'applied';

    public const RETRY_ALREADY_QUEUED = 'recent';

    public const RETRY_MISSING = 'missing';

    /** Un descuento en cola no se vuelve a encolar antes de este tiempo (evita clics repetidos). */
    public const RETRY_COOLDOWN_MINUTES = 10;

    /**
     * Reintento manual desde Operaciones. Nunca descuenta dos veces: Farmadoc ignora la referencia repetida.
     */
    public static function retry(int $dispatchId, string $actorName): string
    {
        $result = DB::transaction(function () use ($dispatchId, $actorName): string {
            $dispatch = FarmadocBranchDispatch::query()->lockForUpdate()->find($dispatchId);

            if (! $dispatch instanceof FarmadocBranchDispatch) {
                return self::RETRY_MISSING;
            }

            if ($dispatch->isApplied()) {
                return self::RETRY_ALREADY_APPLIED;
            }

            if (! self::canRetry($dispatch)) {
                return self::RETRY_ALREADY_QUEUED;
            }

            $dispatch->forceFill(['status' => FarmadocBranchDispatch::STATUS_PENDING, 'updated_at' => now()])->save();

            self::appendLog(
                OperationCoordinationService::query()->find($dispatch->operation_coordination_service_id),
                'Reintento del descuento en el Inventario TDG '.$dispatch->reference.' ('.($dispatch->farmadoc_branch_name ?: 'sucursal '.$dispatch->farmadoc_branch_id).') solicitado por '.$actorName.'.',
            );

            return self::RETRY_QUEUED;
        });

        if ($result === self::RETRY_QUEUED) {
            ApplyFarmadocBranchDispatchJob::dispatch($dispatchId);
        }

        return $result;
    }

    /**
     * Fallido, o en cola desde hace más del tiempo de espera (el envío pudo quedar trabado).
     */
    public static function canRetry(FarmadocBranchDispatch $dispatch): bool
    {
        return match ($dispatch->status) {
            FarmadocBranchDispatch::STATUS_FAILED => true,
            FarmadocBranchDispatch::STATUS_PENDING => $dispatch->updated_at === null || $dispatch->updated_at->lte(now()->subMinutes(self::RETRY_COOLDOWN_MINUTES)),
            default => false,
        };
    }

    /**
     * Farmadoc rechazó el descuento o se agotaron los reintentos: queda FALLIDO y en la bitácora.
     */
    public static function markFailed(int $dispatchId, string $message): void
    {
        $dispatch = FarmadocBranchDispatch::query()->find($dispatchId);

        if (! $dispatch instanceof FarmadocBranchDispatch || $dispatch->isApplied()) {
            return;
        }

        $dispatch->forceFill([
            'status' => FarmadocBranchDispatch::STATUS_FAILED,
            'last_error' => mb_substr($message, 0, 2000),
        ])->save();

        self::appendLog(
            OperationCoordinationService::query()->find($dispatch->operation_coordination_service_id),
            'No se pudo descontar en el Inventario TDG ('.($dispatch->farmadoc_branch_name ?: 'sucursal '.$dispatch->farmadoc_branch_id).') lo entregado '
                .self::sourceLabel($dispatch, null).': '.$message.' Queda pendiente: soporte puede reintentarlo con «php artisan farmadoc:retry-dispatches».',
        );
    }

    /**
     * @param  array{medication_id: int, inventory_id: int, product_id: int|null, name: string, quantity: int}  $line
     * @param  array<string, mixed>  $result
     */
    private static function recordShortage(FarmadocBranchDispatch $dispatch, array $line, array $result, ?TelemedicinePatientMedications $medication, ?OperationServiceOrder $order, ?OperationCoordinationService $coordination): void
    {
        if (! Schema::hasTable('telemedicine_inventory_shortages')) {
            return;
        }

        $reason = match ((string) ($result['status'] ?? '')) {
            'parcial' => TelemedicineInventoryShortage::REASON_INSUFFICIENT_STOCK,
            'sin_existencia' => TelemedicineInventoryShortage::REASON_OUT_OF_STOCK,
            default => TelemedicineInventoryShortage::REASON_NOT_IN_INVENTORY,
        };

        TelemedicineInventoryShortage::query()->create([
            'medicine' => TelemedicineMedicationCoverage::normalizeManualName($line['name']),
            'reason' => $reason,
            'origin' => TelemedicineInventoryShortage::ORIGIN_DELIVERY,
            'is_covered' => (bool) ($medication?->is_covered ?? false),
            'existence' => isset($result['available_before']) && is_numeric($result['available_before']) ? (int) floor((float) $result['available_before']) : null,
            'requested_quantity' => (int) $line['quantity'],
            'warehouse' => mb_substr((string) ($dispatch->farmadoc_branch_name ?: 'Sucursal '.$dispatch->farmadoc_branch_id), 0, 100),
            'farmadoc_branch_id' => (int) $dispatch->farmadoc_branch_id,
            'farmadoc_inventory_id' => (int) $line['inventory_id'] > 0 ? (int) $line['inventory_id'] : null,
            'farmadoc_product_id' => filled($line['product_id'] ?? null) ? (int) $line['product_id'] : null,
            'telemedicine_case_id' => $medication?->telemedicine_case_id ?? $coordination?->telemedicine_case_id,
            'case_code' => $coordination?->telemedicineCase?->code,
            'telemedicine_patient_id' => $medication?->telemedicine_patient_id ?? $coordination?->telemedicine_patient_id,
            'patient_name' => $coordination instanceof OperationCoordinationService ? mb_substr((string) TelemedicinePatientDisplayName::forCoordination($coordination), 0, 255) : null,
            'patient_identification' => filled($coordination?->ci_patient) ? mb_substr((string) $coordination->ci_patient, 0, 50) : null,
            'telemedicine_doctor_id' => $medication?->telemedicine_doctor_id,
            'doctor_name' => $medication?->telemedicineDoctor?->full_name,
            'telemedicine_consultation_patient_id' => $medication?->telemedicine_consultation_patient_id,
            'telemedicine_patient_medication_id' => $medication?->getKey(),
            'operation_service_order_id' => $order?->getKey() ?? $dispatch->operation_service_order_id,
            'status' => TelemedicineInventoryShortage::STATUS_PENDING,
            'created_by' => mb_substr((string) ($dispatch->requested_by ?: 'IntegraCorp'), 0, 255),
        ]);
    }

    private static function appendLog(?OperationCoordinationService $coordination, string $description): void
    {
        if (! $coordination instanceof OperationCoordinationService) {
            return;
        }

        // Se relee: la coordinación pudo cambiar mientras se esperaba a Farmadoc.
        $previous = trim((string) OperationCoordinationService::query()->whereKey($coordination->getKey())->value('observations'));
        OperationCoordinationService::query()->whereKey($coordination->getKey())->update([
            'observations' => $previous !== '' ? $previous."\n\n".$description : $description,
        ]);

        if (filled($coordination->telemedicine_case_id)) {
            ObservationCase::query()->create([
                'telemedicine_case_id' => $coordination->telemedicine_case_id,
                'description' => $description,
                'created_by' => 'SISTEMA',
            ]);
        }
    }

    /**
     * Cotización de la que nació la orden (COT-000489); null si la orden no vino de una cotización.
     */
    private static function quoteNumber(?OperationServiceOrder $order): ?string
    {
        if (! $order instanceof OperationServiceOrder) {
            return null;
        }

        $quoteId = OperationQuoteGenerator::query()
            ->where('operation_service_order_id', $order->getKey())
            ->latest('id')
            ->value('id');

        return $quoteId !== null ? CoordinationServiceQuoteManager::formatCoordinationQuoteNumber((int) $quoteId) : null;
    }

    /**
     * «de la orden ORD-123» o «en la gestión directa del médico».
     */
    private static function sourceLabel(FarmadocBranchDispatch $dispatch, ?OperationServiceOrder $order): string
    {
        if ($dispatch->origin === FarmadocBranchDispatch::ORIGIN_DIRECT) {
            return 'de la gestión directa del médico en la consulta';
        }

        return 'de la orden '.($order?->order_number ?: '#'.$dispatch->operation_service_order_id);
    }

    private static function quantity(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, ',', '.'), '0'), ',');
    }

    private static function isAvailable(): bool
    {
        static $available = null;

        return $available ??= Schema::hasTable('farmadoc_branch_dispatches') && Schema::hasColumn('telemedicine_patient_medications', 'farmadoc_inventory_id');
    }
}
