<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use App\Models\FarmadocTransferOrder;
use App\Models\TelemedicineInventoryShortage;
use App\Models\User;
use App\Services\Farmadoc\FarmadocMeneGrandeOrdersClient;
use App\Support\Operations\InventoryShortageLogbook;
use App\Support\SecurityAudit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fallas de inventario revisadas → Pedido de Medicamentos (MG-…) de su sucursal.
 *
 * - A un pedido existente en «Pendiente» (Farmadoc aún no crea el traslado): se envían a Farmadoc con
 *   una referencia derivada de las fallas, así un reintento tras un corte no agrega dos veces.
 * - A un pedido nuevo: se cargan en el carrito de «Nuevo Pedido de Medicamentos» de la sucursal; el
 *   analista revisa y envía. Al enviarlo, las fallas quedan ligadas a ese pedido.
 *
 * Una falla con producto de Farmadoc va como producto del catálogo; sin él, como no catalogado (el
 * nombre del medicamento). Una falla va a un solo pedido. Todo queda en la bitácora de cada falla.
 */
final class FarmadocShortageOrdering
{
    public const MAX_SHORTAGES = 100;

    /** Sesión de la página de pedido: falla → línea del carrito en armado, por sucursal. */
    public const SESSION_KEY = 'farmadoc.mene-grande.shortages';

    /**
     * Fallas que se pueden pedir (revisadas y sin pedido), en el orden recibido.
     *
     * @param  iterable<TelemedicineInventoryShortage>  $shortages
     * @return Collection<int, TelemedicineInventoryShortage>
     */
    public static function eligible(iterable $shortages): Collection
    {
        return collect($shortages)
            ->filter(fn (mixed $shortage): bool => $shortage instanceof TelemedicineInventoryShortage && $shortage->canBeOrdered())
            ->values();
    }

    /**
     * Sucursal de Farmadoc de las fallas: la que tienen (todas la misma) o la elegida para las que no
     * tienen. Null si no hay ninguna.
     *
     * @param  Collection<int, TelemedicineInventoryShortage>  $shortages
     *
     * @throws FarmadocException si son de sucursales distintas o la elegida no coincide
     */
    public static function branchFor(Collection $shortages, ?int $chosen = null): ?int
    {
        $branches = $shortages->pluck('farmadoc_branch_id')->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values();

        if ($branches->count() > 1) {
            throw new FarmadocException('Las fallas seleccionadas son de sucursales distintas: un pedido va a una sola sucursal. Selecciónelas por sucursal.');
        }

        $branch = $branches->first();

        if ($branch !== null && $chosen !== null && $chosen !== $branch) {
            throw new FarmadocException('Las fallas son de otra sucursal que la elegida.');
        }

        return $branch ?? $chosen;
    }

    /**
     * Sucursal común de las fallas, o null si no tienen o son de varias (para la vista, sin excepción).
     *
     * @param  Collection<int, TelemedicineInventoryShortage>  $shortages
     */
    public static function safeBranch(Collection $shortages): ?int
    {
        return self::hasMixedBranches($shortages) ? null : self::branchFor($shortages);
    }

    /**
     * @param  Collection<int, TelemedicineInventoryShortage>  $shortages
     */
    public static function hasMixedBranches(Collection $shortages): bool
    {
        return $shortages->pluck('farmadoc_branch_id')->filter()->map(fn (mixed $id): int => (int) $id)->unique()->count() > 1;
    }

    public static function needsBranchChoice(Collection $shortages): bool
    {
        return $shortages->every(fn (TelemedicineInventoryShortage $shortage): bool => $shortage->farmadoc_branch_id === null);
    }

    /**
     * Pedidos de la sucursal que aún aceptan productos: «Pendiente» y sin traslado en Farmadoc.
     *
     * @return array<int, string> id => «MG-… · N productos · fecha»
     */
    public static function pendingOrderOptions(?int $branchId): array
    {
        if ($branchId === null) {
            return [];
        }

        return FarmadocTransferOrder::query()
            ->where('status', FarmadocTransferOrder::STATUS_PENDING)
            ->whereNull('transfer_code')
            ->where('destination_branch_id', $branchId)
            ->latest('id')
            ->limit(30)
            ->get()
            ->mapWithKeys(fn (FarmadocTransferOrder $order): array => [
                (int) $order->getKey() => $order->order_number
                    .' · '.self::linesLabel($order)
                    .' · '.$order->created_at?->format('d/m/Y h:i a')
                    .' · '.$order->created_by_name,
            ])
            ->all();
    }

