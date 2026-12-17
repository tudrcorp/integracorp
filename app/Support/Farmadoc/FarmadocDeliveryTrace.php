<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use App\Http\Controllers\OperationServiceOrderController;
use App\Jobs\GenerateDeliveryQuotePdfJob;
use App\Models\OperationCoordinationService;
use App\Models\OperationMedicationInvoice;
use App\Models\OperationQuoteGenerator;
use App\Models\OperationServiceOrder;
use App\Models\Supplier;
use App\Models\TelemedicinePatientMedications;
use App\Models\User;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\BcvOfficialRate;
use App\Support\Operations\AccountsReceivableManager;
use App\Support\Operations\CoordinationServiceItemsManager;
use App\Support\Operations\CoordinationServiceQuoteManager;
use App\Support\Operations\OperationServiceOrderDocuments;
use App\Support\Operations\QuoteInvoiceIssuer;
use App\Support\Operations\QuoteLinePricing;
use App\Support\Operations\ServiceOrderFlowTrace;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Traza de Operaciones para medicamentos cubiertos entregados desde el Inventario TDG (Farmadoc):
 * cotización con TU DOCTOR EN CASA, C.A. al precio full de venta (aprobada por el sistema), orden de
 * servicio desde esa cotización y finalización con el comprobante. La finalización deja los ítems
 * FINALIZADOS, escribe la bitácora y envía el descuento a Farmadoc en cola.
 *
 * La usan la gestión directa del médico ({@see \App\Support\Telemedicine\TelemedicineDirectMedicationDelivery})
 * y el comprobante de entrega de cubiertos que carga el analista ({@see registerAnalystDelivery()}).
 */
final class FarmadocDeliveryTrace
{
    /** Proveedor propio: solo sus órdenes salen del Inventario TDG. */
    public const OWN_SUPPLIER_NAME = 'TU DOCTOR EN CASA, C.A.';

    private const ORDER_NUMBER_LOCK = 'operation-service-order-number';

    private static ?Lock $orderNumberLock = null;

    /** @var list<string> */
    private static array $reservedNumbers = [];

    public static function ownSupplierId(): ?int
    {
        static $id = false;

        if ($id === false) {
            $value = Supplier::query()->where('name', self::OWN_SUPPLIER_NAME)->value('id');
            $id = $value !== null ? (int) $value : null;
        }

        return $id;
    }

