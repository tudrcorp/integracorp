<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use App\Models\FarmadocTransferOrder;
use App\Models\User;
use App\Services\Farmadoc\FarmadocMeneGrandeOrdersClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Guarda y envía a Farmadoc un Pedido de Medicamentos para la sucursal que eligió el analista.
 *
 * 1. Se guarda aquí en «Enviando» con su número (MG-…), que es también la llave de idempotencia.
 * 2. Se envía. Si Farmadoc confirma → «Pendiente». Si no hubo respuesta → sigue «Enviando» y el
 *    analista reintenta sin duplicar (Farmadoc reconoce el número). Si Farmadoc no acepta los datos
 *    (422) → «Rechazado».
 *
 * Los productos sin existencia en Las Delicias SÍ se piden: Farmadoc avisa a su analista. Los no
 * catalogados (escritos a mano) viajan en el mismo pedido como informativos: no entran al traslado.
 */
final class FarmadocTransferOrderSubmitter
{
    /**
     * @param  array<int, int>  $cart  product_id → cantidad
     * @param  array<int, array<string, mixed>>  $catalog  catálogo de esa sucursal, indexado por product_id
     * @param  array{id: int, name: string}  $branch  sucursal destino ya validada con Farmadoc
     * @param  array<int, array<string, mixed>>  $manualItems  productos no catalogados (solo informativos, no van en el traslado)
     *
     * @throws FarmadocException si el pedido no es válido
     */
    public static function create(array $cart, array $catalog, ?string $notes, User $user, array $branch, array $manualItems = []): FarmadocTransferOrder
    {
        $branchId = FarmadocVisibleBranches::positiveInt($branch['id'] ?? null);
        $branchName = trim((string) ($branch['name'] ?? ''));

        if ($branchId === null || $branchName === '') {
            throw new FarmadocException('Elija la sucursal destino del pedido.');
        }

        // Un pedido puede ir solo con no catalogados: Farmadoc lo atiende aparte y lo marca como atendido.
        if ($cart === [] && $manualItems === []) {
            throw new FarmadocException('Agregue al menos un producto al pedido.');
        }

        $manual = FarmadocManualOrderItems::clean($manualItems);

        if (count($manual) !== count($manualItems)) {
            throw new FarmadocException('Revise los productos no catalogados: cada uno necesita el nombre, el principio activo o el código, y una cantidad entre 1 y '.number_format(FarmadocMeneGrandeCatalog::MAX_QUANTITY, 0, ',', '.').'.');
        }

        if (count($cart) + count($manual) > FarmadocMeneGrandeCatalog::MAX_LINES) {
            throw new FarmadocException('Un pedido puede tener hasta '.FarmadocMeneGrandeCatalog::MAX_LINES.' líneas entre productos y no catalogados.');
        }

        $items = [];
        $units = 0;
        $withoutStock = 0;

        foreach ($cart as $productId => $quantity) {
            $quantity = FarmadocMeneGrandeCatalog::quantity($quantity);
            $row = $catalog[(int) $productId] ?? null;

            if ($quantity === null) {
                throw new FarmadocException('Revise las cantidades: deben ser números enteros entre 1 y '.number_format(FarmadocMeneGrandeCatalog::MAX_QUANTITY, 0, ',', '.').'.');
            }

            if ($row === null) {
                throw new FarmadocException('Un producto del pedido ya no está en el catálogo de Las Delicias. Actualice el catálogo y revise el pedido.');
            }

            $available = (float) $row['origin_available'];

            $items[] = [
                'product_id' => (int) $productId,
                'name' => $row['name'],
                'code' => $row['code'],
                'quantity' => $quantity,
                'origin_available' => $available,
                'destination_quantity' => (float) $row['destination_quantity'],
                'without_stock' => $available + 0.0001 < $quantity,
            ];

            $units += $quantity;
            $withoutStock += $available + 0.0001 < $quantity ? 1 : 0;
        }

        $notes = trim((string) $notes);

        return DB::transaction(fn (): FarmadocTransferOrder => FarmadocTransferOrder::query()->create([
            'order_number' => self::newOrderNumber(),
            'status' => FarmadocTransferOrder::STATUS_SENDING,
            'items' => $items,
            'manual_items' => $manual !== [] ? $manual : null,
            'items_count' => count($items),
            'units_count' => $units,
            'items_without_stock' => $withoutStock,
            'notes' => $notes === '' ? null : mb_substr($notes, 0, 1000),
            'destination_branch_id' => $branchId,
            'destination_branch_name' => mb_substr($branchName, 0, 255),
            'created_by_user_id' => $user->getKey(),
            'created_by_name' => mb_substr((string) ($user->name ?: $user->email), 0, 255),
        ]));
    }

    /**
     * Envía (o reenvía) el pedido. Devuelve el error para el analista, o null si Farmadoc lo confirmó.
     */
    public static function send(FarmadocTransferOrder $order, FarmadocMeneGrandeOrdersClient $client): ?string
    {
        if ($order->status !== FarmadocTransferOrder::STATUS_SENDING) {
            return null;
        }

        $lock = Cache::lock('farmadoc-transfer-order-send:'.$order->getKey(), 60);

        if (! $lock->get()) {
            return 'El pedido se está enviando. Espere unos segundos.';
        }

        try {
            $order->refresh();

            if ($order->status !== FarmadocTransferOrder::STATUS_SENDING) {
                return null;
            }

            FarmadocTransferOrderSync::apply($order, $client->place($order));

            return null;
        } catch (FarmadocException $exception) {
            $order->forceFill([
                'status' => $exception->getCode() === 422 ? FarmadocTransferOrder::STATUS_REJECTED : FarmadocTransferOrder::STATUS_SENDING,
                'status_checked_at' => now(),
                'status_check_error' => mb_substr($exception->getMessage(), 0, 500),
            ])->save();

            return $exception->getMessage();
        } catch (Throwable $exception) {
            report($exception);

            $order->forceFill(['status_check_error' => 'Error inesperado al enviar. Reintente en unos segundos.'])->save();

            return 'Error inesperado al enviar. Reintente en unos segundos.';
        } finally {
            $lock->release();
        }
    }

    public static function newOrderNumber(): string
    {
        do {
            $number = FarmadocTransferOrder::ORDER_NUMBER_PREFIX.now()->format('ymd').'-'.Str::upper(Str::random(6));
        } while (FarmadocTransferOrder::query()->where('order_number', $number)->exists());

        return $number;
    }
}
