<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use App\Models\FarmadocBranchTransfer;
use App\Models\User;
use App\Services\Farmadoc\FarmadocBranchTransfersClient;
use App\Support\SecurityAudit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Guarda y envía a Farmadoc un traslado entre dos sucursales TDG.
 *
 * 1. Se valida contra el inventario de origen que ve el analista: solo productos de esa sucursal y
 *    hasta su disponible (Farmadoc lo vuelve a validar con el inventario al día).
 * 2. Se guarda aquí en «Enviando» con su número (TS-…), que es también la llave de idempotencia.
 * 3. Se envía. Si Farmadoc confirma → «Por aprobar». Si no hubo respuesta → sigue «Enviando» y el
 *    analista reintenta sin duplicar. Si Farmadoc no acepta los datos (422/403) → «Rechazado».
 */
final class FarmadocBranchTransferSubmitter
{
    public const MAX_LINES = 200;

    public const MAX_QUANTITY = 100000;

    /**
     * @param  list<array{product_id: mixed, quantity: mixed}>  $lines  lo que escribió el analista
     * @param  list<array<string, mixed>>  $originRows  inventario de la sucursal de origen
     * @param  array{id: int, name: string}  $origin  sucursal de origen ya validada con Farmadoc
     * @param  array{id: int, name: string}  $destination  sucursal destino ya validada con Farmadoc
     *
     * @throws FarmadocException si el traslado no es válido
     */
    public static function create(array $lines, array $originRows, array $origin, array $destination, ?string $notes, User $user): FarmadocBranchTransfer
    {
        $originId = FarmadocVisibleBranches::positiveInt($origin['id'] ?? null);
        $destinationId = FarmadocVisibleBranches::positiveInt($destination['id'] ?? null);

        if ($originId === null || $destinationId === null) {
            throw new FarmadocException('Elija la sucursal de origen y la de destino.');
        }

        if ($originId === $destinationId) {
            throw new FarmadocException('La sucursal destino debe ser distinta a la de origen.');
        }

        $rows = [];

        foreach ($originRows as $row) {
            $productId = FarmadocVisibleBranches::positiveInt($row['product_id'] ?? null);

            if ($productId !== null) {
                $rows[$productId] = $row;
            }
        }

        $quantities = [];

        foreach ($lines as $line) {
            $productId = FarmadocVisibleBranches::positiveInt($line['product_id'] ?? null);
            $quantity = self::quantity($line['quantity'] ?? null);

            if ($productId === null) {
                continue;
            }

            if ($quantity === null) {
                throw new FarmadocException('Revise las cantidades: deben ser números enteros entre 1 y '.number_format(self::MAX_QUANTITY, 0, ',', '.').'.');
            }

            $quantities[$productId] = ($quantities[$productId] ?? 0) + $quantity;
        }

        if ($quantities === []) {
            throw new FarmadocException('Agregue al menos un producto al traslado.');
        }

        if (count($quantities) > self::MAX_LINES) {
            throw new FarmadocException('Un traslado puede tener hasta '.self::MAX_LINES.' productos distintos.');
        }

        $items = [];
        $units = 0;

        foreach ($quantities as $productId => $quantity) {
            $row = $rows[$productId] ?? null;

            if ($row === null) {
                throw new FarmadocException('Un producto ya no está en el inventario de '.$origin['name'].'. Actualice el inventario y revise el traslado.');
            }

            $available = (float) ($row['available_quantity'] ?? 0);

            if ($quantity > self::MAX_QUANTITY || (($row['allow_negative_stock'] ?? false) !== true && $available + 0.0001 < $quantity)) {
                throw new FarmadocException($row['name'].': pide '.$quantity.' y en '.$origin['name'].' hay '.FarmadocMeneGrandeInventory::quantity(max(0.0, $available)).' disponible.');
            }

            $items[] = [
                'product_id' => $productId,
                'name' => (string) $row['name'],
                'code' => $row['code'] ?? null,
                'quantity' => $quantity,
                'origin_available' => $available,
            ];
            $units += $quantity;
        }

        $notes = trim((string) $notes);
        $createdBy = mb_substr((string) ($user->name ?: $user->email), 0, 255);

        $transfer = DB::transaction(fn (): FarmadocBranchTransfer => FarmadocBranchTransfer::query()->create([
            'transfer_number' => self::newNumber(),
            'status' => FarmadocBranchTransfer::STATUS_SENDING,
            'origin_branch_id' => $originId,
            'origin_branch_name' => mb_substr((string) $origin['name'], 0, 255),
            'destination_branch_id' => $destinationId,
            'destination_branch_name' => mb_substr((string) $destination['name'], 0, 255),
            'items' => $items,
            'items_count' => count($items),
            'units_count' => $units,
            'notes' => $notes === '' ? null : mb_substr($notes, 0, 1000),
            'events' => FarmadocBranchTransferSync::withEvent(null, FarmadocBranchTransfer::STATUS_SENDING, [now(), $createdBy]),
            'created_by_user_id' => $user->getKey(),
            'created_by_name' => $createdBy,
        ]));

        try {
            SecurityAudit::log('AUDIT_FARMADOC_BRANCH_TRANSFER_REQUESTED', 'farmadoc.branch-transfer', [
                'transfer_number' => $transfer->transfer_number,
                'origin_branch_id' => $originId,
                'destination_branch_id' => $destinationId,
                'items' => count($items),
                'units' => $units,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Farmadoc: no se pudo registrar el traslado en la auditoría de seguridad', [
                'transfer_number' => $transfer->transfer_number,
                'error' => $exception->getMessage(),
            ]);
        }

        return $transfer;
    }

