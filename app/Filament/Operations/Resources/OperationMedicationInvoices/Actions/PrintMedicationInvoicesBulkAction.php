<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\OperationMedicationInvoices\Actions;

use App\Jobs\GenerateMedicationInvoicePrintBatchJob;
use App\Models\User;
use App\Support\Operations\MedicationInvoiceBatchPrint;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * «Imprimir seleccionadas»: une las facturas marcadas en un solo PDF y abre la ventana de
 * impresión. Lotes chicos al instante; los grandes en cola con aviso en la campana.
 */
final class PrintMedicationInvoicesBulkAction
{
    public static function make(): BulkAction
    {
        return BulkAction::make('print_medication_invoices')
            ->label('Imprimir seleccionadas')
            ->icon(Heroicon::OutlinedPrinter)
            ->color('gray')
            ->visible(fn (): bool => MedicationInvoiceBatchPrint::allows())
            ->fetchSelectedRecords(false)
            ->requiresConfirmation()
            ->modalHeading('Imprimir facturas seleccionadas')
            ->modalDescription('Se arma un solo documento con todas, en orden de número, y cada factura sale '.MedicationInvoiceBatchPrint::COPIES.' veces seguidas. Se abre la ventana de impresión: elija la impresora una vez. Las anuladas no se imprimen. Máximo '.MedicationInvoiceBatchPrint::MAX_PER_BATCH.' facturas por lote.')
            ->modalIcon(Heroicon::OutlinedPrinter)
            ->modalIconColor('primary')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Preparar e imprimir')
            ->deselectRecordsAfterCompletion()
            ->action(function (BulkAction $action, mixed $livewire): void {
                $user = Auth::user();

                if (! $user instanceof User || ! MedicationInvoiceBatchPrint::allows()) {
                    Notification::make()->title('Sin permiso')->body('No tiene permiso para imprimir facturas a pacientes.')->danger()->send();

                    return;
                }

                $ids = $action->getSelectedRecordsQuery()
                    ->limit(MedicationInvoiceBatchPrint::MAX_PER_BATCH + 1)
                    ->pluck('operation_medication_invoices.id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();

                if (count($ids) > MedicationInvoiceBatchPrint::MAX_PER_BATCH) {
                    Notification::make()->title('Demasiadas facturas')->body('Seleccione hasta '.MedicationInvoiceBatchPrint::MAX_PER_BATCH.' facturas por lote.')->warning()->send();

                    return;
                }

                $printable = MedicationInvoiceBatchPrint::printableQuery($ids)->count();

                if ($printable === 0) {
                    Notification::make()->title('Nada para imprimir')->body('Las facturas seleccionadas están anuladas; las anuladas no se imprimen.')->warning()->send();

                    return;
                }

                if ($printable > MedicationInvoiceBatchPrint::SYNC_LIMIT) {
                    GenerateMedicationInvoicePrintBatchJob::dispatch((int) $user->getKey(), $ids);

                    Notification::make()
                        ->title('Preparando '.$printable.' facturas')
                        ->body('Le avisamos en la campana 🔔 con el botón para imprimir en cuanto estén listas (unos segundos o minutos según la cantidad).')
                        ->info()
                        ->send();

                    return;
                }

                try {
                    $batch = MedicationInvoiceBatchPrint::build($ids, $user);
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->title('No se pudo preparar la impresión')->body($exception->getMessage())->danger()->send();

                    return;
                }

                $url = MedicationInvoiceBatchPrint::printUrl($batch['token']);

                // Abre la pestaña de impresión; si el navegador la bloquea, queda el botón.
                if (is_object($livewire) && method_exists($livewire, 'js')) {
                    $livewire->js('window.open('.json_encode($url).', "_blank")');
                }

                Notification::make()
                    ->title($batch['count'].' factura(s) × '.MedicationInvoiceBatchPrint::COPIES.' copias listas para imprimir')
                    ->body(($batch['skipped'] > 0 ? 'Se omitieron '.$batch['skipped'].' anulada(s). ' : '').'Si la pestaña de impresión no se abrió, use el botón.')
                    ->icon(Heroicon::OutlinedPrinter)
                    ->success()
                    ->persistent()
                    ->actions([
                        Action::make('openPrintBatch')
                            ->label('Abrir e imprimir')
                            ->button()
                            ->url($url, shouldOpenInNewTab: true),
                    ])
                    ->send();
            });
    }
}
