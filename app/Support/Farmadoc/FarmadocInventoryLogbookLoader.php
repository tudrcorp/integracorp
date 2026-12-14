<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use App\Filament\Operations\Pages\InventarioMeneGrande;
use App\Services\Farmadoc\FarmadocBranchesClient;
use App\Services\Farmadoc\FarmadocInventoryKardexClient;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Carga la bitácora de un producto de Inventario TDG. La usan la pantalla y el PDF, así que los
 * dos muestran exactamente lo mismo y aplican las mismas reglas de acceso:
 *
 * - El analista necesita Inventario TDG y el permiso «Bitácora de inventario TDG».
 * - La sucursal tiene que ser una de las que Farmadoc habilitó para IntegraCorp.
 * - El kardex sale de Farmadoc; si no responde (o falta su permiso), la bitácora se arma igual con
 *   lo de IntegraCorp y lo avisa.
 *
 * La bitácora armada se guarda {@see CACHE_SECONDS} s por sucursal, producto y vista de costos:
 * abrirla otra vez, volver a ella o exportar el PDF no la recalcula. Cada sucursal tiene una versión
 * que cambia cuando Farmadoc confirma un movimiento suyo ({@see FarmadocMeneGrandeInventoryClient::invalidate()}),
 * así que una bitácora guardada nunca sobrevive a un descuento, ajuste, traslado o pedido.
 */
final class FarmadocInventoryLogbookLoader
{
    public const CACHE_SECONDS = 120;

    private const CACHE_KEY = 'farmadoc.inventory-logbook';

    public static function canAccess(): bool
    {
        return InventarioMeneGrande::canAccess()
            && BusinessFilamentActionAccess::userCan(BusinessFilamentActionPermissionRegistry::VIEW_TDG_INVENTORY_LOGBOOK);
    }

    public static function canSeeCosts(): bool
    {
        return BusinessFilamentActionAccess::userCan(BusinessFilamentActionPermissionRegistry::VIEW_MENE_GRANDE_COSTS);
    }

    /**
     * Sucursal visible para inventario, o null si Farmadoc no la habilitó para IntegraCorp.
     *
     * @return array<string, mixed>|null
     */
    public static function branch(mixed $branchId): ?array
    {
        $id = FarmadocVisibleBranches::positiveInt(is_int($branchId) || is_string($branchId) ? $branchId : null);

        if ($id === null) {
            return null;
        }

        // Sin esperar a Farmadoc: la lista vigente o la última conocida (se renueva después de responder).
        // Farmadoc igual valida la sucursal en cada consulta del kardex.
        return FarmadocVisibleBranches::find(app(FarmadocBranchesClient::class)->listForDisplay()['branches'], $id, FarmadocVisibleBranches::PURPOSE_INVENTORY);
    }

    /**
     * @param  array<string, mixed>  $branch  {@see branch()}
     * @return array<string, mixed>|null null si el producto no es de esa sucursal
     */
    public static function load(array $branch, int $inventoryId, bool $refresh = false): ?array
    {
        $branchId = (int) $branch['id'];
        $inventory = app(FarmadocMeneGrandeInventoryClient::class);

        if ($refresh) {
            $inventory->invalidate($branchId);
        } elseif (($cached = self::cached($branchId, $inventoryId)) !== null) {
            return $cached;
        }

        $version = self::version($branchId);
        $key = self::key($branchId, $inventoryId, $version);

        // Una sola persona arma cada bitácora a la vez: si la precarga de «Ver» ya la está armando, el
        // clic espera ese resultado en vez de repetir el trabajo. Sin lock (Redis caído) se arma igual.
        try {
            return Cache::lock($key.'.lock', 25)->block(20, function () use ($branch, $inventoryId, $refresh, $version, $key, $branchId): ?array {
                if (! $refresh && ($cached = self::cached($branchId, $inventoryId)) !== null) {
                    return $cached;
                }

                return self::buildAndStore($branch, $inventoryId, $refresh, $version, $key);
            });
        } catch (LockTimeoutException) {
            return self::buildAndStore($branch, $inventoryId, $refresh, $version, $key);
        }
    }

