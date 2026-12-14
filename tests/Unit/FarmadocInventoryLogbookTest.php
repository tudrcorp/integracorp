<?php

declare(strict_types=1);

use App\Services\Farmadoc\FarmadocInventoryKardexClient;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocInventoryLogbook as Logbook;

/**
 * Bitácora de Inventario TDG y actualización automática de la tabla. No arranca la aplicación ni
 * toca la base: las piezas puras se prueban directo y el cableado, leyendo el código.
 */
function logbookMovement(int $id, string $type, float $quantity, float $balance, ?string $reference, string $at, ?string $batch = null): array
{
    return [
        'id' => $id, 'type' => $type, 'type_label' => ucfirst($type), 'quantity' => $quantity, 'balance_after' => $balance,
        'unit_cost' => 2.3, 'batch_number' => $batch, 'expiry_date' => $batch ? '2029-03-31' : null, 'reference' => $reference,
        'reference_kind' => $type === 'despacho-aliado' ? 'despacho-integracorp' : null, 'notes' => null,
        'created_by' => 'api:INTEGRACORP-OPERACIONES · Ana', 'created_at' => $at,
    ];
}

it('agrupa en un evento los movimientos de un mismo documento repartidos en lotes', function (): void {
    $groups = Logbook::kardexGroups([
        logbookMovement(3, 'despacho-aliado', -1, 2, 'IC-OS1204-B72', '2026-12-09T12:21:50-04:00', 'A1'),
        logbookMovement(2, 'transferencia', 3, 3, 'TRAS-26000201', '2026-12-04T21:26:10-04:00', 'L1'),
        logbookMovement(1, 'transferencia', 2, 0, 'TRAS-26000201', '2026-12-04T21:26:10-04:00', 'L2'),
        logbookMovement(0, 'venta', -1, -2, null, '2026-12-04T21:26:10-04:00'),
    ]);

    expect($groups)->toHaveCount(3)
        ->and($groups[0]['quantity'])->toBe(-1.0)
        ->and($groups[0]['lots'])->toBe(['Lote A1 · vence 03/2029'])
        ->and($groups[1]['quantity'])->toBe(5.0)
        // El saldo del grupo es el que dejó su último movimiento.
        ->and($groups[1]['balance_after'])->toBe(3.0)
        ->and($groups[1]['lots'])->toHaveCount(2)
        ->and($groups[1]['ids'])->toBe([2, 1])
        // Sin referencia nunca se agrupa con otro.
        ->and($groups[2]['type'])->toBe('venta');
});

it('lista los comprobantes de la orden sin aceptar rutas que se salgan del disco', function (): void {
    $proofs = Logbook::proofs([
        ['file_path' => 'operation-coordination-services/direct-deliveries/2026/12/A.jpeg', 'document_types' => ['COMPROBANTE DE ENTREGA DE MEDICAMENTOS'], 'uploaded_at' => '2026-12-13 20:37:19', 'uploaded_by_name' => 'JESENIA SAEZ'],
        ['file_path' => 'ordenes/factura.pdf', 'document_types' => []],
        ['file_path' => '../../.env'],
        ['file_path' => ''],
        'basura',
    ]);

    expect($proofs)->toHaveCount(2)
        ->and($proofs[0]['name'])->toBe('COMPROBANTE DE ENTREGA DE MEDICAMENTOS')
        ->and($proofs[0]['is_image'])->toBeTrue()
        ->and($proofs[0]['uploaded_by'])->toBe('JESENIA SAEZ')
        ->and($proofs[1]['name'])->toBe('Documento')
        ->and($proofs[1]['type'])->toBe('PDF')
        ->and($proofs[1]['is_image'])->toBeFalse()
        ->and(Logbook::proofs(null))->toBe([]);
});