    /**
     * Medicamentos cubiertos del Inventario TDG, aún no enviados a descontar, entre los seleccionados.
     *
     * @param  list<int>  $medicationIds
     * @return list<int>
     */
    public static function farmadocMedicationIds(OperationCoordinationService $coordination, array $medicationIds): array
    {
        if ($medicationIds === []) {
            return [];
        }

        return TelemedicinePatientMedications::query()
            ->whereKey($medicationIds)
            ->where('operation_coordination_service_id', $coordination->getKey())
            ->whereNotNull('farmadoc_branch_id')
            ->whereNotNull('farmadoc_inventory_id')
            ->whereNull('inventory_dispatched_at')
            ->where(fn ($query) => $query->whereNull('inventory_dispatch_source')->orWhere('inventory_dispatch_source', '!=', FarmadocServiceOrderDispatch::DISPATCH_SOURCE))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * El analista carga el comprobante de entrega de cubiertos del Inventario TDG: se arma la traza
     * completa y se finaliza la orden con ese comprobante. Lo entregado es la cantidad del medicamento;
     * si Farmadoc no tiene existencia suficiente, lo que falte queda en Fallas «Al entregar».
     * Todo en una transacción: si algo falla no queda nada a medias.
     *
     * @param  list<int>  $medicationIds
     * @param  array{document_name: string, file_path: string, document_type_ids: list<int>, document_types: list<string>, uploaded_at: string}  $document
     * @return array{quote: string, order: string, count: int}
     *
     * @throws Throwable
     */
    public static function registerAnalystDelivery(OperationCoordinationService $coordination, array $medicationIds, array $document, User $actor): array
    {
        $actorName = filled($actor->name) ? (string) $actor->name : 'SISTEMA';

        $medications = TelemedicinePatientMedications::query()
            ->whereKey($medicationIds)
            ->where('operation_coordination_service_id', $coordination->getKey())
            ->get(['id', 'farmadoc_branch_id']);
        $inventories = [];

        foreach ($medications->pluck('farmadoc_branch_id')->filter()->unique() as $branchId) {
            $inventories[(int) $branchId] = self::freshInventory((int) $branchId) ?? [];
        }

        try {
            return self::registerAnalystDeliveryInTransaction($coordination, $medicationIds, $document, $actor, $actorName, $inventories);
        } catch (Throwable $exception) {
            self::releaseOrderNumberLock();

            throw $exception;
        }
    }

    /**
     * @param  list<int>  $medicationIds
     * @param  array<string, mixed>  $document
     * @param  array<int, array<int, array{available: int, price: float|null}>>  $inventories
     * @return array{quote: string, order: string, count: int}
     */
    private static function registerAnalystDeliveryInTransaction(OperationCoordinationService $coordination, array $medicationIds, array $document, User $actor, string $actorName, array $inventories): array
    {
        return DB::transaction(function () use ($coordination, $medicationIds, $document, $actor, $actorName, $inventories): array {
            $medications = TelemedicinePatientMedications::query()
                ->whereKey($medicationIds)
                ->where('operation_coordination_service_id', $coordination->getKey())
                ->whereNull('inventory_dispatched_at')
                ->lockForUpdate()
                ->orderBy('id')
                ->get();

            if ($medications->isEmpty()) {
                throw new RuntimeException('Los medicamentos seleccionados ya no están pendientes de entrega.');
            }

            $lines = [];

            foreach ($medications as $medication) {
                $price = $inventories[(int) $medication->farmadoc_branch_id][(int) $medication->farmadoc_inventory_id]['price'] ?? null;

                if ($price === null || $price <= 0) {
                    throw new RuntimeException('Farmadoc no informó el precio de venta de '.trim((string) $medication->medicine).' en la sucursal '.($medication->farmadoc_branch_name ?: '#'.$medication->farmadoc_branch_id).'.'
                        .' Revise en Farmadoc el % de ganancia del cliente del API de IntegraCorp y que el producto tenga costo.');
                }

                // Como al gestionar en Operaciones: la orden finaliza los medicamentos EN GESTION.
                $medication->forceFill(['status' => 'EN GESTION'])->save();
                $lines[] = ['medication' => $medication, 'quantity' => max(1, (int) ($medication->quantity ?: 1)), 'price' => (float) $price];
            }

            [$quote, $order] = self::createApprovedQuoteAndOrder(
                $coordination,
                $lines,
                $actorName,
                'Entrega de cubiertos del Inventario TDG registrada por '.$actorName.' con el comprobante de entrega.',
            );

            OperationServiceOrderDocuments::finalize(
                $order,
                [$document],
                $actor,
                OperationServiceOrderDocuments::ORIGIN_COVERED_RECEIPT,
                null,
                authorizedBySystemFlow: true,
            );

            return [
                'quote' => CoordinationServiceQuoteManager::formatCoordinationQuoteNumber((int) $quote->getKey()),
                'order' => (string) $order->order_number,
                'count' => count($lines),
            ];
        });
    }

    /**
     * Cotización aprobada por el sistema y su orden de servicio, ambas con TU DOCTOR EN CASA, C.A.
     *
     * @param  list<array{medication: TelemedicinePatientMedications, quantity: int, price: float}>  $delivered
     * @param  string  $note  origen de la entrega, para las observaciones de la cotización y de la orden
     * @param  array<string, string|null>|null  $invoicePayer  responsable de pago de los no cubiertos (QuoteInvoicePayer::snapshot()): la cotización genera la factura al aprobarse
     * @return array{0: OperationQuoteGenerator, 1: OperationServiceOrder, 2: OperationMedicationInvoice|null}
     */
    public static function createApprovedQuoteAndOrder(OperationCoordinationService $coordination, array $delivered, string $actorName, string $note, ?User $actor = null, ?array $invoicePayer = null): array
    {
        $supplierId = self::ownSupplierId();

        if ($supplierId === null) {
            throw new RuntimeException('No existe el proveedor '.self::OWN_SUPPLIER_NAME.'.');
        }

        $bcvRate = BcvOfficialRate::cached();

        if ($bcvRate === null || $bcvRate <= 0) {
            throw new RuntimeException('No hay tasa BCV registrada para valorar la cotización.');
        }

        $items = CoordinationServiceItemsManager::withSalePrices(array_map(fn (array $line): array => [
            'key' => 'medication:'.$line['medication']->getKey(),
            'category' => 'Medicamento',
            'label' => trim((string) $line['medication']->medicine),
            'detail' => (string) ($line['medication']->indications ?? ''),
            'coverage_label' => $line['medication']->is_covered ? 'Cubierto' : 'No cubierto',
            'status' => (string) $line['medication']->status,
            'is_courtesy' => false,
            QuoteLinePricing::QUANTITY_KEY => $line['quantity'],
            // Precio full de venta de Farmadoc, sin utilidad adicional.
            'unit_price_usd' => round($line['price'], 2),
            'unit_price_ves' => round($line['price'] * $bcvRate, 2),
            'profit_percentage' => 0,
        ], $delivered), $bcvRate);

        if (($message = QuoteLinePricing::validationMessage($items)) !== null) {
            throw new RuntimeException($message);
        }

        $totals = QuoteLinePricing::totals($items);
        $total = (float) ($totals['total'] ?? 0);

        if ($total <= 0) {
            throw new RuntimeException('La cotización de la entrega quedó en cero.');
        }

        $quote = OperationQuoteGenerator::query()->create([
            'telemedicine_patient_id' => $coordination->telemedicine_patient_id,
            'telemedicine_case_id' => $coordination->telemedicine_case_id,
            'operation_coordination_service_id' => $coordination->getKey(),
            'type_service' => 'MEDICAMENTOS',
            'supplier_id' => $supplierId,
            'supplier_address' => CoordinationServiceItemsManager::resolveManageQuoteSupplierAddress($supplierId),
            'observations' => $note.' Aprobada por el sistema.',
            'status' => OperationQuoteGenerator::STATUS_PENDING,
            'items' => $items,
            'costo_dolares' => (float) $totals['cost'],
            'costo_bolivares' => round($total * $bcvRate, 2),
            'porcentaje_ganancia' => $totals['effective_percentage'] ?? 0.0,
            'subtotal' => (float) $totals['cost'],
            'total' => $total,
            'is_cash' => false,
            'is_courtesy' => false,
            'generates_invoice' => $invoicePayer !== null,
            ...($invoicePayer ?? []),
            'created_by' => $actorName,
            'updated_by' => $actorName,
        ]);

        // El PDF va en cola al confirmar: nadie espera a DomPDF.
        $quoteId = (int) $quote->getKey();
        DB::afterCommit(fn () => GenerateDeliveryQuotePdfJob::dispatch($quoteId, (float) $bcvRate));

        $records = new EloquentCollection(array_map(fn (array $line): TelemedicinePatientMedications => $line['medication'], $delivered));
        $orderNumber = self::reserveOrderNumber();

        ServiceOrderFlowTrace::withContext(
            ['action' => ServiceOrderFlowTrace::CONTEXT_APPROVE_QUOTE, 'quote_id' => $quoteId],
            fn () => OperationServiceOrderController::create([
            'order_number' => $orderNumber,
            'telemedicine_priority_id' => $coordination->telemedicine_priority_id,
            'doctor_nurse_id' => null,
            'supplier_id' => $supplierId,
            'supplier_external' => null,
            'description' => CoordinationServiceQuoteManager::serviceOrderDescriptionForQuote($quote),
            'service_type' => 'MEDICAMENTOS',
            'status' => 'EN GESTION',
            'observations' => $note,
            'currency' => 'USD',
            'tasa_bcv' => $bcvRate,
            'total_amount_usd' => $total,
            'total_amount_ves' => round($total * $bcvRate, 2),
            'is_courtesy' => false,
            OperationServiceOrderController::FROM_APPROVED_QUOTE => (int) $quote->getKey(),
            'medications_list' => array_map(fn (array $line): array => [
                'quantity' => $line['quantity'],
                'indications' => $line['medication']->indications,
            ], $delivered),
            'created_by' => $actorName,
            'updated_by' => $actorName,
            ], $coordination->toArray(), $records),
        );

        $order = OperationServiceOrder::query()
            ->where('operation_coordination_service_id', $coordination->getKey())
            ->where('order_number', $orderNumber)
            ->latest('id')
            ->first();

        if (! $order instanceof OperationServiceOrder) {
            throw new RuntimeException('No se pudo crear la orden de servicio de la entrega.');
        }

        $order->forceFill(['updated_by' => $actorName])->save();
        $quote->forceFill([
            'status' => OperationQuoteGenerator::STATUS_APPROVED,
            'operation_service_order_id' => $order->getKey(),
            'updated_by' => $actorName,
        ])->save();

        OperationCoordinationService::query()->whereKey($coordination->getKey())->update([
            'service_order_number' => $orderNumber,
            'updated_by' => $actorName,
        ]);

        AccountsReceivableManager::syncFromServiceOrder($order);
        AccountsReceivableManager::syncFromQuote($quote->fresh() ?? $quote);

        // No cubiertos: la factura nace con la aprobación, como en Operaciones.
        $invoice = null;

        if ($invoicePayer !== null) {
            $invoice = QuoteInvoiceIssuer::issueForApprovedQuote($coordination, $quote->fresh() ?? $quote, $actor);

            if (! $invoice instanceof OperationMedicationInvoice) {
                throw new RuntimeException('No se pudo emitir la factura de la cotización '.CoordinationServiceQuoteManager::formatCoordinationQuoteNumber((int) $quote->getKey()).'.');
            }
        }

        return [$quote->fresh() ?? $quote, $order->fresh() ?? $order, $invoice];
    }

    /**
     * Número de orden reservado bajo un bloqueo que dura hasta confirmar la transacción (hasta entonces la
     * orden nueva no es visible para otros procesos). Reentrante: una misma entrega puede crear dos
     * órdenes (cubierta y no cubierta). Nunca repite un número ya usado.
     *
     * @throws \Illuminate\Contracts\Cache\LockTimeoutException si otro proceso lo retiene más de 10 s
     */
    private static function reserveOrderNumber(): string
    {
        if (self::$orderNumberLock === null) {
            $lock = Cache::lock(self::ORDER_NUMBER_LOCK, 20);
            $lock->block(10);
            self::$orderNumberLock = $lock;

            if (DB::transactionLevel() > 0) {
                DB::afterCommit(static fn () => self::releaseOrderNumberLock());
                DB::afterRollBack(static fn () => self::releaseOrderNumberLock());
            }
        }

        try {
            $next = ((int) (OperationServiceOrder::query()->max('id') ?? 0)) + 1;

            while (OperationServiceOrder::query()->where('order_number', self::formatOrderNumber($next))->exists()) {
                $next++;
            }

            // Otra orden de esta misma entrega (aún sin confirmar) ya tomó ese número.
            while (in_array(self::formatOrderNumber($next), self::$reservedNumbers, true)) {
                $next++;
            }
        } catch (Throwable $exception) {
            self::releaseOrderNumberLock();

            throw $exception;
        }

        $number = self::formatOrderNumber($next);
        self::$reservedNumbers[] = $number;

        if (DB::transactionLevel() === 0) {
            self::releaseOrderNumberLock();
        }

        return $number;
    }

    /**
     * Libera el número de orden: al confirmar la transacción o si la entrega falló (tras revertirla).
     */
    public static function releaseOrderNumberLock(): void
    {
        $lock = self::$orderNumberLock;
        self::$orderNumberLock = null;
        self::$reservedNumbers = [];

        try {
            $lock?->release();
        } catch (Throwable) {
            // El bloqueo vence solo a los 20 s.
        }
    }

    private static function formatOrderNumber(int $number): string
    {
        return 'ORD-'.str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Existencia y precio full de venta actuales en Farmadoc (se refresca al guardar). Null si no respondió.
     *
     * @return array<int, array{available: int, price: float|null}>|null
     */
    public static function freshInventory(int $branchId): ?array
    {
        try {
            // Copia de menos de 60 s o una consulta de máximo 5 s; si no, la última copia. Lo que falte
            // de verdad lo informa Farmadoc al descontar y va a Fallas.
            $snapshot = app(FarmadocMeneGrandeInventoryClient::class)->recent($branchId, 60, 5);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        $rows = is_array($snapshot['rows'] ?? null) ? $snapshot['rows'] : [];

        if ($rows === []) {
            return null;
        }

        $inventory = [];

        foreach ($rows as $row) {
            $inventoryId = is_array($row) ? (int) ($row['inventory_id'] ?? 0) : 0;

            if ($inventoryId <= 0) {
                continue;
            }

            $price = $row['sale_price_with_vat'] ?? $row['sale_price'] ?? null;
            $inventory[$inventoryId] = [
                'available' => max(0, (int) floor((float) ($row['available_quantity'] ?? 0))),
                'price' => is_numeric($price) && (float) $price > 0 ? round((float) $price, 2) : null,
            ];
        }

        return $inventory;
    }
}
