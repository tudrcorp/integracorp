<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\OperationMedicationInvoices\Actions;

use App\Models\OperationMedicationInvoice;
use App\Support\Operations\MedicationInvoiceException;
use App\Support\Operations\MedicationInvoiceLifecycle;
use App\Support\Operations\MedicationInvoiceStatusChange;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

/**
 * Cambiar el estado de varias facturas a la vez. Solo SUPERADMIN. Cada factura pasa por el mismo
 * proceso que la acción individual (registrar pago, anular, deshacer pago); las que no pueden
 * cambiar se omiten con el motivo.
 */
final class ChangeMedicationInvoicesStatusBulkAction
{
    /** Cuántas omisiones se detallan en el aviso; el resto se resume. */
    private const SKIPPED_SHOWN = 8;

    public static function make(): BulkAction
    {
        $paid = OperationMedicationInvoice::STATUS_PAID;
        $annulled = OperationMedicationInvoice::STATUS_ANNULLED;
        $pending = OperationMedicationInvoice::STATUS_PENDING_PAYMENT;

        return BulkAction::make('change_medication_invoices_status')
            ->label('Cambiar estado')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->color('warning')
            ->visible(fn (): bool => MedicationInvoiceStatusChange::canChange())
            ->fetchSelectedRecords(false)
            ->modalHeading('Cambiar el estado de las facturas seleccionadas')
            ->modalDescription('Cada factura pasa por el mismo proceso que si lo hiciera una por una: cuenta por cobrar, inventario, historial y auditoría. Las que no puedan cambiar se omiten y se le indica por qué.')
            ->modalIcon(Heroicon::OutlinedArrowsRightLeft)
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Cambiar estado')
            ->schema([
                Radio::make('status')
                    ->label('Estado nuevo')
                    ->options(MedicationInvoiceStatusChange::targetOptions())
                    ->descriptions([
                        $paid => 'Solo las pendientes por cobrar. Todas quedan con el mismo pago (fecha, forma y referencia) y su cuenta por cobrar pasa a COBRADA.',
                        $annulled => 'Solo las pendientes por cobrar. En las de medicamentos la existencia vuelve al almacén y los medicamentos recetados vuelven a PENDIENTE. La cuenta por cobrar queda ANULADA. No se puede deshacer.',
                        $pending => 'Solo las cobradas: deshace un pago registrado por error. Se borran los datos del pago (quedan en el historial) y la cuenta por cobrar vuelve a PENDIENTE.',
                    ])
                    ->in(array_keys(MedicationInvoiceStatusChange::targetOptions()))
                    ->required()
                    ->live(),
                DatePicker::make('paid_at')
                    ->label('Fecha del pago')
                    ->native(false)
                    ->displayFormat('d/m/Y')
                    ->default(now())
                    ->maxDate(now())
                    ->helperText('No puede ser anterior a la emisión de cada factura: las que no cumplan se omiten.')
                    ->visible(fn (Get $get): bool => $get('status') === $paid)
                    ->required(fn (Get $get): bool => $get('status') === $paid),
                Select::make('payment_method')
                    ->label('Forma de pago')
                    ->options(MedicationInvoiceLifecycle::paymentMethodOptions())
                    ->native(false)
                    ->live()
                    ->visible(fn (Get $get): bool => $get('status') === $paid)
                    ->required(fn (Get $get): bool => $get('status') === $paid),
                TextInput::make('payment_reference')
                    ->label('Referencia')
                    ->maxLength(120)
                    ->helperText('Número de la transferencia, pago móvil, punto de venta o Zelle. No hace falta en efectivo.')
                    ->visible(fn (Get $get): bool => $get('status') === $paid)
                    ->required(fn (Get $get): bool => $get('status') === $paid && MedicationInvoiceLifecycle::paymentMethodRequiresReference($get('payment_method'))),
                Textarea::make('payment_notes')
                    ->label('Observaciones (opcional)')
                    ->rows(2)
                    ->maxLength(2000)
                    ->visible(fn (Get $get): bool => $get('status') === $paid),
                Textarea::make('reason')
                    ->label(fn (Get $get): string => $get('status') === $annulled ? 'Motivo de la anulación' : 'Por qué se deshace el pago')
                    ->placeholder(fn (Get $get): string => $get('status') === $annulled
                        ? 'Ej.: el paciente no retiró el medicamento; se cargó el producto equivocado…'
                        : 'Ej.: el pago se registró en la factura equivocada…')
                    ->rows(3)
                    ->minLength(MedicationInvoiceLifecycle::REVERT_REASON_MIN)
                    ->maxLength(2000)
                    ->helperText('Queda en el historial de cada factura.')
                    ->visible(fn (Get $get): bool => in_array($get('status'), [$annulled, $pending], true))
                    ->required(fn (Get $get): bool => in_array($get('status'), [$annulled, $pending], true)),
            ])
            ->deselectRecordsAfterCompletion()
            ->action(function (BulkAction $action, array $data): void {
                if (! MedicationInvoiceStatusChange::canChange()) {
                    Notification::make()->title('Sin permiso')->body('Solo el SUPERADMIN puede cambiar el estado de varias facturas a la vez.')->danger()->send();

                    return;
                }

                $ids = $action->getSelectedRecordsQuery()
                    ->limit(MedicationInvoiceStatusChange::MAX_SELECTED + 1)
                    ->pluck('operation_medication_invoices.id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();

                if ($ids === []) {
                    Notification::make()->title('Sin facturas')->body('Seleccione al menos una factura.')->warning()->send();

                    return;
                }

                if (count($ids) > MedicationInvoiceStatusChange::MAX_SELECTED) {
                    Notification::make()->title('Selección demasiado grande')->body('Seleccione hasta '.MedicationInvoiceStatusChange::MAX_SELECTED.' facturas por vez.')->warning()->send();

                    return;
                }

                $target = (string) ($data['status'] ?? '');

                try {
                    $result = MedicationInvoiceStatusChange::changeMany($ids, $target, $data);
                } catch (MedicationInvoiceException $exception) {
                    Notification::make()->title('No se cambió ninguna factura')->body($exception->getMessage())->danger()->send();

                    return;
                }

                self::notify($result, MedicationInvoiceLifecycle::statusLabel($target));
            });
    }

    /**
     * @param  array{changed: list<string>, skipped: list<array{number: string, reason: string}>}  $result
     */
    private static function notify(array $result, string $statusLabel): void
    {
        $changed = count($result['changed']);
        $skipped = count($result['skipped']);

        $lines = array_map(
            fn (array $row): string => '• '.$row['number'].': '.$row['reason'],
            array_slice($result['skipped'], 0, self::SKIPPED_SHOWN),
        );

        if ($skipped > self::SKIPPED_SHOWN) {
            $lines[] = '…y '.($skipped - self::SKIPPED_SHOWN).' más.';
        }

        $title = match (true) {
            $changed > 0 && $skipped === 0 => $changed === 1 ? '1 factura cambiada' : $changed.' facturas cambiadas',
            $changed > 0 => $changed.' cambiada(s), '.$skipped.' omitida(s)',
            default => 'No se cambió ninguna factura',
        };

        $body = ($changed > 0 ? 'Ahora están: '.mb_strtolower($statusLabel).'.' : '')
            .($lines !== [] ? ($changed > 0 ? "\n\n" : '').'Omitidas:'."\n".implode("\n", $lines) : '');

        $notification = Notification::make()->title($title)->body(nl2br(e($body)));

        match (true) {
            $skipped === 0 => $notification->success(),
            $changed > 0 => $notification->warning()->persistent(),
            default => $notification->danger()->persistent(),
        };

        $notification->send();
    }
}
