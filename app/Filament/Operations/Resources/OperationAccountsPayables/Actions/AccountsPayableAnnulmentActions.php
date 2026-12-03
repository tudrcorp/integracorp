<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\OperationAccountsPayables\Actions;

use App\Models\OperationAccountsPayable;
use App\Models\User;
use App\Support\Filament\BusinessFilamentActionAccess;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry as Registry;
use App\Support\Operations\AccountsPayableAnnulment;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use RuntimeException;
use Throwable;

/**
 * «Anular cuenta por pagar» y «Revertir anulación» (Operaciones). Permiso
 * «Anular cuentas por pagar» y nota obligatoria; la regla vive en {@see AccountsPayableAnnulment}.
 */
final class AccountsPayableAnnulmentActions
{
    public static function annul(): Action
    {
        return Action::make('annulAccountsPayable')
            ->label('Anular')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->visible(fn (OperationAccountsPayable $record): bool => self::allowed() && ! $record->isAnnulled() && ! $record->isPaid())
            ->modalHeading(fn (OperationAccountsPayable $record): string => 'Anular cuenta por pagar · '.$record->invoiceDocumentLabel())
            ->modalDescription(fn (OperationAccountsPayable $record): string => $record->supplier_name.' · '.self::money($record).'. '
                .'La factura no se borra: queda «Anulada», deja de contar como pendiente y su orden de servicio podrá recibir otra factura. Se puede revertir.')
            ->modalIcon(Heroicon::OutlinedNoSymbol)
            ->modalIconColor('danger')
            ->modalWidth(Width::TwoExtraLarge)
            ->schema([
                Placeholder::make('blocker')
                    ->hiddenLabel()
                    ->content(fn (OperationAccountsPayable $record): string => '⚠ '.AccountsPayableAnnulment::annulBlocker($record))
                    ->visible(fn (OperationAccountsPayable $record): bool => AccountsPayableAnnulment::annulBlocker($record) !== null),
                Textarea::make('reason')
                    ->label('Nota de anulación')
                    ->placeholder('Ej.: El proveedor emitió la factura con un monto errado; enviará una nueva.')
                    ->helperText('Obligatoria. Queda en el historial de la factura y en la auditoría.')
                    ->rows(3)
                    ->required()
                    ->minLength(AccountsPayableAnnulment::REASON_MIN_LENGTH)
                    ->maxLength(1000),
            ])
            ->modalSubmitActionLabel('Sí, anular')
            ->action(function (OperationAccountsPayable $record, array $data, Action $action): void {
                $user = self::user();

                try {
                    AccountsPayableAnnulment::annul($record, $user, (string) ($data['reason'] ?? ''));
                } catch (RuntimeException $exception) {
                    Notification::make()->title('No se anuló')->body($exception->getMessage())->danger()->persistent()->send();
                    $action->halt();

                    return;
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->title('No se anuló')->body('Error inesperado. No se cambió nada.')->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title('Cuenta por pagar anulada')
                    ->body($record->invoiceDocumentLabel().' · '.$record->supplier_name.'. Su orden de servicio ya puede recibir otra factura.')
                    ->success()
                    ->send();
            });
    }

    public static function revert(): Action
    {
        return Action::make('revertAccountsPayableAnnulment')
            ->label('Revertir anulación')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('warning')
            ->visible(fn (OperationAccountsPayable $record): bool => self::allowed() && $record->isAnnulled())
            ->modalHeading(fn (OperationAccountsPayable $record): string => 'Revertir anulación · '.$record->invoiceDocumentLabel())
            ->modalDescription(fn (OperationAccountsPayable $record): string => 'Anulada el '.($record->annulled_at?->timezone((string) config('app.timezone'))->format('d/m/Y h:i a') ?? '—')
                .' por '.($record->annulled_by_name ?? '—').': «'.($record->annulment_reason ?? '—').'». '
                .'Vuelve a «'.(\App\Enums\StatusCuentaPorPagar::fromStored($record->status_before_annulment)?->label() ?? 'Pendiente por pagar').'».')
            ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
            ->modalIconColor('warning')
            ->modalWidth(Width::TwoExtraLarge)
            ->schema([
                Placeholder::make('blocker')
                    ->hiddenLabel()
                    ->content(fn (OperationAccountsPayable $record): string => '⚠ '.AccountsPayableAnnulment::revertBlocker($record))
                    ->visible(fn (OperationAccountsPayable $record): bool => AccountsPayableAnnulment::revertBlocker($record) !== null),
                Textarea::make('reason')
                    ->label('Nota')
                    ->placeholder('Ej.: Se anuló por error; la factura es correcta.')
                    ->rows(3)
                    ->required()
                    ->minLength(AccountsPayableAnnulment::REASON_MIN_LENGTH)
                    ->maxLength(1000),
            ])
            ->modalSubmitActionLabel('Revertir')
            ->action(function (OperationAccountsPayable $record, array $data, Action $action): void {
                $user = self::user();

                try {
                    $reverted = AccountsPayableAnnulment::revert($record, $user, (string) ($data['reason'] ?? ''));
                } catch (RuntimeException $exception) {
                    Notification::make()->title('No se revirtió')->body($exception->getMessage())->danger()->persistent()->send();
                    $action->halt();

                    return;
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->title('No se revirtió')->body('Error inesperado. No se cambió nada.')->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title('Anulación revertida')
                    ->body($reverted->invoiceDocumentLabel().' vuelve a «'.($reverted->payment_status?->label() ?? '—').'».')
                    ->success()
                    ->send();
            });
    }

    private static function allowed(): bool
    {
        return BusinessFilamentActionAccess::userCan(Registry::ANNUL_ACCOUNTS_PAYABLE);
    }

    private static function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User && self::allowed(), 403);

        return $user;
    }

    private static function money(OperationAccountsPayable $record): string
    {
        return ($record->invoice_currency === 'VES' ? 'Bs. ' : 'US$ ').number_format((float) $record->invoice_amount, 2, ',', '.');
    }
}
