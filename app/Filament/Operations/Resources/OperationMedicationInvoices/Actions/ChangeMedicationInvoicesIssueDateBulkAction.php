<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\OperationMedicationInvoices\Actions;

use App\Support\Operations\MedicationInvoiceException;
use App\Support\Operations\MedicationInvoiceIssueDateChange;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Cambiar la fecha de emisión de varias facturas a la vez. Solo cambian las pendientes por cobrar con
 * N.º de siniestro; los Bs. se recalculan con la tasa BCV de la fecha elegida. Las demás se omiten
 * con el motivo. Ver {@see MedicationInvoiceIssueDateChange}.
 */
final class ChangeMedicationInvoicesIssueDateBulkAction
{
    public const MAX_SELECTED = 300;

    /** Cuántas omisiones se detallan en el aviso; el resto se resume. */
    private const SKIPPED_SHOWN = 8;

    public static function make(): BulkAction
    {
        return BulkAction::make('change_medication_invoices_issue_date')
            ->label('Cambiar fecha de emisión')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('warning')
            ->visible(fn (): bool => MedicationInvoiceActions::canChangeIssueDate())
            ->fetchSelectedRecords(false)
            ->modalHeading('Cambiar la fecha de emisión')
            ->modalDescription('Solo cambian las facturas pendientes por cobrar que tienen N.º de siniestro; las demás se omiten y se le indica por qué. Se conserva la hora de emisión y los bolívares se recalculan con la tasa BCV de la fecha elegida (los US$ no cambian).')
            ->modalIcon(Heroicon::OutlinedCalendarDays)
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Cambiar fecha')
            ->fillForm(fn (): array => ['issued_on' => now()->toDateString()])
            ->schema([
                DatePicker::make('issued_on')
                    ->label('Nueva fecha de emisión')
                    ->native(false)
                    ->displayFormat('d/m/Y')
                    ->maxDate(now()->endOfDay())
                    ->required()
                    ->live()
                    ->helperText(fn (Get $get): string => self::rateHint($get('issued_on')))
                    ->validationMessages(['required' => 'Elija la fecha.', 'before_or_equal' => 'La fecha no puede ser futura.']),
                Textarea::make('reason')
                    ->label('Motivo del cambio')
                    ->placeholder('Ej.: la aseguradora exige la fecha de cierre del siniestro…')
                    ->rows(2)
                    ->minLength(MedicationInvoiceIssueDateChange::REASON_MIN)
                    ->maxLength(MedicationInvoiceIssueDateChange::REASON_MAX)
                    ->required()
                    ->validationMessages(['required' => 'Escriba el motivo.', 'min' => 'Explique un poco más (mínimo '.MedicationInvoiceIssueDateChange::REASON_MIN.' caracteres).']),
            ])
            ->deselectRecordsAfterCompletion()
            ->action(function (BulkAction $action, array $data): void {
                if (Auth::user() === null || ! MedicationInvoiceActions::canChangeIssueDate()) {
                    Notification::make()->title('Sin permiso')->body('No tiene permiso para cambiar la fecha de emisión de las facturas a pacientes.')->danger()->send();

                    return;
                }

                $ids = $action->getSelectedRecordsQuery()
                    ->limit(self::MAX_SELECTED + 1)
                    ->pluck('operation_medication_invoices.id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();

                if ($ids === []) {
                    Notification::make()->title('Sin facturas')->body('Seleccione al menos una factura.')->warning()->send();

                    return;
                }

                if (count($ids) > self::MAX_SELECTED) {
                    Notification::make()->title('Selección demasiado grande')->body('Seleccione hasta '.self::MAX_SELECTED.' facturas por vez.')->warning()->send();

                    return;
                }

                try {
                    $result = MedicationInvoiceIssueDateChange::changeMany($ids, $data['issued_on'] ?? null, $data['reason'] ?? '');
                } catch (MedicationInvoiceException $exception) {
                    Notification::make()->title('No se cambió ninguna factura')->body($exception->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                self::notify($result);
            });
    }

    private static function rateHint(mixed $date): string
    {
        if (! is_string($date) || $date === '') {
            return 'Los Bs. se recalculan con la tasa BCV de esta fecha.';
        }

        try {
            $rate = MedicationInvoiceIssueDateChange::rateFor(Carbon::parse($date)->toDateString());
        } catch (Throwable) {
            $rate = null;
        }

        if ($rate === null) {
            return 'No hay tasa BCV registrada para esta fecha: elija otra.';
        }

        $published = Carbon::parse($rate['published']);

        return 'Tasa BCV: Bs. '.number_format($rate['rate'], 2, ',', '.').' por US$'
            .($published->toDateString() !== Carbon::parse($date)->toDateString() ? ' (publicada el '.$published->format('d/m/Y').')' : '')
            .'. Los Bs. de cada factura se recalculan con esta tasa.';
    }

    /**
     * @param  array{changed: list<array{number: string, before: string, after: string, total_ves_before: string, total_ves_after: string}>, skipped: list<array{number: string, reason: string}>, rate: float, published: string}  $result
     */
    private static function notify(array $result): void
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
            $changed > 0 && $skipped === 0 => $changed === 1 ? '1 factura actualizada' : $changed.' facturas actualizadas',
            $changed > 0 => $changed.' actualizada(s), '.$skipped.' omitida(s)',
            default => 'No se actualizó ninguna factura',
        };

        $body = ($changed > 0
                ? 'Nueva fecha de emisión '.$result['changed'][0]['after'].'; Bs. recalculados con la tasa BCV de Bs. '.number_format($result['rate'], 2, ',', '.').'.'
                : '')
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
