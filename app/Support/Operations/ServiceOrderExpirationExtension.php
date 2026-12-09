<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Models\OperationServiceOrder;
use App\Models\User;
use App\Support\Filament\FilamentIosButton;
use App\Support\Filament\Operations\OperationsSupplierScope;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Extiende la vigencia de una orden que el sistema dejó CADUCADA.
 *
 * La orden vuelve al estado que tenía al caducar (evento ORDER_EXPIRED de la traza; sin
 * traza, EN GESTION) y su nueva fecha límite es el fin del día `hoy + días`. Para que el
 * barrido diario respete esa fecha se reescribe el plazo propio de la orden
 * (`validity_days`) contado desde su aprobación. Queda en la traza de la orden, en la
 * coordinación y en la bitácora del caso. No requiere permiso: lo hace todo analista
 * de Operaciones (no los usuarios de proveedor).
 */
final class ServiceOrderExpirationExtension
{
    /** @var list<int> */
    public const DAY_OPTIONS = [2, 4, 6, 8];

    public const CONTEXT_ACTION = 'EXTEND_VALIDITY';

    public const MIN_NOTE_LENGTH = 10;

    public const MAX_NOTE_LENGTH = 1000;

    public static function userCanExtend(?User $user = null): bool
    {
        $user ??= Auth::user();

        if (! $user instanceof User || ! OperationsSupplierScope::authenticatedUserIsTdgAnalyst()) {
            return false;
        }

        $departments = array_map(
            static fn (mixed $department): string => mb_strtoupper(trim((string) $department)),
            (array) ($user->departament ?? []),
        );

        return in_array('OPERACIONES', $departments, true) || in_array('SUPERADMIN', $departments, true);
    }

    public static function isExpired(OperationServiceOrder $order): bool
    {
        return mb_strtoupper(trim((string) $order->status)) === OperationServiceOrderValidity::STATUS_EXPIRED;
    }

    public static function canExtend(OperationServiceOrder $order): bool
    {
        return self::isExpired($order) && self::userCanExtend();
    }

    /**
     * @return array<int, string>
     */
    public static function dayOptions(): array
    {
        $options = [];

        foreach (self::DAY_OPTIONS as $days) {
            $options[$days] = $days.' días';
        }

        return $options;
    }

    public static function newDeadline(int $days, ?Carbon $now = null): Carbon
    {
        return ($now ?? now())->copy()->startOfDay()->addDays($days)->endOfDay();
    }

    /**
     * Estado al que vuelve la orden: el que tenía al caducar.
     */
    public static function restoredStatus(OperationServiceOrder $order): string
    {
        $previous = ExpiredServiceOrderRestorer::previousStatuses([(int) $order->getKey()])[(int) $order->getKey()]['status']
            ?? ExpiredServiceOrderRestorer::FALLBACK_STATUS;

        return ExpiredServiceOrderRestorer::isRestorableStatus($previous) ? $previous : ExpiredServiceOrderRestorer::FALLBACK_STATUS;
    }

    /**
     * @return array{order: OperationServiceOrder, status: string, deadline: Carbon, in_case_log: bool}
     *
     * @throws ValidationException
     */
    public static function extend(OperationServiceOrder $order, int $days, string $note, User $actor): array
    {
        if (! in_array($days, self::DAY_OPTIONS, true)) {
            throw ValidationException::withMessages(['days' => 'Elija 2, 4, 6 u 8 días.']);
        }

        $note = trim(preg_replace('/\s+/u', ' ', $note) ?? '');

        if (mb_strlen($note) < self::MIN_NOTE_LENGTH) {
            throw ValidationException::withMessages(['note' => 'Explique el motivo con al menos '.self::MIN_NOTE_LENGTH.' caracteres.']);
        }

        $note = mb_substr($note, 0, self::MAX_NOTE_LENGTH);
        $actorName = filled($actor->name) ? (string) $actor->name : 'Analista';

        return DB::transaction(function () use ($order, $days, $note, $actorName): array {
            $locked = OperationServiceOrder::query()->whereKey($order->getKey())->lockForUpdate()->first();

            if (! $locked instanceof OperationServiceOrder || ! self::isExpired($locked)) {
                throw ValidationException::withMessages(['days' => 'La orden ya no está CADUCADA: otro analista o proceso la actualizó. Recargue la página.']);
            }

            $status = self::restoredStatus($locked);
            $deadline = self::newDeadline($days);
            $approvedAt = OperationServiceOrderValidity::approvedAt($locked) ?? now();
            $validityDays = OperationServiceOrderValidity::clampDays(
                (int) $approvedAt->copy()->startOfDay()->diffInDays($deadline->copy()->startOfDay())
            );
            $label = ServiceOrderFlowTrace::orderLabel($locked);
            $reason = sprintf('Vigencia extendida %d días (nueva fecha límite %s). Motivo: %s', $days, $deadline->format('d/m/Y'), $note);

            ServiceOrderFlowTrace::withContext([
                'action' => self::CONTEXT_ACTION,
                'reason' => $reason,
                'extension_days' => $days,
                'extension_deadline' => $deadline->format('d/m/Y'),
            ], function () use ($locked, $status, $validityDays, $actorName): void {
                $locked->update([
                    'status' => $status,
                    'validity_days' => $validityDays,
                    'updated_by' => $actorName,
                ]);
            });

            $inCaseLog = OperationServiceOrderViewActions::appendToCoordinationAndCase(
                $locked,
                sprintf(
                    "Se extendió la vigencia de la orden %s por %d días (nueva fecha límite %s). Estado restaurado: %s.\nMotivo: %s\n— %s · %s",
                    $label,
                    $days,
                    $deadline->format('d/m/Y'),
                    $status,
                    $note,
                    $actorName,
                    now()->format('d/m/Y h:i A'),
                ),
                $actorName,
            );

            $order->setRawAttributes($locked->getAttributes(), true);

            return ['order' => $locked, 'status' => $status, 'deadline' => $deadline, 'in_case_log' => $inCaseLog];
        });
    }

