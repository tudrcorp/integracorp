<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocBranchDispatches\Actions;

use App\Filament\Operations\Resources\FarmadocBranchDispatches\FarmadocBranchDispatchResource;
use App\Models\FarmadocBranchDispatch;
use App\Support\Farmadoc\FarmadocServiceOrderDispatch;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * «Reintentar» un descuento que no llegó a Farmadoc. El permiso se exige también al ejecutar.
 * Es seguro: Farmadoc nunca descuenta dos veces la misma referencia.
 */
final class FarmadocBranchDispatchActions
{
    public static function canRetry(): bool
    {
        return FarmadocBranchDispatchResource::canAccess()
            && BusinessFilamentActionAccess::userCan(BusinessFilamentActionPermissionRegistry::RETRY_INVENTORY_DISPATCHES);
    }

    public static function retry(): Action
    {
        return Action::make('retry_farmadoc_branch_dispatch')
            ->label('Reintentar')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->visible(fn (FarmadocBranchDispatch $record): bool => self::canRetry() && FarmadocServiceOrderDispatch::canRetry($record))
            ->requiresConfirmation()
            ->modalHeading(fn (FarmadocBranchDispatch $record): string => 'Reintentar el descuento '.$record->reference)
            ->modalDescription(fn (FarmadocBranchDispatch $record): string => 'Se vuelve a enviar a Farmadoc ('.($record->farmadoc_branch_name ?: 'sucursal '.$record->farmadoc_branch_id).'). No descuenta dos veces.'
                .(filled($record->last_error) ? ' Último error: '.$record->last_error : ''))
            ->modalSubmitActionLabel('Reintentar')
            ->action(function (FarmadocBranchDispatch $record, Action $action): void {
                self::authorize($action);
                self::notify([FarmadocServiceOrderDispatch::retry((int) $record->getKey(), self::actorName())]);
            });
    }

    public static function retryBulk(): BulkAction
    {
        return BulkAction::make('retry_farmadoc_branch_dispatches')
            ->label('Reintentar seleccionados')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->visible(fn (): bool => self::canRetry())
            ->requiresConfirmation()
            ->modalHeading('Reintentar los descuentos seleccionados')
            ->modalDescription('Solo se reenvían los fallidos (o los que llevan más de '.FarmadocServiceOrderDispatch::RETRY_COOLDOWN_MINUTES.' minutos en cola). Los aplicados no se tocan.')
            ->modalSubmitActionLabel('Reintentar')
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, BulkAction $action): void {
                self::authorize($action);

                $results = $records
                    ->take(200)
                    ->map(fn (FarmadocBranchDispatch $record): string => FarmadocServiceOrderDispatch::retry((int) $record->getKey(), self::actorName()))
                    ->all();

                self::notify($results);
            });
    }

    private static function authorize(Action $action): void
    {
        if (! self::canRetry()) {
            Notification::make()->title('Sin permiso')->body('No tiene permiso para reintentar descuentos del Inventario TDG.')->danger()->send();
            $action->halt();
        }
    }

    private static function actorName(): string
    {
        return (string) (Auth::user()?->name ?: 'Operaciones');
    }

    /**
     * @param  list<string>  $results
     */
    private static function notify(array $results): void
    {
        $counts = array_count_values($results);
        $queued = $counts[FarmadocServiceOrderDispatch::RETRY_QUEUED] ?? 0;
        $skipped = count($results) - $queued;

        if ($queued === 0) {
            Notification::make()
                ->title('No se reenvió ninguno')
                ->body(match (true) {
                    ($counts[FarmadocServiceOrderDispatch::RETRY_ALREADY_APPLIED] ?? 0) > 0 => 'Ya estaban aplicados en Farmadoc.',
                    ($counts[FarmadocServiceOrderDispatch::RETRY_ALREADY_QUEUED] ?? 0) > 0 => 'Ya están en cola. Espere unos minutos antes de reintentar.',
                    default => 'El descuento ya no existe.',
                })
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title($queued === 1 ? 'Descuento en cola' : $queued.' descuentos en cola')
            ->body('Se enviarán a Farmadoc en unos segundos.'.($skipped > 0 ? ' '.$skipped.' no se reenviaron (aplicados o ya en cola).' : ''))
            ->success()
            ->send();
    }
}