    /**
     * @param  array<string, mixed>  $branch
     * @return array<string, mixed>|null
     */
    private static function buildAndStore(array $branch, int $inventoryId, bool $refresh, int $version, string $key): ?array
    {
        $logbook = self::build($branch, $inventoryId, $refresh, $version);

        if ($logbook !== null) {
            try {
                Cache::put($key, $logbook, now()->addSeconds(self::CACHE_SECONDS));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $logbook;
    }

    /**
     * La bitácora ya armada, si sigue vigente. No consulta a Farmadoc ni la base.
     *
     * @return array<string, mixed>|null
     */
    public static function cached(int $branchId, int $inventoryId): ?array
    {
        try {
            $logbook = Cache::get(self::key($branchId, $inventoryId, self::version($branchId)));
        } catch (Throwable) {
            return null;
        }

        return is_array($logbook) && isset($logbook['product'], $logbook['events']) ? $logbook : null;
    }

    public static function version(int $branchId): int
    {
        return (int) Cache::get(self::CACHE_KEY.'.version.'.$branchId, 0);
    }

    /**
     * Deja sin efecto las bitácoras (y kardex) guardados de los productos de la sucursal.
     */
    public static function bumpVersion(int $branchId): void
    {
        Cache::forever(self::CACHE_KEY.'.version.'.$branchId, (self::version($branchId) + 1) % 1_000_000);
    }

    private static function key(int $branchId, int $inventoryId, int $version): string
    {
        return self::CACHE_KEY.'.'.$branchId.'.v'.$version.'.'.$inventoryId.'.'.(self::canSeeCosts() ? 'costos' : 'sin-costos');
    }

    /**
     * @param  array<string, mixed>  $branch
     * @return array<string, mixed>|null
     */
    private static function build(array $branch, int $inventoryId, bool $refresh, int $version): ?array
    {
        $branchId = (int) $branch['id'];
        $inventory = app(FarmadocMeneGrandeInventoryClient::class);

        // La fila de la tabla solo aporta nombre, código, principio activo y lo disponible: sale de la
        // copia guardada (aunque haya vencido) sin esperar a Farmadoc. La existencia la da el kardex.
        // Solo «Actualizar», o si nunca hubo copia, espera la copia nueva.
        $snapshot = $refresh ? null : $inventory->peek($branchId);

        if ($snapshot === null) {
            $snapshot = $inventory->snapshot($branchId);
        } elseif (! $inventory->hasFreshCopy($branchId)) {
            $inventory->queueRefresh($branchId);
        }

        $row = collect($snapshot['rows'])->first(fn (array $item): bool => (int) ($item['inventory_id'] ?? 0) === $inventoryId);

        $kardex = null;
        $kardexError = null;

        try {
            $kardex = app(FarmadocInventoryKardexClient::class)->kardex($inventoryId, $refresh, 'b'.$branchId.'v'.$version);
        } catch (FarmadocException $exception) {
            $kardexError = $exception->getMessage();
        } catch (Throwable $exception) {
            report($exception);
            $kardexError = 'Farmadoc no respondió el kardex. Intente de nuevo en unos minutos.';
        }

        // El kardex dice a qué sucursal pertenece el producto: nunca se muestra el de otra.
        if ($kardex !== null && $kardex['branch_id'] !== null && $kardex['branch_id'] !== $branchId) {
            return null;
        }

        // Sin fila en la sucursal y sin kardex que lo confirme: no hay cómo saber que es de esta sucursal.
        if ($row === null && $kardex === null) {
            return null;
        }

        return FarmadocInventoryLogbook::build(
            $branchId,
            $snapshot['branch_name'] ?? ($branch['name'] ?? null),
            $inventoryId,
            $row,
            $kardex,
            $kardexError,
            self::canSeeCosts(),
        );
    }
}
