<?php

namespace App\Filament\Operations\Resources\OperationMedicationInvoices\Tables;

use App\Filament\Operations\Resources\OperationMedicationInvoices\Actions\ChangeMedicationInvoicesIssueDateBulkAction;
use App\Filament\Operations\Resources\OperationMedicationInvoices\Actions\ChangeMedicationInvoicesPayerBulkAction;
use App\Filament\Operations\Resources\OperationMedicationInvoices\Actions\ChangeMedicationInvoicesStatusBulkAction;
use App\Filament\Operations\Resources\OperationMedicationInvoices\Actions\ExportMedicationInvoicesBulkAction;
use App\Filament\Operations\Resources\OperationMedicationInvoices\Actions\MedicationInvoiceActions;
use App\Filament\Operations\Resources\OperationMedicationInvoices\Actions\PrintMedicationInvoicesBulkAction;
use App\Models\OperationMedicationInvoice;
use App\Support\Operations\CoordinationServiceQuoteManager;
use App\Support\Operations\MedicationInvoiceLifecycle;
use App\Support\Operations\MedicationInvoicePayerChange;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OperationMedicationInvoicesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->heading('Facturas a pacientes')
            ->description('Lo no cubierto que se factura al paciente: medicamentos del inventario, laboratorios, estudios y consultas con especialista. Factura interna, no fiscal.')
            ->defaultSort('issued_at', 'desc')
            // La página se pinta de inmediato y las filas llegan en una segunda petición.
            ->deferLoading()
            // Cada fila pesa: con 50 la respuesta pasaba de 2,5 MB. Quien tenía 50 guardado vuelve a 10.
            ->paginated([10, 25])
            ->defaultPaginationPageOption(10)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->withCount('items')
                ->with([
                    'telemedicineCase:id,code,claim_number,claim_number_set_at,claim_number_set_by_name',
                    'operationServiceOrder:id,order_number',
                    'operationCoordinationService:id,reference_number',
                ]))
            ->columns([
                TextColumn::make('invoice_number')
                    ->label('N.º factura')
                    ->state(fn (OperationMedicationInvoice $record): string => $record->displayNumber())
                    ->description(fn (OperationMedicationInvoice $record): ?string => $record->hasManualNumber() ? 'Interno '.$record->invoice_number : null)
                    ->badge()
                    ->color('primary')
                    ->weight(FontWeight::SemiBold)
                    ->searchable(['invoice_number', 'manual_invoice_number'])
                    ->sortable()
                    ->copyable(),
                TextColumn::make('invoice_type')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => OperationMedicationInvoice::typeLabel($state))
                    ->color(fn (?string $state): string => match ($state) {
                        OperationMedicationInvoice::TYPE_LABORATORIES => 'info',
                        OperationMedicationInvoice::TYPE_IMAGING => 'primary',
                        OperationMedicationInvoice::TYPE_SPECIALIST => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('issued_at')
                    ->label('Emisión')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                TextColumn::make('patient_name')
                    ->label('Paciente')
                    ->description(fn (OperationMedicationInvoice $record): ?string => $record->patient_identification)
                    ->searchable(['patient_name', 'patient_identification'])
                    ->wrap(),
                TextColumn::make('payer_name')
                    ->label('A nombre de')
                    ->state(fn (OperationMedicationInvoice $record): string => MedicationInvoicePayerChange::currentName($record))
                    ->description(fn (OperationMedicationInvoice $record): string => (string) OperationMedicationInvoice::payerLabel(MedicationInvoicePayerChange::currentType($record)))
                    ->searchable(['payer_name', 'payer_identification'])
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('case_code')
                    ->label('N.º de caso')
                    ->badge()
                    ->color('info')
                    ->placeholder('—')
                    ->searchable()
                    ->copyable(),
                TextColumn::make('operationCoordinationService.reference_number')
                    ->label('Referencia del caso')
                    ->placeholder('—')
                    ->searchable()
                    ->copyable()
                    ->toggleable(),
                TextColumn::make('operationServiceOrder.order_number')
                    ->label('N.º orden de servicio')
                    ->placeholder('—')
                    ->searchable()
                    ->copyable()
                    ->toggleable(),
                TextColumn::make('operation_quote_generator_id')
                    ->label('N.º cotización')
                    ->formatStateUsing(fn (mixed $state): string => filled($state) ? CoordinationServiceQuoteManager::formatCoordinationQuoteNumber((int) $state) : '—')
                    ->placeholder('—')
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::searchQuoteNumber($query, $search))
                    ->copyable()
                    ->toggleable(),
                TextColumn::make('claim_number')
                    ->label('N.º de siniestro')
                    ->badge()
                    ->color(fn (OperationMedicationInvoice $record): string => filled($record->claim_number) ? 'gray' : 'warning')
                    ->state(fn (OperationMedicationInvoice $record): string => filled($record->claim_number) ? (string) $record->claim_number : 'Sin siniestro')
                    ->icon(fn (OperationMedicationInvoice $record): ?Heroicon => filled($record->claim_number) ? null : Heroicon::OutlinedExclamationTriangle)
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('items_count')
                    ->label('Líneas')
                    ->alignCenter()
                    ->toggleable(),
                TextColumn::make('total_usd')
                    ->label('Total (US$)')
                    ->money('USD')
                    ->alignEnd()
                    ->weight(FontWeight::SemiBold)
                    ->sortable(),
                TextColumn::make('total_ves')
                    ->label('Total (Bs.)')
                    ->formatStateUsing(fn (mixed $state): string => 'Bs. '.number_format((float) $state, 2, '.', ','))
                    ->description(fn (OperationMedicationInvoice $record): string => 'Tasa '.number_format((float) $record->bcv_rate, 2, '.', ','))
                    ->alignEnd()
                    ->toggleable(),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => MedicationInvoiceLifecycle::statusLabel($state))
                    ->color(fn (?string $state): string => MedicationInvoiceLifecycle::statusColor($state))
                    ->sortable(),
                TextColumn::make('issued_by_name')
                    ->label('Emitida por')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('paid_at')
                    ->label('Cobrada el')
                    ->date('d/m/Y')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('invoice_type')
                    ->label('Tipo')
                    ->options(OperationMedicationInvoice::typeOptions()),
                SelectFilter::make('payer_type')
                    ->label('A nombre de')
                    ->options(OperationMedicationInvoice::payerOptions())
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        OperationMedicationInvoice::PAYER_CORPORATE => $query->where('payer_type', OperationMedicationInvoice::PAYER_CORPORATE),
                        OperationMedicationInvoice::PAYER_PATIENT => $query->where(fn (Builder $q): Builder => $q->whereNull('payer_type')->orWhere('payer_type', '!=', OperationMedicationInvoice::PAYER_CORPORATE)),
                        default => $query,
                    }),
                SelectFilter::make('status')
                    ->label('Estado')
                    ->options([
                        OperationMedicationInvoice::STATUS_PENDING_PAYMENT => 'Pendiente por cobrar',
                        OperationMedicationInvoice::STATUS_INVOICED => 'Facturada',
                        OperationMedicationInvoice::STATUS_PAID => 'Cobrada',
                        OperationMedicationInvoice::STATUS_ANNULLED => 'Anulada',
                    ]),
                TernaryFilter::make('claim_number')
                    ->label('N.º de siniestro')
                    ->placeholder('Todas')
                    ->trueLabel('Con siniestro')
                    ->falseLabel('Sin siniestro')
                    ->nullable(),
                Filter::make('issued_at')
                    ->label('Fecha de emisión')
                    ->schema([
                        DatePicker::make('from')->label('Desde')->native(false)->displayFormat('d/m/Y'),
                        DatePicker::make('until')->label('Hasta')->native(false)->displayFormat('d/m/Y'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $date): Builder => $q->whereDate('issued_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date): Builder => $q->whereDate('issued_at', '<=', $date))),
            ])
            // En la fila solo lo del día a día; N.º de factura, siniestro, cambio de pagador y anular
            // están en la ficha («Ver»), así cada fila pesa mucho menos.
            ->recordActions([
                ViewAction::make()
                    ->label('Ver')
                    ->tooltip('Ver la factura: N.º de factura, siniestro, cambiar a nombre de quién va y anular'),
                ActionGroup::make([
                    MedicationInvoiceActions::previewPdf(),
                    MedicationInvoiceActions::emailPdf(),
                    MedicationInvoiceActions::whatsAppPdf(),
                    MedicationInvoiceActions::markInvoiced(),
                    MedicationInvoiceActions::unmarkInvoiced(),
                    MedicationInvoiceActions::registerPayment(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    ExportMedicationInvoicesBulkAction::make(),
                    PrintMedicationInvoicesBulkAction::make(),
                    ChangeMedicationInvoicesPayerBulkAction::make(),
                    ChangeMedicationInvoicesIssueDateBulkAction::make(),
                    ChangeMedicationInvoicesStatusBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('Aún no hay facturas a pacientes')
            ->emptyStateDescription('Se generan en «Gestionar servicio» al facturar al paciente un ítem no cubierto.');
    }

    /**
     * Busca por «COT-000521», «000521» o «521»: la cotización se numera desde su id.
     */
    private static function searchQuoteNumber(Builder $query, string $search): Builder
    {
        $digits = ltrim((string) preg_replace('/\D+/', '', $search), '0');

        if ($digits === '' || strlen($digits) > 18) {
            return $query;
        }

        return $query->orWhere('operation_quote_generator_id', (int) $digits);
    }
}