    /**
     * Cantidad sugerida: lo que se pidió en la receta (al menos 1).
     */
    public static function suggestedQuantity(TelemedicineInventoryShortage $shortage): int
    {
        return FarmadocMeneGrandeCatalog::quantity($shortage->requested_quantity) ?? 1;
    }

    /**
     * Línea del pedido para la falla: producto del catálogo si tiene producto de Farmadoc; si no, no
     * catalogado con el nombre del medicamento.
     *
     * @return array{kind: 'product', product_id: int, name: string, quantity: int}|array{kind: 'manual', name: string|null, active_ingredient: null, code: null, quantity: int}
     */
    public static function lineFor(TelemedicineInventoryShortage $shortage, int $quantity): array
    {
        $productId = FarmadocVisibleBranches::positiveInt($shortage->farmadoc_product_id);

        if ($productId !== null) {
            return ['kind' => 'product', 'product_id' => $productId, 'name' => (string) $shortage->medicine, 'quantity' => $quantity];
        }

        $manual = FarmadocManualOrderItems::line(['name' => $shortage->medicine, 'quantity' => $quantity])
            ?? ['name' => 'Medicamento de la falla #'.$shortage->getKey(), 'active_ingredient' => null, 'code' => null, 'quantity' => $quantity];

        return ['kind' => 'manual', ...$manual, 'active_ingredient' => null, 'code' => null];
    }

    /**
     * Agrega las fallas a un pedido pendiente en Farmadoc y las liga a él.
     *
     * @param  Collection<int, TelemedicineInventoryShortage>  $shortages
     * @param  array<int|string, mixed>  $quantities  id de falla => cantidad
     * @return array{order: FarmadocTransferOrder, added: int, duplicate: bool}
     *
     * @throws FarmadocException con el motivo para el analista (no se liga nada)
     */
    public static function appendToOrder(FarmadocTransferOrder $order, Collection $shortages, array $quantities, User $user, FarmadocMeneGrandeOrdersClient $client): array
    {
        $lock = Cache::lock('farmadoc-transfer-order-append:'.$order->getKey(), 60);

        if (! $lock->get()) {
            throw new FarmadocException('Otro analista está agregando productos a este pedido. Intente en unos segundos.');
        }

        try {
            $order->refresh();
            $fresh = self::freshEligible($shortages);

            if ($fresh->isEmpty()) {
                throw new FarmadocException('Las fallas seleccionadas ya están en un pedido o dejaron de estar revisadas.');
            }

            if ($order->status !== FarmadocTransferOrder::STATUS_PENDING || $order->transfer_code !== null) {
                throw new FarmadocException('El pedido '.$order->order_number.' ya no acepta productos (Farmadoc ya creó el traslado o cambió de estado). Cree un pedido nuevo.');
            }

            if (self::branchFor($fresh, (int) $order->destination_branch_id) !== (int) $order->destination_branch_id) {
                throw new FarmadocException('Las fallas no son de la sucursal del pedido.');
            }

            $lines = self::lines($fresh, $quantities);
            $products = self::productPayload($lines);
            $manual = self::manualPayload($lines);
            $currentLines = count((array) $order->items) + count((array) $order->manual_items);

            if ($currentLines + count($lines) > FarmadocMeneGrandeCatalog::MAX_LINES) {
                throw new FarmadocException('El pedido no puede pasar de '.FarmadocMeneGrandeCatalog::MAX_LINES.' líneas. Cree un pedido nuevo con estas fallas.');
            }

            $reference = self::reference($order, $lines);

            try {
                $data = $client->appendItems($order, $products, $manual, $reference, (string) ($user->name ?: $user->email));
            } catch (FarmadocException $exception) {
                if (is_array($exception->remoteData ?? null)) {
                    FarmadocTransferOrderSync::apply($order, $exception->remoteData);
                }

                throw $exception;
            }

            $duplicate = DB::transaction(function () use ($order, $fresh, $lines, $user, $data): bool {
                FarmadocTransferOrderSync::apply($order, $data);
                $locked = FarmadocTransferOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
                self::mergeIntoOrder($locked, $lines);

                $linked = self::link($fresh->modelKeys(), $locked, $user);

                InventoryShortageLogbook::record(
                    $linked,
                    InventoryShortageLogbook::EVENT_ADDED_TO_ORDER,
                    fn (int $id): string => 'Agregada al pedido '.$locked->order_number.' ('.$locked->destinationLabel().') por '.($user->name ?: $user->email).': '
                        .self::lineText($lines[$id]).'.',
                    fn (int $id): array => ['order_id' => $locked->getKey(), 'order_number' => $locked->order_number, 'line' => $lines[$id]],
                    $user,
                );

                return $linked === [];
            });

            SecurityAudit::log('AUDIT_OPERATIONS_INVENTORY_SHORTAGES_ADDED_TO_ORDER', 'operations.inventory-shortages', [
                'order_number' => $order->order_number,
                'shortage_ids' => $fresh->modelKeys(),
                'reference' => $reference,
            ], $user);

            return ['order' => $order->refresh(), 'added' => count($lines), 'duplicate' => $duplicate];
        } finally {
            $lock->release();
        }
    }

