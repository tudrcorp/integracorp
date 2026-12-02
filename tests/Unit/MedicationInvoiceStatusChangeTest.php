<?php

declare(strict_types=1);

use App\Filament\Operations\Resources\OperationMedicationInvoices\Pages\ListOperationMedicationInvoices;
use App\Models\OperationMedicationInvoice as Invoice;
use App\Models\User;
use App\Support\Operations\MedicationInvoiceException;
use App\Support\Operations\MedicationInvoiceStatusChange;

uses(Tests\TestCase::class);

/**
 * Cambio masivo de estado de facturas a pacientes (solo SUPERADMIN), estado «Facturada» y pestañas por estado.
 * Solo lee: no escribe en la base.
 */
it('permite solo los cambios con proceso propio y nunca desanula', function (?string $current, string $target, bool $hasNumber, bool $allowed): void {
    expect(MedicationInvoiceStatusChange::blocker($current, $target, $hasNumber) === null)->toBe($allowed);
})->with([
    'pendiente → facturada (con N.º)' => [Invoice::STATUS_PENDING_PAYMENT, Invoice::STATUS_INVOICED, true, true],
    'pendiente → facturada (sin N.º)' => [Invoice::STATUS_PENDING_PAYMENT, Invoice::STATUS_INVOICED, false, false],
    'pendiente → cobrada' => [Invoice::STATUS_PENDING_PAYMENT, Invoice::STATUS_PAID, true, true],
    'pendiente → anulada' => [Invoice::STATUS_PENDING_PAYMENT, Invoice::STATUS_ANNULLED, true, true],
    'facturada → cobrada' => [Invoice::STATUS_INVOICED, Invoice::STATUS_PAID, true, true],
    'facturada → anulada' => [Invoice::STATUS_INVOICED, Invoice::STATUS_ANNULLED, true, true],
    'facturada → pendiente (quitar la marca)' => [Invoice::STATUS_INVOICED, Invoice::STATUS_PENDING_PAYMENT, true, true],
    'cobrada → deshacer el pago' => [Invoice::STATUS_PAID, MedicationInvoiceStatusChange::REVERT_PAYMENT, true, true],
    'cobrada → pendiente directo' => [Invoice::STATUS_PAID, Invoice::STATUS_PENDING_PAYMENT, true, false],
    'cobrada → facturada' => [Invoice::STATUS_PAID, Invoice::STATUS_INVOICED, true, false],
    'cobrada → anulada' => [Invoice::STATUS_PAID, Invoice::STATUS_ANNULLED, true, false],
    'pendiente → deshacer el pago' => [Invoice::STATUS_PENDING_PAYMENT, MedicationInvoiceStatusChange::REVERT_PAYMENT, true, false],
    'anulada → pendiente' => [Invoice::STATUS_ANNULLED, Invoice::STATUS_PENDING_PAYMENT, true, false],
    'anulada → facturada' => [Invoice::STATUS_ANNULLED, Invoice::STATUS_INVOICED, true, false],
    'anulada → cobrada' => [Invoice::STATUS_ANNULLED, Invoice::STATUS_PAID, true, false],
    'mismo estado' => [Invoice::STATUS_INVOICED, Invoice::STATUS_INVOICED, true, false],
]);

it('explica por qué se omite una factura', function (): void {
    expect(MedicationInvoiceStatusChange::blocker(Invoice::STATUS_PAID, Invoice::STATUS_ANNULLED))->toContain('primero deshaga el pago')
        ->and(MedicationInvoiceStatusChange::blocker(Invoice::STATUS_PENDING_PAYMENT, Invoice::STATUS_INVOICED, false))->toContain('N.º de factura')
        ->and(MedicationInvoiceStatusChange::blocker(Invoice::STATUS_PAID, Invoice::STATUS_PENDING_PAYMENT))->toContain('Deshacer el pago')
        ->and(MedicationInvoiceStatusChange::blocker(Invoice::STATUS_ANNULLED, Invoice::STATUS_PENDING_PAYMENT))->toContain('anulada')
        ->and(MedicationInvoiceStatusChange::blocker(Invoice::STATUS_PENDING_PAYMENT, Invoice::STATUS_PENDING_PAYMENT))->toContain('ya está');
});

