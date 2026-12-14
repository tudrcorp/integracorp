<?php

declare(strict_types=1);

namespace App\Support\Farmadoc;

use App\Filament\Operations\Pages\InventarioMeneGrande;
use App\Services\Farmadoc\FarmadocBranchesClient;
use App\Services\Farmadoc\FarmadocInventoryKardexClient;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use Throwable;

/**
 * Carga la bitácora de un producto de Inventario TDG. La usan la pantalla y el PDF, así que los
 * dos muestran exactamente lo mismo y aplican las mismas reglas de acceso:
 *
 * - El analista necesita Inventario TDG y el permiso «Bitácora de inventario TDG».
 * - La sucursal tiene que ser una de las que Farmadoc habilitó para IntegraCorp.
 * - El kardex sale de Farmadoc; si no responde (o falta su permiso), la bitácora se arma igual con
 *   lo de IntegraCorp y lo avisa.
 */
final class FarmadocInventoryLogbookLoader
{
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

        return FarmadocVisibleBranches::find(app(FarmadocBranchesClient::class)->list()['branches'], $id, FarmadocVisibleBranches::PURPOSE_INVENTORY);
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
        }

        $snapshot = $inventory->snapshot($branchId);
        $row = collect($snapshot['rows'])->first(fn (array $item): bool => (int) ($item['inventory_id'] ?? 0) === $inventoryId);

        $kardex = null;
        $kardexError = null;

        try {
            $kardex = app(FarmadocInventoryKardexClient::class)->kardex($inventoryId, $refresh);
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