it('normaliza el kardex de Farmadoc y rechaza respuestas de otro producto o con forma inesperada', function (): void {
    $data = FarmadocInventoryKardexClient::normalize([
        'inventory_id' => 7338, 'product_id' => 3910, 'product_name' => "ACETAMINOFEN\u{0000} 120MG", 'branch_id' => 72,
        'quantity' => 2, 'reserved_quantity' => 0, 'movements_count' => 4, 'movements_total' => 2, 'balanced' => true, 'truncated' => false,
        'movements' => [
            logbookMovement(9, 'despacho-aliado', -1, 2, 'IC-OS1204-B72', '2026-12-09T12:21:50-04:00'),
            ['quantity' => 'mucho', 'balance_after' => 1],
            'basura',
        ],
    ], 7338);

    expect($data['product_name'])->toBe('ACETAMINOFEN 120MG')
        ->and($data['balanced'])->toBeTrue()
        ->and($data['movements'])->toHaveCount(1)
        ->and($data['movements'][0]['reference'])->toBe('IC-OS1204-B72');

    expect(fn () => FarmadocInventoryKardexClient::normalize(['inventory_id' => 1, 'movements' => []], 7338))->toThrow(FarmadocException::class)
        ->and(fn () => FarmadocInventoryKardexClient::normalize('nada', 7338))->toThrow(FarmadocException::class);
});

it('muestra cantidades y signos como se leen en Venezuela', function (): void {
    expect(Logbook::quantity(1250.0))->toBe('1.250')
        ->and(Logbook::quantity(2.5))->toBe('2,50')
        ->and(Logbook::signed(5.0))->toBe('+5')
        ->and(Logbook::signed(-3.0))->toBe('−3')
        ->and(Logbook::signed(0.0))->toBe('0');
});

it('cada movimiento confirmado por Farmadoc descarta la copia del inventario de su sucursal', function (): void {
    $read = fn (string $path): string => file_get_contents(__DIR__.'/../../'.$path);

    expect($read('app/Services/Farmadoc/FarmadocMeneGrandeInventoryClient.php'))
        ->toContain('public function invalidate(?int ...$branchIds): void')
        ->toContain("Cache::forget(self::CACHE_KEY.'.'.\$branchId);")
        ->and($read('app/Support/Farmadoc/FarmadocServiceOrderDispatch.php'))
        ->toContain('app(FarmadocMeneGrandeInventoryClient::class)->invalidate((int) $dispatch->farmadoc_branch_id);')
        ->and($read('app/Support/Farmadoc/FarmadocInventoryAdjustmentSubmitter.php'))
        ->toContain('app(FarmadocMeneGrandeInventoryClient::class)->invalidate($adjustment->branch_id);')
        ->and($read('app/Support/Farmadoc/FarmadocBranchTransferSync.php'))
        ->toContain('->invalidate($transfer->origin_branch_id, $transfer->destination_branch_id);')
        ->and($read('app/Support/Farmadoc/FarmadocTransferOrderSync.php'))
        ->toContain('->invalidate($order->destination_branch_id);')
        ->and($read('app/Filament/Operations/Pages/InventarioMeneGrande.php'))
        ->toContain("->poll('60s')")
        ->toContain("Action::make('logbook')")
        ->toContain('BitacoraInventarioTdg::urlFor($branchId, (int) $record[\'inventory_id\'])');
});

it('la bitácora y su PDF exigen el permiso propio y una sucursal habilitada', function (): void {
    $read = fn (string $path): string => file_get_contents(__DIR__.'/../../'.$path);

    expect($read('app/Support/Filament/BusinessFilamentActionPermissionRegistry.php'))
        ->toContain("public const VIEW_TDG_INVENTORY_LOGBOOK = 'bitacora-inventario-tdg';")
        ->and($read('app/Support/Farmadoc/FarmadocInventoryLogbookLoader.php'))
        ->toContain('BusinessFilamentActionPermissionRegistry::VIEW_TDG_INVENTORY_LOGBOOK')
        ->toContain('FarmadocVisibleBranches::PURPOSE_INVENTORY')
        ->toContain("\$kardex['branch_id'] !== \$branchId")
        ->and($read('app/Filament/Operations/Pages/BitacoraInventarioTdg.php'))
        ->toContain('return FarmadocInventoryLogbookLoader::canAccess();')
        ->toContain('abort_unless(static::canAccess(), 403);')
        ->and($read('app/Http/Controllers/Operations/FarmadocInventoryLogbookPdfController.php'))
        ->toContain('abort_unless(FarmadocInventoryLogbookLoader::canAccess(), 403);')
        ->toContain("SecurityAudit::log('AUDIT_TDG_INVENTORY_LOGBOOK_PDF'")
        ->and($read('routes/web.php'))
        ->toContain("->name('operations.tdg-inventory.logbook.pdf');")
        ->and($read('database/migrations/2026_12_14_150000_add_tdg_inventory_logbook_permission.php'))
        ->toContain("private const SLUG = 'bitacora-inventario-tdg';");
});