    public static function makeAction(string $name = 'extendServiceOrderValidity'): Action
    {
        return Action::make($name)
            ->label('Extender vigencia')
            ->icon(Heroicon::OutlinedClock)
            ->color('warning')
            ->button()
            ->modalHeading('Extender vigencia de la orden')
            ->modalDescription(fn (OperationServiceOrder $record): HtmlString => new HtmlString(
                '<p class="text-sm text-gray-600 dark:text-gray-300">'
                .'La orden <strong class="text-gray-900 dark:text-white">'.e(ServiceOrderFlowTrace::orderLabel($record)).'</strong> caducó por el sistema. '
                .'Al extenderla vuelve a <strong class="text-gray-900 dark:text-white">'.e(self::restoredStatus($record)).'</strong> '
                .'(el estado que tenía al caducar) y vence al terminar el último día. Queda en la bitácora del caso.'
                .'</p>'
            ))
            ->modalIcon(Heroicon::OutlinedClock)
            ->modalIconColor('warning')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Extender vigencia')
            ->modalCancelActionLabel('Volver')
            ->closeModalByClickingAway(false)
            ->schema([
                Select::make('days')
                    ->label('Días de extensión')
                    ->options(self::dayOptions())
                    ->placeholder('Elija los días')
                    ->native(false)
                    ->required()
                    ->live()
                    ->validationMessages(['required' => 'Elija cuántos días extender.']),
                Text::make(fn (Get $get, OperationServiceOrder $record): string => is_numeric($get('days'))
                    ? 'Vuelve a '.self::restoredStatus($record).' · nueva fecha límite '.self::newDeadline((int) $get('days'))->format('d/m/Y').'.'
                    : 'Los días se cuentan desde hoy.')
                    ->color('gray'),
                Textarea::make('note')
                    ->label('Motivo de la extensión')
                    ->placeholder('Ej.: El proveedor confirmó la entrega para esta semana; el paciente reprogramó la cita…')
                    ->helperText('Obligatorio, mínimo '.self::MIN_NOTE_LENGTH.' caracteres. Queda en la traza de la orden y en la bitácora del caso.')
                    ->required()
                    ->minLength(self::MIN_NOTE_LENGTH)
                    ->maxLength(self::MAX_NOTE_LENGTH)
                    ->rows(4)
                    ->validationMessages([
                        'required' => 'Explique el motivo de la extensión.',
                        'min' => 'El motivo debe tener al menos :min caracteres.',
                    ]),
            ])
            ->modalSubmitAction(fn (Action $action): Action => $action->extraAttributes([
                'class' => FilamentIosButton::extraClassForFilamentColor('warning'),
            ]))
            ->modalCancelAction(fn (Action $action): Action => $action->extraAttributes([
                'class' => FilamentIosButton::extraClassForFilamentColor('gray'),
            ]))
            ->extraAttributes([
                'class' => FilamentIosButton::extraClassForFilamentColor('warning'),
            ])
            ->visible(fn (OperationServiceOrder $record): bool => self::canExtend($record))
            ->action(function (OperationServiceOrder $record, array $data, Action $action, mixed $livewire): void {
                $user = Auth::user();

                if (! $user instanceof User || ! self::userCanExtend($user)) {
                    Notification::make()->danger()->title('Sin acceso')->body('Solo los analistas de Operaciones pueden extender la vigencia.')->send();

                    return;
                }

                try {
                    $result = self::extend($record, (int) ($data['days'] ?? 0), (string) ($data['note'] ?? ''), $user);
                } catch (ValidationException $exception) {
                    Notification::make()->warning()->title('No se extendió la vigencia')->body(collect($exception->errors())->flatten()->first())->send();
                    $action->halt();

                    return;
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->danger()->title('No se extendió la vigencia')->body('Ocurrió un error y no se cambió nada. Intente de nuevo.')->send();
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Vigencia extendida')
                    ->body(sprintf(
                        'La orden volvió a %s y vence el %s.%s',
                        $result['status'],
                        $result['deadline']->format('d/m/Y'),
                        $result['in_case_log'] ? ' Quedó en la bitácora del caso.' : ' Quedó en la bitácora de la coordinación (la orden no tiene caso de telemedicina).',
                    ))
                    ->send();

                if (is_object($livewire) && property_exists($livewire, 'record')) {
                    $livewire->record = $result['order']->fresh() ?? $result['order'];
                }
            });
    }
}
