<?php

declare(strict_types=1);

/**
 * Facturas a pacientes: los botones de cada fila no deben consultar la base por factura.
 * Antes «Ver PDF», «Enviar por correo» y «Enviar por WhatsApp» verificaban el alcance de cada
 * factura (~27 consultas por fila en cada carga y tras cada acción). Las filas ya vienen del
 * recurso filtradas por el alcance del usuario; el enlace directo del PDF sí verifica cada factura.
 */
it('los botones de la fila no verifican el alcance factura por factura', function (): void {
    $actions = (string) file_get_contents(dirname(__DIR__, 2).'/app/Filament/Operations/Resources/OperationMedicationInvoices/Actions/MedicationInvoiceActions.php');
    $controller = (string) file_get_contents(dirname(__DIR__, 2).'/app/Http/Controllers/MedicationInvoicePdfController.php');

    expect($actions)->not->toContain('MedicationInvoicePdfController::userCanView(')
        ->toContain('MedicationInvoicePdfController::userCanViewListed()')
        ->and($controller)->toContain('if (! self::userCanView($invoice))');
});

it('la fecha de emisión tiene índice propio para el orden de la tabla y el reporte', function (): void {
    expect((string) file_get_contents(dirname(__DIR__, 2).'/database/migrations/2026_12_09_160000_add_issued_at_index_to_operation_medication_invoices_table.php'))
        ->toContain("'omi_issued_at_idx'");
});

it('la tabla carga diferida: la página se pinta antes que las filas', function (): void {
    expect((string) file_get_contents(dirname(__DIR__, 2).'/app/Filament/Operations/Resources/OperationMedicationInvoices/Tables/OperationMedicationInvoicesTable.php'))
        ->toContain('->deferLoading()');
});