it('solo el SUPERADMIN puede cambiar estados en masa, también desde el servicio', function (): void {
    $super = (new User)->forceFill(['name' => 'S', 'email' => 's@tudrencasa.com', 'status' => 'ACTIVO', 'departament' => ['SUPERADMIN', 'OPERACIONES']]);
    $analyst = (new User)->forceFill(['name' => 'A', 'email' => 'a@tudrencasa.com', 'status' => 'ACTIVO', 'departament' => ['OPERACIONES']]);

    expect(MedicationInvoiceStatusChange::canChange($super))->toBeTrue()
        ->and(MedicationInvoiceStatusChange::canChange($analyst))->toBeFalse();

    expect(fn () => MedicationInvoiceStatusChange::changeMany([1], Invoice::STATUS_PAID, [], $analyst))
        ->toThrow(MedicationInvoiceException::class);
});

it('la tabla registra la acción masiva y la lista tiene pestañas por estado', function (): void {
    $table = file_get_contents(app_path('Filament/Operations/Resources/OperationMedicationInvoices/Tables/OperationMedicationInvoicesTable.php'));
    $action = file_get_contents(app_path('Filament/Operations/Resources/OperationMedicationInvoices/Actions/ChangeMedicationInvoicesStatusBulkAction.php'));

    expect($table)->toContain('ChangeMedicationInvoicesStatusBulkAction::make()')
        ->and($action)->toContain('->visible(fn (): bool => MedicationInvoiceStatusChange::canChange())')
        ->and($action)->toContain('if (! MedicationInvoiceStatusChange::canChange())')
        ->and(array_keys((new ListOperationMedicationInvoices)->getTabs()))->toBe(['all', 'pending', 'invoiced', 'paid', 'annulled']);
});

it('una factura emitida al cliente ya no cambia de responsable y se cobra o anula como pendiente', function (): void {
    $invoiced = (new Invoice)->forceFill(['status' => Invoice::STATUS_INVOICED, 'invoiced_at' => now(), 'operation_coordination_service_id' => 1]);
    $paidAfter = (new Invoice)->forceFill(['status' => Invoice::STATUS_PAID, 'invoiced_at' => now(), 'operation_coordination_service_id' => 1]);
    $pending = (new Invoice)->forceFill(['status' => Invoice::STATUS_PENDING_PAYMENT, 'operation_coordination_service_id' => 1]);

    expect($invoiced->isCollectable())->toBeTrue()
        ->and($pending->isCollectable())->toBeTrue()
        ->and($paidAfter->isCollectable())->toBeFalse()
        ->and(App\Support\Operations\MedicationInvoicePayerChange::isChangeable($invoiced))->toBeFalse()
        ->and(App\Support\Operations\MedicationInvoicePayerChange::isChangeable($paidAfter))->toBeFalse()
        ->and(App\Support\Operations\MedicationInvoicePayerChange::isChangeable($pending))->toBeTrue()
        ->and(App\Support\Operations\MedicationInvoiceLifecycle::statusLabel(Invoice::STATUS_INVOICED))->toBe('Facturada')
        ->and(App\Support\Operations\MedicationInvoiceLifecycle::statusColor(Invoice::STATUS_INVOICED))->toBe('info');
});

it('el permiso para marcar facturada existe en Operaciones', function (): void {
    expect(App\Support\Filament\BusinessFilamentActionPermissionRegistry::modulesForSlug(App\Support\Filament\BusinessFilamentActionPermissionRegistry::MARK_MEDICATION_INVOICE_INVOICED))->toBe(['OPERACIONES']);
});
