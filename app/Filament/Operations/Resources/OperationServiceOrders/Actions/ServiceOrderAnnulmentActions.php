<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\OperationServiceOrders\Actions;

use App\Models\OperationServiceOrder;
use App\Models\User;
use App\Support\Filament\FilamentIosButton;
use App\Support\Operations\ServiceOrderAnnulment;
use App\Support\Operations\ServiceOrderFlowTrace;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Anular y revertir la anulación de órdenes de servicio, una (menú ⋮) o varias (acción masiva).
 * Cada una exige su permiso y una nota; en la masiva cada orden corre en su propia transacción y
 * al final se informa cuáles se procesaron y cuáles no, con el motivo.
 */
final class ServiceOrderAnnulmentActions
{
    public static function annul(): Action
    {
        return Action::make('annulServiceOrder')
            ->label('Anular orden')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->modalHeading('Anular orden de servicio')
            ->modalDescription(fn (OperationServiceOrder $record): HtmlString => self::annulDescription('La orden <strong>'.e(ServiceOrderFlowTrace::orderLabel($record)).'</strong>'))
            ->modalIcon(Heroicon::OutlinedNoSymbol)
            ->modalIconColor('danger')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Sí, anular')
            ->modalCancelActionLabel('Volver')
            ->closeModalByClickingAway(false)
            ->schema([self::noteField('note', 'Motivo de la anulación', 'Ej.: El servicio se registró por duplicado; el paciente desistió…')])
            ->modalSubmitAction(fn (Action $action): Action => $action->extraAttributes(['class' => FilamentIosButton::extraClassForFilamentColor('danger')]))
            ->visible(fn (OperationServiceOrder $record): bool => ServiceOrderAnnulment::userCanAnnul() && ! ServiceOrderAnnulment::isAnnulled($record))
            ->disabled(fn (OperationServiceOrder $record): bool => ServiceOrderAnnulment::annulBlockReason($record) !== null)
            ->tooltip(fn (OperationServiceOrder $record): ?string => ServiceOrderAnnulment::annulBlockReason($record))
            ->action(function (OperationServiceOrder $record, array $data, Action $action): void {
                $user = self::authorizedUser(fn (): bool => ServiceOrderAnnulment::userCanAnnul());

                if ($user === null) {
                    return;
                }

                try {
                    $result = ServiceOrderAnnulment::annul($record, (string) ($data['note'] ?? ''), $user);
                } catch (ValidationException $exception) {
                    self::notifyFailure('No se anuló la orden', self::firstError($exception));
                    $action->halt();

                    return;
                } catch (Throwable $exception) {
                    report($exception);
                    self::notifyFailure('No se anuló la orden', 'Ocurrió un error y no se cambió nada. Intente de nuevo.');
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Orden anulada')
                    ->body(sprintf(
                        'La orden %s quedó ANULADA.%s Quedó en la traza y en %s. Se puede revertir con «Revertir anulación».',
                        ServiceOrderFlowTrace::orderLabel($result['order']),
                        $result['items'] > 0 ? ' '.$result['items'].' ítem(s) quedaron CANCELADOS.' : '',
                        $result['in_case_log'] ? 'la bitácora del caso' : 'la bitácora de la coordinación',
                    ))
                    ->send();
            });
    }

    public static function reverse(): Action
    {
        return Action::make('reverseServiceOrderAnnulment')
            ->label('Revertir anulación')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('warning')
            ->modalHeading('Revertir anulación de la orden')
            ->modalDescription(fn (OperationServiceOrder $record): HtmlString => self::reverseDescription('La orden <strong>'.e(ServiceOrderFlowTrace::orderLabel($record)).'</strong>'))
            ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
            ->modalIconColor('warning')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Sí, revertir')
            ->modalCancelActionLabel('Volver')
            ->closeModalByClickingAway(false)
            ->schema([self::noteField('reverse_note', 'Motivo del reverso', 'Ej.: La orden se anuló por error; el proveedor sí prestará el servicio…')])
            ->modalSubmitAction(fn (Action $action): Action => $action->extraAttributes(['class' => FilamentIosButton::extraClassForFilamentColor('warning')]))
            ->visible(fn (OperationServiceOrder $record): bool => ServiceOrderAnnulment::userCanReverse() && ServiceOrderAnnulment::isAnnulled($record))
            ->disabled(fn (OperationServiceOrder $record): bool => ServiceOrderAnnulment::reverseBlockReason($record) !== null)
            ->tooltip(fn (OperationServiceOrder $record): ?string => ServiceOrderAnnulment::reverseBlockReason($record))
            ->action(function (OperationServiceOrder $record, array $data, Action $action): void {
                $user = self::authorizedUser(fn (): bool => ServiceOrderAnnulment::userCanReverse());

                if ($user === null) {
                    return;
                }

                try {
                    $result = ServiceOrderAnnulment::reverse($record, (string) ($data['reverse_note'] ?? ''), $user);
                } catch (ValidationException $exception) {
                    self::notifyFailure('No se revirtió la anulación', self::firstError($exception));
                    $action->halt();

                    return;
                } catch (Throwable $exception) {
                    report($exception);
                    self::notifyFailure('No se revirtió la anulación', 'Ocurrió un error y no se cambió nada. Intente de nuevo.');
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Anulación revertida')
                    ->body(sprintf(
                        'La orden %s volvió a %s junto con sus ítems y cuentas por cobrar.%s',
                        ServiceOrderFlowTrace::orderLabel($result['order']),
                        $result['status'],
                        $result['overdue'] ? ' Su vigencia ya venció: caducará en el próximo barrido salvo que la extienda.' : '',
                    ))
                    ->send();
            });
    }

    public static function annulBulk(): BulkAction
    {
        return BulkAction::make('annulServiceOrders')
            ->label('Anular órdenes seleccionadas')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->modalHeading('Anular órdenes de servicio')
            ->modalDescription(fn (?Collection $records): HtmlString => self::annulDescription(
                'Las <strong>'.number_format($records?->count() ?? 0, 0, ',', '.').'</strong> órdenes seleccionadas',
                'Las que no se puedan anular (finalizadas, canceladas, ya anuladas o con factura) se omiten y se informan al final.',
            ))
            ->modalIcon(Heroicon::OutlinedNoSymbol)
            ->modalIconColor('danger')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Sí, anular')
            ->closeModalByClickingAway(false)
            ->schema([self::noteField('note', 'Motivo de la anulación (aplica a todas)', 'Ej.: Órdenes duplicadas por la carga masiva del día…')])
            ->visible(fn (): bool => ServiceOrderAnnulment::userCanAnnul())
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, array $data): void {
                $user = self::authorizedUser(fn (): bool => ServiceOrderAnnulment::userCanAnnul());

                if ($user === null || ! self::withinBulkLimit($records)) {
                    return;
                }

                self::runBulk(
                    $records,
                    fn (OperationServiceOrder $order): mixed => ServiceOrderAnnulment::annul($order, (string) ($data['note'] ?? ''), $user),
                    'anularon',
                    'Anulación masiva',
                );
            });
    }

