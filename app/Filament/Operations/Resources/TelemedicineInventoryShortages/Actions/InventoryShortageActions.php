<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\TelemedicineInventoryShortages\Actions;

use App\Models\TelemedicineInventoryShortage;
use App\Support\Farmadoc\FarmadocShortageSync;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * «Marcar como revisada» de una o varias fallas de inventario. Exige el permiso también al ejecutarse.
 */
final class InventoryShortageActions
{
    public static function canReview(): bool
    {
        return BusinessFilamentActionAccess::userCan(BusinessFilamentActionPermissionRegistry::REVIEW_INVENTORY_SHORTAGES);
    }

    public static function markReviewed(): Action
    {
        return Action::make('mark_inventory_shortage_reviewed')
            ->label('Marcar como revisada')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (TelemedicineInventoryShortage $record): bool => $record->isPending() && self::canReview())
            ->modalHeading(fn (TelemedicineInventoryShortage $record): string => 'Revisada: '.$record->medicine)
            ->modalDescription('La falla deja de estar pendiente. La nota es opcional.')
            ->modalSubmitActionLabel('Marcar como revisada')
            ->schema([self::notesField()])
            ->action(function (TelemedicineInventoryShortage $record, array $data, Action $action): void {
                $updated = self::review(collect([$record]), (string) ($data['notes'] ?? ''), $action);

                if ($updated > 0) {
                    Notification::make()->title('Falla revisada')->body('«'.$record->medicine.'» quedó revisada.')->success()->send();
                }
            });
    }

    /**
     * Vuelve a enviar a Farmadoc una falla pendiente o fallida (idempotente: Farmadoc no duplica).
     */
    public static function resyncFarmadoc(): Action
    {
        return Action::make('resync_inventory_shortage_farmadoc')
            ->label('Reenviar a Farmadoc')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->visible(fn (TelemedicineInventoryShortage $record): bool => self::canReview()
                && in_array($record->farmadoc_sync_status, [TelemedicineInventoryShortage::SYNC_PENDING, TelemedicineInventoryShortage::SYNC_FAILED], true))
            ->requiresConfirmation()
            ->modalHeading(fn (TelemedicineInventoryShortage $record): string => 'Reenviar a Farmadoc: '.$record->medicine)
            ->modalDescription(fn (TelemedicineInventoryShortage $record): string => 'Se envía en cola a «Fallas de existencia» de Farmadoc. No se duplica.'
                .(filled($record->farmadoc_sync_error) ? ' Último error: '.$record->farmadoc_sync_error : ''))
            ->modalSubmitActionLabel('Reenviar')
            ->action(function (TelemedicineInventoryShortage $record): void {
                if (! self::canReview()) {
                    Notification::make()->title('Sin permiso')->danger()->send();

                    return;
                }

                FarmadocShortageSync::queue($record);
                Notification::make()->title('Reenvío en cola')->body('«'.$record->medicine.'» se enviará a Farmadoc en unos segundos.')->success()->send();
            });
    }

    public static function markReviewedBulk(): BulkAction
    {
        return BulkAction::make('mark_inventory_shortages_reviewed')
            ->label('Marcar como revisadas')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->visible(fn (): bool => self::canReview())
            ->modalHeading('Marcar las fallas seleccionadas como revisadas')
            ->modalDescription('Solo cambian las que siguen pendientes. La nota es opcional y se guarda en todas.')
            ->modalSubmitActionLabel('Marcar como revisadas')
            ->schema([self::notesField()])
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, array $data, BulkAction $action): void {
                $updated = self::review($records, (string) ($data['notes'] ?? ''), $action);

                Notification::make()
                    ->title($updated === 1 ? '1 falla revisada' : $updated.' fallas revisadas')
                    ->body($updated === 0 ? 'Las seleccionadas ya estaban revisadas.' : null)
                    ->success()
                    ->send();
            });
    }

    private static function notesField(): Textarea
    {
        return Textarea::make('notes')
            ->label('Nota (opcional)')
            ->placeholder('Ej.: se solicitó la compra; ya se cargó al almacén; el nombre estaba mal escrito.')
            ->rows(3)
            ->maxLength(2000);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, TelemedicineInventoryShortage>  $records
     */
    private static function review(\Illuminate\Support\Collection $records, string $notes, Action $action): int
    {
        if (! self::canReview()) {
            Notification::make()->title('Sin permiso')->body('No tiene permiso para revisar fallas de inventario.')->danger()->send();
            $action->halt();
        }

        $ids = $records->filter(fn (TelemedicineInventoryShortage $record): bool => $record->isPending())->modelKeys();

        if ($ids === []) {
            return 0;
        }

        $user = Auth::user();
        $notes = trim($notes);

        return DB::transaction(function () use ($ids, $user, $notes): int {
            $updated = TelemedicineInventoryShortage::query()
                ->whereKey($ids)
                ->where('status', TelemedicineInventoryShortage::STATUS_PENDING)
                ->update([
                    'status' => TelemedicineInventoryShortage::STATUS_REVIEWED,
                    'reviewed_by_user_id' => $user?->id,
                    'reviewed_by_name' => $user?->name,
                    'reviewed_at' => now(),
                    'review_notes' => $notes !== '' ? $notes : null,
                    'updated_at' => now(),
                ]);

            // La actualización masiva no dispara eventos: la revisión también llega a Farmadoc.
            TelemedicineInventoryShortage::query()
                ->whereKey($ids)
                ->where('status', TelemedicineInventoryShortage::STATUS_REVIEWED)
                ->get()
                ->each(fn (TelemedicineInventoryShortage $shortage) => FarmadocShortageSync::queue($shortage));

            return $updated;
        });
    }
}