    /**
     * Carga las fallas en el carrito de «Nuevo Pedido de Medicamentos» de la sucursal (se suman a lo
     * que ya tuviera) y deja la falla anotada para ligarla al pedido cuando se envíe.
     *
     * @param  Collection<int, TelemedicineInventoryShortage>  $shortages
     * @param  array<int|string, mixed>  $quantities
     * @return int fallas cargadas
     *
     * @throws FarmadocException
     */
    public static function loadIntoCart(int $branchId, Collection $shortages, array $quantities, User $user): int
    {
        $fresh = self::freshEligible($shortages);

        if ($fresh->isEmpty()) {
            throw new FarmadocException('Las fallas seleccionadas ya están en un pedido o dejaron de estar revisadas.');
        }

        self::branchFor($fresh, $branchId);

        $lines = self::lines($fresh, $quantities);
        $cartKey = 'farmadoc.mene-grande.cart.'.$branchId;
        $manualKey = 'farmadoc.mene-grande.manual.'.$branchId;
        $mapKey = self::SESSION_KEY.'.'.$branchId;
        $cart = (array) session($cartKey, []);
        $manualItems = (array) session($manualKey, []);
        $map = (array) session($mapKey, []);
        $loaded = [];

        foreach ($lines as $shortageId => $line) {
            if (isset($map[$shortageId])) {
                continue;
            }

            if ($line['kind'] === 'product') {
                if (! isset($cart[$line['product_id']]) && count($cart) + count($manualItems) >= FarmadocMeneGrandeCatalog::MAX_LINES) {
                    break;
                }

                $cart[$line['product_id']] = min(FarmadocMeneGrandeCatalog::MAX_QUANTITY, (int) ($cart[$line['product_id']] ?? 0) + $line['quantity']);
                $map[$shortageId] = 'product:'.$line['product_id'];
            } else {
                if (count($cart) + count($manualItems) >= FarmadocMeneGrandeCatalog::MAX_LINES) {
                    break;
                }

                $key = (string) Str::uuid();
                $manualItems[] = ['key' => $key, 'name' => $line['name'], 'active_ingredient' => null, 'code' => null, 'quantity' => $line['quantity'], 'shortage_id' => $shortageId];
                $map[$shortageId] = 'manual:'.$key;
            }

            $loaded[] = $shortageId;
        }

        if ($loaded === []) {
            throw new FarmadocException('El pedido en armado de esa sucursal ya está lleno o ya tiene estas fallas.');
        }

        session([$cartKey => $cart, $manualKey => $manualItems, $mapKey => $map]);

        InventoryShortageLogbook::record(
            $loaded,
            InventoryShortageLogbook::EVENT_LOADED_TO_NEW_ORDER,
            fn (int $id): string => 'Cargada a un pedido nuevo para la sucursal #'.$branchId.' por '.($user->name ?: $user->email).': '.self::lineText($lines[$id]).'. Queda ligada al pedido cuando se envíe.',
            fn (int $id): array => ['branch_id' => $branchId, 'line' => $lines[$id]],
            $user,
        );

        return count($loaded);
    }

