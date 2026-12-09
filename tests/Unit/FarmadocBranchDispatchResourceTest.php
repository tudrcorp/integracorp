<?php

declare(strict_types=1);

use App\Filament\Operations\Resources\FarmadocBranchDispatches\FarmadocBranchDispatchResource;
use App\Models\FarmadocBranchDispatch;
use App\Support\Farmadoc\FarmadocServiceOrderDispatch;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use App\Support\Filament\DepartmentNavigationPermissionRegistry;

uses(Tests\TestCase::class);

/**
 * «Descuentos Inventario TDG» (Operaciones): solo lectura, con permiso de menú propio y reintento con
 * permiso de acción. No escribe en la base: los modelos se arman en memoria.
 */
it('resume por medicamento lo pedido, lo descontado y lo que faltó', function (): void {
    $dispatch = new FarmadocBranchDispatch([
        'status' => FarmadocBranchDispatch::STATUS_APPLIED,
        'lines' => [
            ['medication_id' => 10, 'inventory_id' => 7247, 'product_id' => 3904, 'name' => 'ADUANTAS 20MG', 'quantity' => 5],
            ['medication_id' => 11, 'inventory_id' => 7248, 'product_id' => null, 'name' => 'LOSARTAN 50MG', 'quantity' => 2],
        ],
        'result' => [
            ['line_reference' => '10', 'dispatched' => 3, 'shortfall' => 2, 'available_before' => 3, 'status' => 'parcial'],
            ['line_reference' => '11', 'dispatched' => 2, 'shortfall' => 0, 'available_before' => 9, 'status' => 'despachado'],
        ],
    ]);

    expect($dispatch->lineSummaries()[0])->toMatchArray(['name' => 'ADUANTAS 20MG', 'requested' => 5, 'dispatched' => 3.0, 'shortfall' => 2.0, 'status' => 'parcial'])
        ->and($dispatch->totals())->toBe(['requested' => 7, 'dispatched' => 5.0, 'shortfall' => 2.0])
        ->and(FarmadocBranchDispatch::lineStatusLabel('parcial'))->toBe('Descontado parcial');
});

it('mientras no se aplica no inventa lo descontado', function (): void {
    $dispatch = new FarmadocBranchDispatch([
        'status' => FarmadocBranchDispatch::STATUS_FAILED,
        'lines' => [['medication_id' => 10, 'inventory_id' => 7247, 'product_id' => 3904, 'name' => 'ADUANTAS 20MG', 'quantity' => 3]],
    ]);

    expect($dispatch->totals())->toBe(['requested' => 3, 'dispatched' => null, 'shortfall' => null]);
});

it('solo se reintenta lo fallido o lo trabado en cola, nunca lo aplicado', function (): void {
    $failed = new FarmadocBranchDispatch(['status' => FarmadocBranchDispatch::STATUS_FAILED]);
    $recent = new FarmadocBranchDispatch(['status' => FarmadocBranchDispatch::STATUS_PENDING]);
    $recent->updated_at = now();
    $stuck = new FarmadocBranchDispatch(['status' => FarmadocBranchDispatch::STATUS_PENDING]);
    $stuck->updated_at = now()->subMinutes(FarmadocServiceOrderDispatch::RETRY_COOLDOWN_MINUTES + 1);
    $applied = new FarmadocBranchDispatch(['status' => FarmadocBranchDispatch::STATUS_APPLIED]);

    expect(FarmadocServiceOrderDispatch::canRetry($failed))->toBeTrue()
        ->and(FarmadocServiceOrderDispatch::canRetry($recent))->toBeFalse()
        ->and(FarmadocServiceOrderDispatch::canRetry($stuck))->toBeTrue()
        ->and(FarmadocServiceOrderDispatch::canRetry($applied))->toBeFalse();
});

it('es de solo lectura y tiene permiso de menú y de acción propios', function (): void {
    $registry = (string) file_get_contents(dirname(__DIR__, 2).'/app/Support/Filament/DepartmentNavigationPermissionRegistry.php');

    expect(FarmadocBranchDispatchResource::canCreate())->toBeFalse()
        ->and($registry)->toContain("FarmadocBranchDispatchResource::class => ['descuentos-inventario-tdg']")
        ->and(BusinessFilamentActionPermissionRegistry::all())->toHaveKey(BusinessFilamentActionPermissionRegistry::RETRY_INVENTORY_DISPATCHES)
        ->and(class_exists(DepartmentNavigationPermissionRegistry::class))->toBeTrue();
});