    /**
     * Envía (o reenvía) el traslado. Devuelve el error para el analista, o null si Farmadoc lo confirmó.
     */
    public static function send(FarmadocBranchTransfer $transfer, FarmadocBranchTransfersClient $client): ?string
    {
        if ($transfer->status !== FarmadocBranchTransfer::STATUS_SENDING) {
            return null;
        }

        $lock = Cache::lock('farmadoc-branch-transfer-send:'.$transfer->getKey(), 60);

        if (! $lock->get()) {
            return 'El traslado se está enviando. Espere unos segundos.';
        }

        try {
            $transfer->refresh();

            if ($transfer->status !== FarmadocBranchTransfer::STATUS_SENDING) {
                return null;
            }

            FarmadocBranchTransferSync::apply($transfer, $client->place($transfer));

            return null;
        } catch (FarmadocException $exception) {
            $rejected = in_array($exception->getCode(), [403, 409, 422], true);
            $message = mb_substr($exception->getMessage(), 0, 500);

            $transfer->forceFill([
                'status' => $rejected ? FarmadocBranchTransfer::STATUS_REJECTED : FarmadocBranchTransfer::STATUS_SENDING,
                'events' => $rejected
                    ? FarmadocBranchTransferSync::withEvent($transfer->events, FarmadocBranchTransfer::STATUS_REJECTED, [now(), 'Farmadoc'])
                    : $transfer->events,
                'status_checked_at' => now(),
                'status_check_error' => $message,
            ])->save();

            return $exception->getMessage();
        } catch (Throwable $exception) {
            report($exception);

            $transfer->forceFill(['status_check_error' => 'Error inesperado al enviar. Reintente en unos segundos.'])->save();

            return 'Error inesperado al enviar. Reintente en unos segundos.';
        } finally {
            $lock->release();
        }
    }

    public static function quantity(mixed $value): ?int
    {
        if (is_string($value)) {
            $value = trim($value);
        }

        if (is_int($value) || (is_string($value) && preg_match('/^\d{1,6}$/', $value) === 1)) {
            $value = (int) $value;

            return $value >= 1 && $value <= self::MAX_QUANTITY ? $value : null;
        }

        return null;
    }

    public static function newNumber(): string
    {
        do {
            $number = FarmadocBranchTransfer::NUMBER_PREFIX.now()->format('ymd').'-'.Str::upper(Str::random(6));
        } while (FarmadocBranchTransfer::query()->where('transfer_number', $number)->exists());

        return $number;
    }
}
