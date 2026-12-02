<?php

declare(strict_types=1);

use App\Filament\Operations\Resources\OperationMedicationInvoices\Pages\ListOperationMedicationInvoices;
use App\Models\OperationMedicationInvoice as Invoice;
use App\Models\User;
use App\Support\Operations\MedicationInvoiceException;
use App\Support\Operations\MedicationInvoiceStatusChange;

uses(Tests\TestCase::class);

/**
 * Cambio masivo de estado de facturas a pacientes (solo SUPERADMIN) y pestañas por estado.
 * Solo lee: no escribe en la base.
 */
it('permite solo los cambios con proceso propio y nunca desanula', function (?string $current, string $target, bool $allowed): void {
    expect(MedicationInvoiceStatusChange::blocker($current, $target) === null)->toBe($allowed);
})->with([
    'pendiente → cobrada' => [Invoice::STATUS_PENDING_PAYMENT, Invoice::STATUS_PAID, true],
    'pendiente → anulada' => [Invoice::STATUS_PENDING_PAYMENT, Invoice::STATUS_ANNULLED, true],
    'cobrada → pendiente (deshacer pago)' => [Invoice::STATUS_PAID, Invoice::STATUS_PENDING_PAYMENT, true],
    'cobrada → anulada' => [Invoice::STATUS_PAID, Invoice::STATUS_ANNULLED, false],
    'anulada → pendiente' => [Invoice::STATUS_ANNULLED, Invoice::STATUS_PENDING_PAYMENT, false],
    'anulada → cobrada' => [Invoice::STATUS_ANNULLED, Invoice::STATUS_PAID, false],
    'mismo estado' => [Invoice::STATUS_PAID, Invoice::STATUS_PAID, false],
]);

it('explica por qué se omite una factura', function (): void {
    expect(MedicationInvoiceStatusChange::blocker(Invoice::STATUS_PAID, Invoice::STATUS_ANNULLED))->toContain('primero deshaga el pago')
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
        ->and(array_keys((new ListOperationMedicationInvoices)->getTabs()))->toBe(['all', 'pending', 'paid', 'annulled']);
});