it('«Ver» muestra un spinner al abrir y precarga la página completa al pasar el mouse', function (): void {
    $read = fn (string $path): string => file_get_contents(__DIR__.'/../../'.$path);

    expect($read('app/Filament/Operations/Pages/InventarioMeneGrande.php'))
        ->toContain('->extraAttributes(fn (array $record): array => $this->logbookButtonAttributes($record))')
        ->toContain("'wire:navigate.hover' => '',")
        ->toContain("'x-on:click.capture' =>")
        ->toContain("\$el.classList.add('tdg-opening')")
        ->and($read('app/Providers/Filament/OperationsPanelProvider.php'))
        // Sin esta excepción Filament pone su propio wire:navigate (sin precarga) y gana sobre el nuestro.
        ->toContain("->spaUrlExceptions(fn (): array => ['*/operations/inventario-tdg/bitacora*'])")
        ->and($read('app/Filament/Operations/Pages/BitacoraInventarioTdg.php'))
        ->toContain("request()->hasHeader('X-Livewire-Navigate')")
        ->and($read('resources/views/filament/operations/pages/inventario-mene-grande.blade.php'))
        ->toContain('.tdg-logbook-open.tdg-opening::before')
        ->toContain("document.addEventListener('livewire:navigated', reset);");
});

it('la bitácora armada se guarda por versión de sucursal y un movimiento confirmado la descarta', function (): void {
    $read = fn (string $path): string => file_get_contents(__DIR__.'/../../'.$path);

    expect($read('app/Support/Farmadoc/FarmadocInventoryLogbookLoader.php'))
        ->toContain('public const CACHE_SECONDS = 120;')
        // La fila sale de la copia guardada: la bitácora no espera a Farmadoc por ella ni por las sucursales.
        ->toContain('$snapshot = $refresh ? null : $inventory->peek($branchId);')
        ->toContain("->listForDisplay()['branches']")
        ->toContain("Cache::lock(\$key.'.lock', 25)->block(20,")
        ->toContain("->kardex(\$inventoryId, \$refresh, 'b'.\$branchId.'v'.\$version)")
        ->toContain("(self::canSeeCosts() ? 'costos' : 'sin-costos')")
        ->and($read('app/Services/Farmadoc/FarmadocMeneGrandeInventoryClient.php'))
        ->toContain('FarmadocInventoryLogbookLoader::bumpVersion($branchId);')
        ->and($read('app/Services/Farmadoc/FarmadocInventoryKardexClient.php'))
        ->toContain("Cache::get(\$key.'.error')")
        ->toContain('in_array($response[\'status\'], [403, 404], true) ? self::ERROR_CACHE_SECONDS : self::FAILURE_CACHE_SECONDS');
});

it('la bitácora abre al instante con esqueleto y filtra en el navegador', function (): void {
    $read = fn (string $path): string => file_get_contents(__DIR__.'/../../'.$path);

    expect($read('app/Filament/Operations/Pages/BitacoraInventarioTdg.php'))
        ->toContain('FarmadocInventoryLogbookLoader::cached($branchId, $inventoryId) !== null')
        ->toContain('public function loadLogbook(): void')
        ->toContain("->alpineClickHandler(\"\\\$dispatch('tdg-logbook-pdf')\")")
        ->and($read('resources/views/filament/operations/pages/bitacora-inventario-tdg.blade.php'))
        ->toContain('wire:init="loadLogbook"')
        ->toContain('x-on:tdg-logbook-pdf.window="pdf()"')
        ->toContain("url.searchParams.set('tipo', this.kind)")
        ->toContain('x-model="from"')
        ->not->toContain('wire:model.live="from"');
});

it('el aviso «Actualizando con Farmadoc…» solo aparece mientras se actualiza', function (): void {
    $view = file_get_contents(__DIR__.'/../../resources/views/filament/operations/pages/bitacora-inventario-tdg.blade.php');

    expect($view)
        ->toContain('<span wire:loading.inline-flex wire:target="mountAction,refreshLogbook" style="gap: 6px; align-items: center">')
        // Un display en línea le gana al estilo con que Livewire oculta wire:loading: quedaría fijo.
        ->not->toMatch('/wire:loading[^>]*style="[^"]*display:/');
});
