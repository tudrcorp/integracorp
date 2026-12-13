<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use App\Models\FarmadocInventoryAdjustment;
use App\Models\User;
use App\Services\Farmadoc\FarmadocInventoryAdjustmentsClient;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\SecurityAudit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Guarda y envía a Farmadoc un ajuste de inventario de una sucursal TDG.
 *
 * 1. Se valida contra el inventario de la sucursal que ve el analista: solo productos de esa sucursal,
 *    y al disminuir, hasta su existencia (Farmadoc lo vuelve a validar con el inventario al día).
 * 2. Se guarda aquí en «Enviando» con su número (AJ-…), que es también la llave de idempotencia.
 * 3. Se envía. Si Farmadoc lo aplica → «Aplicado» con la existencia antes y después. Si no hubo
 *    respuesta → sigue «Enviando» y el analista reintenta sin duplicar. Si Farmadoc no lo acepta
 *    (422/403/409) → «Rechazado»: no cambió nada (Farmadoc aplica todo o nada).
 */
final class FarmadocInventoryAdjustmentSubmitter
{
    public const MAX_LINES = 200;

    public const MAX_QUANTITY = 100000;

    public const MAX_UNIT_COST = 1000000;

    /**
     * @param  list<array{product_id: mixed, quantity: mixed, unit_cost?: mixed}>  $lines  lo que escribió el analista
     * @param  list<array<string, mixed>>  $branchRows  inventario de la sucursal
     * @param  array{id: int, name: string}  $branch  sucursal ya validada con Farmadoc
     *
     * @throws FarmadocException si el ajuste no es válido
     */
    public static function create(array $lines, array $branchRows, array $branch, string $reason, ?string $notes, User $user): FarmadocInventoryAdjustment
    {
        $branchId = FarmadocVisibleBranches::positiveInt($branch['id'] ?? null);
        $direction = FarmadocInventoryAdjustmentReason::direction($reason);

        if ($branchId === null) {
            throw new FarmadocException('Elija la sucursal.');
        }

        if ($direction === null) {
            throw new FarmadocException('Elija el motivo del ajuste.');
        }

        $notes = trim((string) $notes);

        if (mb_strlen($notes) < 5) {
            throw new FarmadocException('Explique el ajuste (mínimo 5 caracteres).');
        }

        $rows = [];

        foreach ($branchRows as $row) {
            $productId = FarmadocVisibleBranches::positiveInt($row['product_id'] ?? null);

            if ($productId !== null && ! isset($rows[$productId])) {
                $rows[$productId] = $row;
            }
        }

        $items = [];
        $units = 0;

        foreach ($lines as $line) {
            $productId = FarmadocVisibleBranches::positiveInt($line['product_id'] ?? null);

            if ($productId === null) {
                continue;
            }

            if (isset($items[$productId])) {
                throw new FarmadocException('Un producto está repetido en el ajuste. Déjelo en una sola línea.');
            }

            $row = $rows[$productId] ?? null;

            if ($row === null) {
                throw new FarmadocException('Un producto ya no está en el inventario de '.$branch['name'].'. Actualice y revise el ajuste.');
            }

            $quantity = FarmadocBranchTransferSubmitter::quantity($line['quantity'] ?? null);

            if ($quantity === null) {
                throw new FarmadocException($row['name'].': la cantidad debe ser un número entero entre 1 y '.number_format(self::MAX_QUANTITY, 0, ',', '.').'.');
            }

            $stock = (float) ($row['quantity'] ?? 0);

            if ($direction === FarmadocInventoryAdjustment::DIRECTION_DECREASE && ($row['allow_negative_stock'] ?? false) !== true && $stock + 0.0001 < $quantity) {
                throw new FarmadocException($row['name'].': quiere disminuir '.$quantity.' y en '.$branch['name'].' hay '.FarmadocMeneGrandeInventory::quantity(max(0.0, $stock)).'.');
            }

            $unitCost = self::unitCost($line['unit_cost'] ?? null);

            if ($unitCost === false) {
                throw new FarmadocException($row['name'].': el costo unitario debe ser un monto mayor a cero.');
            }

            if ($unitCost === null && self::needsCost($row)) {
                throw new FarmadocException($row['name'].': no tiene costo en Farmadoc. Indique el costo unitario.');
            }

            $items[$productId] = [
                'product_id' => $productId,
                'name' => (string) $row['name'],
                'code' => $row['code'] ?? null,
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'stock_before' => $stock,
            ];
            $units += $quantity;
        }

        if ($items === []) {
            throw new FarmadocException('Agregue al menos un producto al ajuste.');
        }

        if (count($items) > self::MAX_LINES) {
            throw new FarmadocException('Un ajuste puede tener hasta '.self::MAX_LINES.' productos.');
        }

        $createdBy = mb_substr((string) ($user->name ?: $user->email), 0, 255);

        $adjustment = DB::transaction(fn (): FarmadocInventoryAdjustment => FarmadocInventoryAdjustment::query()->create([
            'adjustment_number' => self::newNumber(),
            'status' => FarmadocInventoryAdjustment::STATUS_SENDING,
            'branch_id' => $branchId,
            'branch_name' => mb_substr((string) $branch['name'], 0, 255),
            'direction' => $direction,
            'reason' => $reason,
            'reason_label' => FarmadocInventoryAdjustmentReason::label($reason),
            'notes' => mb_substr($notes, 0, 1000),
            'items' => array_values($items),
            'items_count' => count($items),
            'units_count' => $units,
            'events' => FarmadocBranchTransferSync::withEvent(null, FarmadocInventoryAdjustment::STATUS_SENDING, [now(), $createdBy]),
            'created_by_user_id' => $user->getKey(),
            'created_by_name' => $createdBy,
        ]));

        try {
            SecurityAudit::log('AUDIT_FARMADOC_INVENTORY_ADJUSTMENT_REQUESTED', 'farmadoc.inventory-adjustment', [
                'adjustment_number' => $adjustment->adjustment_number,
                'branch_id' => $branchId,
                'reason' => $reason,
                'items' => count($items),
                'units' => $units,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Farmadoc: no se pudo registrar el ajuste en la auditoría de seguridad', [
                'adjustment_number' => $adjustment->adjustment_number,
                'error' => $exception->getMessage(),
            ]);
        }

        return $adjustment;
    }