    /**
     * Fallas cargadas en el carrito de la sucursal cuya línea sigue en el pedido que se envió: quedan
     * ligadas al pedido. Las demás (el analista quitó su línea) quedan libres.
     *
     * @param  array<int, int>  $cart  product_id → cantidad enviados
     * @param  list<array<string, mixed>>  $manualItems  líneas manuales enviadas (con su `key`)
     * @return list<int> fallas ligadas
     */
    public static function linkSubmitted(FarmadocTransferOrder $order, int $branchId, array $cart, array $manualItems, User $user): array
    {
        $mapKey = self::SESSION_KEY.'.'.$branchId;
        $map = (array) session($mapKey, []);
        session()->forget($mapKey);

        if ($map === []) {
            return [];
        }

        $manualKeys = array_column($manualItems, 'key');
        $ids = [];

        foreach ($map as $shortageId => $ref) {
            [$kind, $value] = array_pad(explode(':', (string) $ref, 2), 2, '');

            if (($kind === 'product' && isset($cart[(int) $value])) || ($kind === 'manual' && in_array($value, $manualKeys, true))) {
                $ids[] = (int) $shortageId;
            }
        }

        if ($ids === []) {
            return [];
        }

        return DB::transaction(function () use ($ids, $order, $user): array {
            $linked = self::link($ids, $order, $user);

            InventoryShortageLogbook::record(
                $linked,
                InventoryShortageLogbook::EVENT_SENT_IN_NEW_ORDER,
                'Enviada a Farmadoc en el pedido '.$order->order_number.' ('.$order->destinationLabel().') por '.($user->name ?: $user->email).'.',
                ['order_id' => $order->getKey(), 'order_number' => $order->order_number],
                $user,
            );

            return $linked;
        });
    }

    /**
     * Quita del mapa de la sucursal la falla de una línea que el analista sacó del carrito.
     */
    public static function forgetLine(int $branchId, string $ref, User $user): void
    {
        $mapKey = self::SESSION_KEY.'.'.$branchId;
        $map = (array) session($mapKey, []);
        $removed = array_keys(array_filter($map, fn (mixed $value): bool => $value === $ref));

        if ($removed === []) {
            return;
        }

        session([$mapKey => array_diff_key($map, array_flip($removed))]);

        InventoryShortageLogbook::record(
            $removed,
            InventoryShortageLogbook::EVENT_REMOVED_FROM_NEW_ORDER,
            'Quitada del pedido en armado por '.($user->name ?: $user->email).': sigue revisada y sin pedido.',
            ['branch_id' => $branchId],
            $user,
        );
    }

    /**
     * Fallas cargadas en el pedido en armado de la sucursal (para el aviso de la página).
     */
    public static function loadedCount(int $branchId): int
    {
        return count((array) session(self::SESSION_KEY.'.'.$branchId, []));
    }

    public static function linesLabel(FarmadocTransferOrder $order): string
    {
        $products = count((array) $order->items);
        $manual = count((array) $order->manual_items);

        return $products.' '.($products === 1 ? 'producto' : 'productos').($manual > 0 ? ' + '.$manual.' no catalogado(s)' : '');
    }

