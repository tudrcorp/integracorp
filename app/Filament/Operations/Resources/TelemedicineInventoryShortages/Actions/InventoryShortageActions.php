<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\TelemedicineInventoryShortages\Actions;

use App\Models\TelemedicineInventoryShortage;
use App\Support\Farmadoc\FarmadocShortageSync;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use App\Support\Operations\InventoryShortageLogbook;
use App\Support\SecurityAudit;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * «Marcar como revisada» y sincronizar con Farmadoc una o varias fallas de inventario. Exigen el permiso también al ejecutarse.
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

    /** Tope de fallas por sincronización masiva (cada una es un trabajo en cola). */
    public const SYNC_BULK_MAX = 500;

    /**
     * Sincroniza con Farmadoc las fallas seleccionadas: pendientes, fallidas y «no aplica» (por si ya tienen
     * sucursal de Farmadoc); opcionalmente también las ya sincronizadas, para actualizar su estado allá.
     * Va en cola y es idempotente: Farmadoc no duplica.
     */
    public static function syncFarmadocBulk(): BulkAction
    {
        return BulkAction::make('sync_inventory_shortages_farmadoc')
            ->label('Sincronizar con Farmadoc')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->visible(fn (): bool => self::canReview() && FarmadocShortageSync::isAvailable())
            ->modalIcon(Heroicon::OutlinedArrowPath)
            ->modalHeading(fn (Collection $records): string => 'Sincronizar con Farmadoc: '.($records->count() === 1 ? '1 falla' : $records->count().' fallas'))
            ->modalDescription(fn (Collection $records): string => self::syncSummary($records))
            ->modalSubmitActionLabel('Sincronizar')
            ->schema([
                Toggle::make('include_synced')
                    ->label('Reenviar también las ya sincronizadas')
                    ->helperText('Actualiza en Farmadoc su estado (por ejemplo, si ya se revisaron). No se duplican.')
                    ->default(false),
            ])
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, array $data, BulkAction $action): void {
                if (! self::canReview()) {
                    Notification::make()->title('Sin permiso')->body('No tiene permiso para sincronizar fallas de inventario.')->danger()->send();
                    $action->halt();
                }

                if ($records->count() > self::SYNC_BULK_MAX) {
                    Notification::make()->title('Demasiadas fallas')->body('Sincronice hasta '.self::SYNC_BULK_MAX.' a la vez.')->warning()->send();
                    $action->halt();
                }

                $includeSynced = (bool) ($data['include_synced'] ?? false);
                $queued = 0;
                $skipped = 0;
                $notApplicable = 0;

                foreach ($records as $record) {
                    if (! $record instanceof TelemedicineInventoryShortage) {
                        continue;
                    }

                    if ($record->farmadoc_sync_status === TelemedicineInventoryShortage::SYNC_DONE && ! $includeSynced) {
                        $skipped++;

                        continue;
                    }

                    if (FarmadocShortageSync::resolveFarmadoc($record) === null) {
                        $notApplicable++;
                    } else {
                        $queued++;
                    }

                    // Sin sucursal de Farmadoc la deja en «No aplica»; con ella, la pone en cola.
                    FarmadocShortageSync::queue($record);
                }

                $details = array_filter([
                    $skipped > 0 ? ($skipped === 1 ? '1 ya estaba sincronizada y se omitió' : $skipped.' ya estaban sincronizadas y se omitieron') : null,
                    $notApplicable > 0 ? ($notApplicable === 1 ? '1 no tiene' : $notApplicable.' no tienen').' sucursal ni producto de Farmadoc: quedan en «No aplica»' : null,
                ]);

                Notification::make()
                    ->title($queued === 0 ? 'Nada que enviar' : ($queued === 1 ? '1 falla en cola para Farmadoc' : $queued.' fallas en cola para Farmadoc'))
                    ->body(($queued > 0 ? 'Se envían en unos segundos; la columna «Farmadoc» muestra el resultado. ' : '').($details !== [] ? ucfirst(implode('; ', $details)).'.' : ''))
                    ->color($queued > 0 ? 'success' : 'warning')
                    ->icon($queued > 0 ? Heroicon::OutlinedCheckCircle : Heroicon::OutlinedInformationCircle)
                    ->send();
            });
    }

    /**
     * @param  Collection<int, TelemedicineInventoryShortage>  $records
     */
    private static function syncSummary(Collection $records): string
    {
        $counts = $records->countBy(fn (TelemedicineInventoryShortage $record): string => (string) $record->farmadoc_sync_status);
        $parts = [];

        foreach ([
            TelemedicineInventoryShortage::SYNC_PENDING => 'pendiente(s)',
            TelemedicineInventoryShortage::SYNC_FAILED => 'fallida(s)',
            TelemedicineInventoryShortage::SYNC_NOT_APPLICABLE => '«no aplica»',
            TelemedicineInventoryShortage::SYNC_DONE => 'ya sincronizada(s)',
        ] as $status => $label) {
            if (($counts[$status] ?? 0) > 0) {
                $parts[] = $counts[$status].' '.$label;
            }
        }

        return 'Se envían en cola a «Fallas de existencia» de Farmadoc, sin duplicar. Seleccionadas: '.implode(', ', $parts !== [] ? $parts : ['ninguna']).'. '
            .'Las «no aplica» se vuelven a revisar: si ya tienen sucursal de Farmadoc, se envían. Las ya sincronizadas se omiten salvo que active la opción de abajo.';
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

        // La acción individual pasa una colección simple (sin modelKeys()): se toman los ids a mano.
        $ids = $records
            ->filter(fn (TelemedicineInventoryShortage $record): bool => $record->isPending())
            ->map(fn (TelemedicineInventoryShortage $record): int => (int) $record->getKey())
            ->values()
            ->all();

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
            $reviewed = TelemedicineInventoryShortage::query()
                ->whereKey($ids)
                ->where('status', TelemedicineInventoryShortage::STATUS_REVIEWED)
                ->when($user !== null, fn ($query) => $query->where('reviewed_by_user_id', $user->id))
                ->get();

            $reviewed->each(fn (TelemedicineInventoryShortage $shortage) => FarmadocShortageSync::queue($shortage));

            // Traza de auditoría: quién la revisó, cuándo y con qué nota.
            InventoryShortageLogbook::record(
                $reviewed,
                InventoryShortageLogbook::EVENT_REVIEWED,
                'Marcada como revisada por '.($user?->name ?? 'SISTEMA').'.'.($notes !== '' ? ' Nota: '.$notes : ''),
                ['notes' => $notes !== '' ? $notes : null, 'bulk' => count($ids) > 1],
            );

            SecurityAudit::log('AUDIT_OPERATIONS_INVENTORY_SHORTAGE_REVIEWED', 'operations.inventory-shortages', [
                'shortage_ids' => $reviewed->modelKeys(),
                'notes' => $notes !== '' ? $notes : null,
            ], $user);

            return $updated;
        });
    }
}