    /**
     * Envía (o reenvía) el ajuste. Devuelve el error para el analista, o null si Farmadoc lo aplicó.
     */
    public static function send(FarmadocInventoryAdjustment $adjustment, FarmadocInventoryAdjustmentsClient $client): ?string
    {
        if ($adjustment->status !== FarmadocInventoryAdjustment::STATUS_SENDING) {
            return null;
        }

        $lock = Cache::lock('farmadoc-inventory-adjustment-send:'.$adjustment->getKey(), 60);

        if (! $lock->get()) {
            return 'El ajuste se está enviando. Espere unos segundos.';
        }

        try {
            $adjustment->refresh();

            if ($adjustment->status !== FarmadocInventoryAdjustment::STATUS_SENDING) {
                return null;
            }

            $data = $client->apply($adjustment);

            if (($data['reference'] ?? null) !== $adjustment->adjustment_number || FarmadocVisibleBranches::positiveInt($data['branch_id'] ?? null) !== $adjustment->branch_id) {
                throw new FarmadocException('Farmadoc respondió con los datos de otro ajuste. Avísele a soporte antes de reintentar.');
            }

            $adjustment->forceFill([
                'status' => FarmadocInventoryAdjustment::STATUS_APPLIED,
                'result_lines' => self::resultLines($data['lines'] ?? null),
                'applied_at' => now(),
                'error' => null,
                'events' => FarmadocBranchTransferSync::withEvent($adjustment->events, FarmadocInventoryAdjustment::STATUS_APPLIED, [now(), 'Farmadoc']),
            ])->save();

            app(FarmadocMeneGrandeInventoryClient::class)->queueRefresh($adjustment->branch_id);

            return null;
        } catch (FarmadocException $exception) {
            $rejected = in_array($exception->getCode(), [403, 409, 422], true);
            $message = mb_substr($exception->getMessage(), 0, 500);

            $adjustment->forceFill([
                'status' => $rejected ? FarmadocInventoryAdjustment::STATUS_REJECTED : FarmadocInventoryAdjustment::STATUS_SENDING,
                'events' => $rejected
                    ? FarmadocBranchTransferSync::withEvent($adjustment->events, FarmadocInventoryAdjustment::STATUS_REJECTED, [now(), 'Farmadoc'])
                    : $adjustment->events,
                'error' => $message,
            ])->save();

            return $exception->getMessage();
        } catch (Throwable $exception) {
            report($exception);

            $adjustment->forceFill(['error' => 'Error inesperado al enviar. Reintente en unos segundos.'])->save();

            return 'Error inesperado al enviar. Reintente en unos segundos.';
        } finally {
            $lock->release();
        }
    }

    /**
     * Farmadoc pide el costo cuando el producto no tiene uno cargado.
     *
     * @param  array<string, mixed>|null  $row
     */
    public static function needsCost(?array $row): bool
    {
        return $row !== null && (float) ($row['cost_price'] ?? 0) <= 0.00001;
    }

    public static function newNumber(): string
    {
        do {
            $number = FarmadocInventoryAdjustment::NUMBER_PREFIX.now()->format('ymd').'-'.Str::upper(Str::random(6));
        } while (FarmadocInventoryAdjustment::query()->where('adjustment_number', $number)->exists());

        return $number;
    }

    /**
     * null = sin costo; false = costo inválido.
     */
    private static function unitCost(mixed $value): float|false|null
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        if (! is_numeric($value)) {
            return false;
        }

        $cost = round((float) $value, 2);

        return $cost > 0 && $cost <= self::MAX_UNIT_COST ? $cost : false;
    }

    /**
     * @return list<array{product_id: int, name: string|null, quantity_delta: float, quantity_before: float, quantity_after: float}>|null
     */
    private static function resultLines(mixed $raw): ?array
    {
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) > self::MAX_LINES) {
            return null;
        }

        $lines = [];

        foreach ($raw as $line) {
            if (! is_array($line) || FarmadocVisibleBranches::positiveInt($line['product_id'] ?? null) === null) {
                continue;
            }

            $lines[] = [
                'product_id' => (int) $line['product_id'],
                'name' => is_string($line['name'] ?? null) ? mb_substr($line['name'], 0, 255) : null,
                'quantity_delta' => (float) ($line['quantity_delta'] ?? 0),
                'quantity_before' => (float) ($line['quantity_before'] ?? 0),
                'quantity_after' => (float) ($line['quantity_after'] ?? 0),
            ];
        }

        return $lines;
    }
}
