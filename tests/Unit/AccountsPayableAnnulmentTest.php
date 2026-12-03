<?php

declare(strict_types=1);

use App\Enums\StatusCuentaPorPagar;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry as Registry;
use App\Support\Operations\AccountsPayableAnnulment;

/**
 * Anulación de cuentas por pagar (Operaciones). Sin base de datos.
 */
it('«Anulada» es un estatus propio y no se confunde con el alias histórico «CANCELADA» (= Pagada)', function (): void {
    expect(StatusCuentaPorPagar::fromStored('ANULADA'))->toBe(StatusCuentaPorPagar::Anulada)
        ->and(StatusCuentaPorPagar::fromStored('anulado'))->toBe(StatusCuentaPorPagar::Anulada)
        ->and(StatusCuentaPorPagar::fromStored('CANCELADA'))->toBe(StatusCuentaPorPagar::Pagada)
        ->and(StatusCuentaPorPagar::Anulada->requiresPaymentDetails())->toBeFalse()
        ->and(StatusCuentaPorPagar::options())->toHaveKey('ANULADA')
        ->and(StatusCuentaPorPagar::selectableOptions())->not->toHaveKey('ANULADA');
});

it('exige una nota de al menos 15 caracteres', function (): void {
    expect(fn () => AccountsPayableAnnulment::validReason('  corta '))->toThrow(RuntimeException::class)
        ->and(AccountsPayableAnnulment::validReason("  Factura   con monto errado  "))->toBe('Factura con monto errado');
});

it('las piezas quedan conectadas: permiso de Operaciones y las cuentas anuladas fuera de lo vigente', function (): void {
    $root = dirname(__DIR__, 2);
    $read = fn (string $path): string => (string) file_get_contents($root.'/'.$path);

    expect(Registry::all()[Registry::ANNUL_ACCOUNTS_PAYABLE]['modules'] ?? null)->toBe(['OPERACIONES'])
        ->and($read('app/Support/Operations/ServiceOrderAccountsPayableRegistrar.php'))->toContain('OperationAccountsPayable::currentForOrder(')
        ->and($read('app/Support/Administration/FiscalBooks/FiscalPurchasesPayableImport.php'))->toContain('->notAnnulled()')
        ->and($read('app/Support/Operations/ProviderPendingWork.php'))->toContain('->notAnnulled()')
        ->and($read('app/Support/Operations/ServiceOrderBulkInvoice.php'))->toContain('->notAnnulled()')
        ->and($read('app/Support/Operations/AccountsPayablePaymentReceiptRegistrar.php'))->toContain('No se registra pago en facturas anuladas')
        ->and($read('app/Support/Operations/CashPayments/CashPaymentService.php'))->toContain('está anulada')
        ->and($read('app/Filament/Operations/Resources/OperationAccountsPayables/OperationAccountsPayableResource.php'))->toContain('$record->isAnnulled()')
        ->and($read('app/Filament/Operations/Resources/OperationAccountsPayables/Tables/OperationAccountsPayablesTable.php'))->toContain('AccountsPayableAnnulmentActions::annul()')
        ->and($read('app/Filament/Operations/Resources/OperationAccountsPayables/Pages/ViewOperationAccountsPayable.php'))->toContain('AccountsPayableAnnulmentActions::revert()');
});