    public static function reverseBulk(): BulkAction
    {
        return BulkAction::make('reverseServiceOrderAnnulments')
            ->label('Revertir anulación de seleccionadas')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('warning')
            ->modalHeading('Revertir anulación de órdenes')
            ->modalDescription(fn (?Collection $records): HtmlString => self::reverseDescription(
                'Las <strong>'.number_format($records?->count() ?? 0, 0, ',', '.').'</strong> órdenes seleccionadas',
                'Solo se revierten las ANULADAS cuyo estado no cambió desde la anulación; las demás se informan al final.',
            ))
            ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
            ->modalIconColor('warning')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Sí, revertir')
            ->closeModalByClickingAway(false)
            ->schema([self::noteField('reverse_note', 'Motivo del reverso (aplica a todas)', 'Ej.: Se anularon por error en la acción masiva…')])
            ->visible(fn (): bool => ServiceOrderAnnulment::userCanReverse())
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, array $data): void {
                $user = self::authorizedUser(fn (): bool => ServiceOrderAnnulment::userCanReverse());

                if ($user === null || ! self::withinBulkLimit($records)) {
                    return;
                }

                self::runBulk(
                    $records,
                    fn (OperationServiceOrder $order): mixed => ServiceOrderAnnulment::reverse($order, (string) ($data['reverse_note'] ?? ''), $user),
                    'revirtieron',
                    'Reverso masivo de anulación',
                );
            });
    }

    /**
     * @param  Collection<int, OperationServiceOrder>  $records
     * @param  callable(OperationServiceOrder): mixed  $operation
     */
    private static function runBulk(Collection $records, callable $operation, string $verb, string $title): void
    {
        $done = [];
        $skipped = [];

        foreach ($records as $order) {
            try {
                $operation($order);
                $done[] = ServiceOrderFlowTrace::orderLabel($order);
            } catch (ValidationException $exception) {
                $skipped[] = ServiceOrderFlowTrace::orderLabel($order).': '.self::firstError($exception);
            } catch (Throwable $exception) {
                report($exception);
                $skipped[] = ServiceOrderFlowTrace::orderLabel($order).': error inesperado, no se cambió nada.';
            }
        }

        $body = count($done) > 0
            ? 'Se '.$verb.' '.count($done).' orden(es): '.implode(', ', array_slice($done, 0, 15)).(count($done) > 15 ? '…' : '').'.'
            : 'No se procesó ninguna orden.';

        if ($skipped !== []) {
            $body .= "\n\nOmitidas (".count($skipped).'): '.implode(' · ', array_slice($skipped, 0, 10)).(count($skipped) > 10 ? ' · …' : '');
        }

        Notification::make()
            ->title($title)
            ->body($body)
            ->color($skipped === [] ? 'success' : ($done === [] ? 'danger' : 'warning'))
            ->icon($skipped === [] ? Heroicon::OutlinedCheckCircle : Heroicon::OutlinedExclamationTriangle)
            ->persistent($skipped !== [])
            ->send();
    }

    /**
     * @param  Collection<int, OperationServiceOrder>  $records
     */
    private static function withinBulkLimit(Collection $records): bool
    {
        if ($records->count() <= ServiceOrderAnnulment::MAX_BULK) {
            return true;
        }

        self::notifyFailure('Demasiadas órdenes', 'Seleccione hasta '.ServiceOrderAnnulment::MAX_BULK.' órdenes por vez.');

        return false;
    }

    private static function noteField(string $name, string $label, string $placeholder): Textarea
    {
        return Textarea::make($name)
            ->label($label)
            ->placeholder($placeholder)
            ->helperText('Obligatorio, mínimo '.ServiceOrderAnnulment::MIN_NOTE_LENGTH.' caracteres. Queda en la traza de la orden y en la bitácora del caso.')
            ->required()
            ->minLength(ServiceOrderAnnulment::MIN_NOTE_LENGTH)
            ->maxLength(ServiceOrderAnnulment::MAX_NOTE_LENGTH)
            ->rows(4)
            ->validationMessages([
                'required' => 'Explique el motivo.',
                'min' => 'El motivo debe tener al menos :min caracteres.',
            ]);
    }

    private static function annulDescription(string $subject, ?string $extra = null): HtmlString
    {
        return new HtmlString(
            '<p class="text-sm text-gray-600 dark:text-gray-300">'.$subject.' quedará(n) <strong class="text-gray-900 dark:text-white">ANULADA(S)</strong>: '
            .'sus ítems en gestión quedan CANCELADOS, sus cuentas por cobrar ANULADAS y su cita cancelada. La cotización no se toca. '
            .'Se puede revertir con «Revertir anulación» mientras nada cambie.'.($extra !== null ? ' '.e($extra) : '').'</p>'
        );
    }

    private static function reverseDescription(string $subject, ?string $extra = null): HtmlString
    {
        return new HtmlString(
            '<p class="text-sm text-gray-600 dark:text-gray-300">'.$subject.' volverá(n) al estado que tenía(n) antes de anularse, '
            .'junto con sus ítems, cuentas por cobrar y cita. Si algo cambió desde la anulación, no se revierte y se explica por qué.'
            .($extra !== null ? ' '.e($extra) : '').'</p>'
        );
    }

    /**
     * @param  callable(): bool  $check
     */
    private static function authorizedUser(callable $check): ?User
    {
        $user = Auth::user();

        if ($user instanceof User && $check()) {
            return $user;
        }

        self::notifyFailure('Sin permiso', 'No tiene permiso para esta acción.');

        return null;
    }

    private static function firstError(ValidationException $exception): string
    {
        return (string) collect($exception->errors())->flatten()->first();
    }

    private static function notifyFailure(string $title, string $body): void
    {
        Notification::make()->warning()->title($title)->body($body)->persistent()->send();
    }
}
