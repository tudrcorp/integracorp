<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocInventoryAdjustments\Pages;

use App\Filament\Operations\Resources\FarmadocInventoryAdjustments\FarmadocInventoryAdjustmentResource;
use App\Models\FarmadocInventoryAdjustment;
use App\Services\Farmadoc\FarmadocInventoryAdjustmentsClient;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentSubmitter;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Detalle de un ajuste de inventario: lo ajustado, la existencia antes y después y la bitácora. Si
 * Farmadoc no confirmó, se reintenta el envío (sin aplicarlo dos veces).
 */
class ViewFarmadocInventoryAdjustment extends ViewRecord
{
    protected static string $resource = FarmadocInventoryAdjustmentResource::class;

    public function getTitle(): string|Htmlable
    {
        return 'Ajuste '.$this->adjustment()->adjustment_number;
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->adjustment()->branch_name.'. '.$this->adjustment()->nextStep();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('retrySend')
                ->label('Reintentar envío')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('warning')
                ->visible(fn (): bool => $this->adjustment()->status === FarmadocInventoryAdjustment::STATUS_SENDING)
                ->requiresConfirmation()
                ->modalDescription('Se vuelve a enviar a Farmadoc con el mismo número: si ya lo había aplicado, no lo aplica otra vez.')
                ->action(function (): void {
                    abort_unless(FarmadocInventoryAdjustmentResource::canAccess(), 403);

                    $error = FarmadocInventoryAdjustmentSubmitter::send($this->adjustment(), app(FarmadocInventoryAdjustmentsClient::class));
                    $this->record = $this->adjustment()->fresh() ?? $this->adjustment();

                    $error === null
                        ? Notification::make()->title('Ajuste aplicado')->body('Farmadoc confirmó el ajuste.')->success()->send()
                        : Notification::make()->title('No se pudo aplicar')->body($error)->danger()->send();
                }),
        ];
    }

    private function adjustment(): FarmadocInventoryAdjustment
    {
        /** @var FarmadocInventoryAdjustment */
        return $this->getRecord();
    }
}
