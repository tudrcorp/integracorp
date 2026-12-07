<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocBranchTransfers\Pages;

use App\Filament\Operations\Resources\FarmadocBranchTransfers\FarmadocBranchTransferResource;
use App\Models\FarmadocBranchTransfer;
use App\Services\Farmadoc\FarmadocBranchTransfersClient;
use App\Support\Farmadoc\FarmadocBranchTransferSubmitter;
use App\Support\Farmadoc\FarmadocBranchTransferSync;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Detalle de un traslado entre sucursales: lo solicitado, lo que tiene hoy el traslado en Farmadoc y
 * la bitácora de estados. La aprobación es de Farmadoc; aquí solo se consulta (y se reintenta el envío
 * si Farmadoc no confirmó la recepción).
 */
class ViewFarmadocBranchTransfer extends ViewRecord
{
    protected static string $resource = FarmadocBranchTransferResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $this->syncNow(force: false, quiet: true);
    }

    public function getTitle(): string|Htmlable
    {
        return 'Traslado '.$this->transfer()->transfer_number;
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->transfer()->routeLabel().'. '.$this->transfer()->nextStep();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('retrySend')
                ->label('Reintentar envío')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('warning')
                ->visible(fn (): bool => $this->transfer()->status === FarmadocBranchTransfer::STATUS_SENDING)
                ->action(function (): void {
                    abort_unless(FarmadocBranchTransferResource::canAccess(), 403);

                    $error = FarmadocBranchTransferSubmitter::send($this->transfer(), app(FarmadocBranchTransfersClient::class));
                    $this->reload();

                    $error === null
                        ? Notification::make()->title('Traslado enviado')->body('Farmadoc ya lo recibió y queda por aprobar.')->success()->send()
                        : Notification::make()->title('No se pudo enviar')->body($error)->danger()->send();
                }),
            Action::make('refreshStatus')
                ->label('Actualizar')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->visible(fn (): bool => ! in_array($this->transfer()->status, [FarmadocBranchTransfer::STATUS_SENDING, FarmadocBranchTransfer::STATUS_REJECTED], true))
                ->action(function (): void {
                    if (! Cache::add('farmadoc-branch-transfer-refresh:'.Auth::id().':'.$this->transfer()->getKey(), true, 10)) {
                        Notification::make()->title('Espere unos segundos')->warning()->send();

                        return;
                    }

                    $this->syncNow(force: true, quiet: false);
                }),
        ];
    }

    private function syncNow(bool $force, bool $quiet): void
    {
        $error = FarmadocBranchTransferSync::refresh($this->transfer(), app(FarmadocBranchTransfersClient::class), $force);
        $this->reload();

        if ($quiet) {
            return;
        }

        $error === null
            ? Notification::make()->title('Estado actualizado')->success()->send()
            : Notification::make()->title('No se pudo actualizar')->body($error)->danger()->send();
    }

    private function reload(): void
    {
        $this->record = $this->transfer()->fresh() ?? $this->transfer();
    }

    private function transfer(): FarmadocBranchTransfer
    {
        /** @var FarmadocBranchTransfer */
        return $this->getRecord();
    }
}
