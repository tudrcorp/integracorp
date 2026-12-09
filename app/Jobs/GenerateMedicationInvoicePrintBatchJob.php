<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use App\Support\Operations\MedicationInvoiceBatchPrint;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Arma en cola un lote grande de facturas para imprimir y avisa en la campana con el botón para
 * abrirlo. Corre como el usuario que lo pidió: solo entran las facturas que ese usuario ve.
 */
class GenerateMedicationInvoicePrintBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    /**
     * @param  list<int>  $invoiceIds
     */
    public function __construct(
        public int $userId,
        public array $invoiceIds,
    ) {}

    public function handle(): void
    {
        $user = User::query()->find($this->userId);

        if (! $user instanceof User) {
            return;
        }

        Auth::setUser($user);

        try {
            $batch = MedicationInvoiceBatchPrint::build($this->invoiceIds, $user);
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('No se pudo preparar la impresión')
                ->body('Las facturas no se prepararon: '.$exception->getMessage())
                ->danger()
                ->sendToDatabase($user);

            return;
        }

        Notification::make()
            ->title('Facturas listas para imprimir')
            ->body($batch['count'].' factura(s), '.MedicationInvoiceBatchPrint::COPIES.' copias de cada una, en un solo documento.'.($batch['skipped'] > 0 ? ' Se omitieron '.$batch['skipped'].' (anuladas o fuera de su alcance).' : '').' El enlace vence en '.MedicationInvoiceBatchPrint::TTL_MINUTES.' minutos.')
            ->icon(Heroicon::OutlinedPrinter)
            ->success()
            ->actions([
                Action::make('openPrintBatch')
                    ->label('Abrir e imprimir')
                    ->button()
                    ->url(MedicationInvoiceBatchPrint::printUrl($batch['token']), shouldOpenInNewTab: true),
            ])
            ->sendToDatabase($user);
    }
}