    /**
     * @param  Collection<int, TelemedicineInventoryShortage>  $shortages
     * @return Collection<int, TelemedicineInventoryShortage>
     */
    private static function freshEligible(Collection $shortages): Collection
    {
        $ids = $shortages->map(fn (TelemedicineInventoryShortage $shortage): int => (int) $shortage->getKey())->values()->all();

        if (count($ids) > self::MAX_SHORTAGES) {
            throw new FarmadocException('Seleccione hasta '.self::MAX_SHORTAGES.' fallas a la vez.');
        }

        return TelemedicineInventoryShortage::query()
            ->whereKey($ids)
            ->where('status', TelemedicineInventoryShortage::STATUS_REVIEWED)
            ->whereNull('farmadoc_transfer_order_id')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, TelemedicineInventoryShortage>  $shortages
     * @param  array<int|string, mixed>  $quantities
     * @return array<int, array<string, mixed>> id de falla => línea
     *
     * @throws FarmadocException
     */
    private static function lines(Collection $shortages, array $quantities): array
    {
        $lines = [];

        foreach ($shortages as $shortage) {
            $raw = $quantities[$shortage->getKey()] ?? $quantities[(string) $shortage->getKey()] ?? self::suggestedQuantity($shortage);
            $quantity = FarmadocMeneGrandeCatalog::quantity(is_numeric($raw) && (float) $raw === floor((float) $raw) ? (int) $raw : $raw);

            if ($quantity === null) {
                throw new FarmadocException('Revise la cantidad de «'.$shortage->medicine.'»: un número entero entre 1 y '.number_format(FarmadocMeneGrandeCatalog::MAX_QUANTITY, 0, ',', '.').'.');
            }

            $lines[(int) $shortage->getKey()] = self::lineFor($shortage, $quantity);
        }

        return $lines;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array{product_id: int, quantity: int}>
     */
    private static function productPayload(array $lines): array
    {
        $merged = [];

        foreach ($lines as $line) {
            if ($line['kind'] === 'product') {
                $merged[$line['product_id']] = min(FarmadocMeneGrandeCatalog::MAX_QUANTITY, ($merged[$line['product_id']] ?? 0) + $line['quantity']);
            }
        }

        return array_map(fn (int $productId, int $quantity): array => ['product_id' => $productId, 'quantity' => $quantity], array_keys($merged), $merged);
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array{name: string|null, active_ingredient: string|null, code: string|null, quantity: int}>
     */
    private static function manualPayload(array $lines): array
    {
        $manual = [];

        foreach ($lines as $line) {
            if ($line['kind'] === 'manual') {
                $manual[] = ['name' => $line['name'], 'active_ingredient' => null, 'code' => null, 'quantity' => $line['quantity']];
            }
        }

        return $manual;
    }

    /**
     * Misma referencia para el mismo pedido y las mismas líneas: un reintento no duplica en Farmadoc.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    private static function reference(FarmadocTransferOrder $order, array $lines): string
    {
        ksort($lines);

        return 'SH-'.strtoupper(substr(hash('sha256', $order->getKey().'|'.json_encode($lines)), 0, 20));
    }

    /**
     * Refleja aquí lo agregado: suma al producto o al no catalogado igual, o agrega la línea.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    private static function mergeIntoOrder(FarmadocTransferOrder $order, array $lines): void
    {
        $items = array_values((array) $order->items);
        $manual = FarmadocManualOrderItems::clean($order->manual_items);
        $units = 0;

        foreach ($lines as $line) {
            $units += $line['quantity'];

            if ($line['kind'] === 'product') {
                $index = collect($items)->search(fn (mixed $item): bool => is_array($item) && (int) ($item['product_id'] ?? 0) === $line['product_id']);

                if ($index !== false) {
                    $items[$index]['quantity'] = (int) $items[$index]['quantity'] + $line['quantity'];
                } else {
                    $items[] = ['product_id' => $line['product_id'], 'name' => $line['name'], 'code' => '', 'quantity' => $line['quantity'], 'origin_available' => 0.0, 'destination_quantity' => 0.0, 'without_stock' => false, 'from_shortage' => true];
                }

                continue;
            }

            $index = collect($manual)->search(fn (array $existing): bool => FarmadocManualOrderItems::identity($existing) === FarmadocManualOrderItems::identity($line));

            if ($index !== false) {
                $manual[$index]['quantity'] = min(FarmadocMeneGrandeCatalog::MAX_QUANTITY, $manual[$index]['quantity'] + $line['quantity']);
            } else {
                $manual[] = ['name' => $line['name'], 'active_ingredient' => null, 'code' => null, 'quantity' => $line['quantity']];
            }
        }

        $order->forceFill([
            'items' => $items,
            'manual_items' => $manual !== [] ? $manual : null,
            'items_count' => count($items),
            'units_count' => (int) $order->units_count + $units,
        ])->save();
    }

    /**
     * Liga las fallas que siguen libres al pedido. Devuelve las que se ligaron (una falla va a un solo pedido).
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private static function link(array $ids, FarmadocTransferOrder $order, User $user): array
    {
        $free = TelemedicineInventoryShortage::query()
            ->whereKey($ids)
            ->where('status', TelemedicineInventoryShortage::STATUS_REVIEWED)
            ->whereNull('farmadoc_transfer_order_id')
            ->lockForUpdate()
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if ($free !== []) {
            TelemedicineInventoryShortage::query()->whereKey($free)->update([
                'farmadoc_transfer_order_id' => $order->getKey(),
                'added_to_order_at' => now(),
                'added_to_order_by' => mb_substr((string) ($user->name ?: $user->email), 0, 255),
                'updated_at' => now(),
            ]);
        }

        return $free;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private static function lineText(array $line): string
    {
        return ($line['kind'] === 'product' ? 'producto del catálogo #'.$line['product_id'] : 'no catalogado «'.FarmadocManualOrderItems::title($line).'»')
            .' × '.$line['quantity'];
    }
}
