<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\OperationAccountsPayables\Tables;

use App\Enums\StatusCuentaPorPagar;
use App\Filament\Forms\Components\DateRangePicker;
use App\Filament\Operations\Resources\OperationAccountsPayables\Actions\AccountsPayableAnnulmentActions;
use App\Filament\Operations\Resources\OperationAccountsPayables\Actions\AccountsPayablePaymentReceiptActions;
use App\Http\Controllers\OperationAccountsPayableExportCsvController;
use App\Models\BusinessUnit;
use App\Models\OperationAccountsPayable;
use App\Services\AccountsPayableSupplierReportXlsxService;
use App\Support\Filament\CsvExportDownloadTrigger;
use App\Support\Filament\Operations\SpecificBusinessUnitTableTools;
use App\Support\Operations\AccountsPayableInvoicePreview;
use App\Support\Operations\AccountsPayablePaymentReceiptPreview;
use App\Support\Operations\AccountsPayableServiceDisplay;
use App\Support\Operations\OperationServiceOrderListDisplay;
use App\Support\SecurityAudit;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class OperationAccountsPayablesTable
{
    /** Opción del filtro para las facturas sin unidad de negocio específica. */
    public const WITHOUT_SPECIFIC_BUSINESS_UNIT = SpecificBusinessUnitTableTools::WITHOUT;

    /** Paciente de la coordinación de la orden: de ahí sale la unidad específica. */
    private const PATIENT_RELATION = 'operationServiceOrder.operationCoordinationService.telemedicinePatient';

    public static function configure(Table $table): Table
    {
        return $table
            ->heading('Facturas de proveedores')
            ->description('Quién factura, qué servicio se le paga, cuánto y si ya está pagado. Busque por proveedor, factura, orden o servicio (por ejemplo «hematologia»).')
            ->defaultSort('invoice_registration_date', 'desc')
            ->persistFiltersInSession()
            ->striped()
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'businessUnit:id,definition,code',
                'operationServiceOrder:id,order_number,operation_coordination_service_id,service_type,description',
                'operationServiceOrder.operationServiceOrderItems:id,operation_service_order_id,item_name,quantity',
                'operationServiceOrder.operationCoordinationService:id,telemedicine_patient_id',
                'operationServiceOrder.operationCoordinationService.telemedicinePatient:id,specific_business_unit',
            ]))
            ->columns([
                TextColumn::make('invoice_date')
                    ->label('Fecha factura')
                    ->date('d/m/Y')
                    ->sortable()
                    ->icon('heroicon-m-calendar-days'),
                TextColumn::make('invoice_registration_date')
                    ->label('Fecha de registro')
                    ->date('d/m/Y')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('supplier_name')
                    ->label('Proveedor')
                    ->searchable()
                    ->sortable()
                    ->weight(FontWeight::Medium)
                    ->limit(36)
                    ->tooltip(fn (OperationAccountsPayable $record): ?string => mb_strlen((string) $record->supplier_name) > 36 ? (string) $record->supplier_name : null)
                    ->description(fn (OperationAccountsPayable $record): string => (string) $record->supplier_rif),
                TextColumn::make('supplier_rif')
                    ->label('RIF')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('businessUnit.definition')
                    ->label('Unidad de negocio')
                    ->placeholder('—')
                    ->badge()
                    ->color('gray')
                    ->toggleable(),
                SpecificBusinessUnitTableTools::column(
                    fn (OperationAccountsPayable $record): string => $record->operationServiceOrder !== null
                        ? OperationServiceOrderListDisplay::specificBusinessUnit($record->operationServiceOrder)
                        : '—',
                    self::PATIENT_RELATION,
                ),
                TextColumn::make('operationServiceOrder.order_number')
                    ->label('Orden de servicio')
                    ->placeholder('Carga manual')
                    ->badge()
                    ->color(fn (OperationAccountsPayable $record): string => $record->operation_service_order_id !== null ? 'info' : 'gray')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('service_to_pay')
                    ->label('Servicio por pagar')
                    ->state(fn (OperationAccountsPayable $record): string => $record->operationServiceOrder !== null
                        ? AccountsPayableServiceDisplay::type($record->operationServiceOrder->service_type)['label']
                        : 'Sin orden de servicio')
                    ->badge()
                    ->color(fn (OperationAccountsPayable $record): string => AccountsPayableServiceDisplay::type($record->operationServiceOrder?->service_type)['color'])
                    ->icon(fn (OperationAccountsPayable $record): string => AccountsPayableServiceDisplay::type($record->operationServiceOrder?->service_type)['icon'])
                    ->description(fn (OperationAccountsPayable $record): ?string => AccountsPayableServiceDisplay::itemsLine($record->operationServiceOrder))
                    ->tooltip(fn (OperationAccountsPayable $record): ?string => AccountsPayableServiceDisplay::itemsTooltip($record->operationServiceOrder))
                    ->wrap()
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas(
                        'operationServiceOrder',
                        fn (Builder $order): Builder => $order
                            ->where('service_type', 'like', '%'.$search.'%')
                            ->orWhereHas('operationServiceOrderItems', fn (Builder $items): Builder => $items->where('item_name', 'like', '%'.$search.'%')),
                    )),
                TextColumn::make('invoice_number')
                    ->label('N.º factura')
                    ->placeholder('—')
                    ->description(fn (OperationAccountsPayable $record): ?string => filled($record->invoice_receipt_number) ? 'Recibo '.$record->invoice_receipt_number : null)
                    ->searchable(['invoice_number', 'invoice_receipt_number'])
                    ->sortable()
                    ->badge()
                    ->color('primary')
                    ->copyable()
                    ->copyMessage('Número de factura copiado'),
                TextColumn::make('invoice_control_number')
                    ->label('N.º control')
                    ->searchable()
                    ->placeholder('—')
                    ->badge()
                    ->color('warning')
                    ->toggleable(),
                TextColumn::make('invoice_amount')
                    ->label('Monto factura')
                    ->state(fn (OperationAccountsPayable $record): string => self::money($record->invoice_amount, $record->invoice_currency))
                    ->alignEnd()
                    ->sortable()
                    ->weight(FontWeight::SemiBold),
                TextColumn::make('payment_status')
                    ->label('Estatus de pago')
                    ->badge()
                    ->formatStateUsing(fn (mixed $state): string => StatusCuentaPorPagar::labelFromMixed($state))
                    ->color(fn (mixed $state): string => StatusCuentaPorPagar::filamentColorFromMixed($state))
                    ->icon(fn (mixed $state): ?string => StatusCuentaPorPagar::fromStored($state)?->filamentIcon())
                    ->sortable(),
                TextColumn::make('payment_reference')
                    ->label('Referencia de pago')
                    ->searchable()
                    ->placeholder('—')
                    ->copyable()
                    ->copyMessage('Referencia copiada')
                    ->toggleable(),
                TextColumn::make('payment_date')
                    ->label('Fecha del pago')
                    ->date('d/m/Y')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('national_bank')
                    ->label('Banco nacional')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('international_bank')
                    ->label('Banco internacional')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('payment_amount_usd')
                    ->label('Pago US$')
                    ->state(fn (OperationAccountsPayable $record): string => $record->payment_amount_usd !== null
                        ? self::money($record->payment_amount_usd, 'USD')
                        : '—')
                    ->alignEnd()
                    ->sortable()
                    ->summarize(Sum::make()->label('Total US$')->numeric(decimalPlaces: 2)),
                TextColumn::make('payment_amount_ves')
                    ->label('Pago Bs.')
                    ->state(fn (OperationAccountsPayable $record): string => $record->payment_amount_ves !== null
                        ? self::money($record->payment_amount_ves, 'VES')
                        : '—')
                    ->alignEnd()
                    ->sortable()
                    ->summarize(Sum::make()->label('Total Bs.')->numeric(decimalPlaces: 2)),
                TextColumn::make('payment_receipt_path')
                    ->label('Comprobante de pago')
                    ->state(fn (OperationAccountsPayable $record): string => $record->hasPaymentReceipt() ? 'Adjunto' : 'Sin adjuntar')
                    ->badge()
                    ->icon(fn (OperationAccountsPayable $record): string => $record->hasPaymentReceipt() ? 'heroicon-m-banknotes' : 'heroicon-m-exclamation-triangle')
                    ->color(fn (OperationAccountsPayable $record): string => $record->hasPaymentReceipt() ? 'success' : 'gray')
                    ->toggleable(),
                TextColumn::make('invoice_file_path')
                    ->label('Documento')
                    ->state(fn (OperationAccountsPayable $record): string => $record->hasInvoiceDocument() ? 'Adjunto' : 'Sin adjuntar')
                    ->badge()
                    ->icon(fn (OperationAccountsPayable $record): string => $record->hasInvoiceDocument() ? 'heroicon-m-paper-clip' : 'heroicon-m-exclamation-triangle')
                    ->color(fn (OperationAccountsPayable $record): string => $record->hasInvoiceDocument() ? 'success' : 'gray')
                    ->toggleable(),
                TextColumn::make('created_by')
                    ->label('Registrado por')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filtersApplyAction(fn (Action $action): Action => $action->close())
            ->filters([
                SelectFilter::make('payment_status')
                    ->label('Estatus de pago')
                    ->options(StatusCuentaPorPagar::options())
                    ->multiple(),
                SelectFilter::make('service_type')
                    ->label('Tipo de servicio')
                    ->options(AccountsPayableServiceDisplay::typeOptions())
                    ->multiple()
                    ->query(fn (Builder $query, array $data): Builder => filled($data['values'] ?? null)
                        ? $query->whereHas('operationServiceOrder', fn (Builder $order): Builder => $order->whereIn('service_type', (array) $data['values']))
                        : $query),
                Filter::make('paid_this_month')
                    ->label('Pagadas este mes')
                    ->toggle()
                    ->query(function (Builder $query): Builder {
                        AccountsPayableServiceDisplay::whereStatus($query, [StatusCuentaPorPagar::Pagada]);

                        return $query->whereBetween('payment_date', [now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()]);
                    }),
                Filter::make('paid_without_receipt')
                    ->label('Pagadas sin comprobante')
                    ->toggle()
                    ->query(function (Builder $query): Builder {
                        AccountsPayableServiceDisplay::whereStatus($query, [StatusCuentaPorPagar::Pagada]);

                        return $query->where(fn (Builder $receipt): Builder => $receipt->whereNull('payment_receipt_path')->orWhere('payment_receipt_path', ''));
                    }),
                SelectFilter::make('business_unit_id')
                    ->label('Unidad de negocio')
                    ->options(fn (): array => BusinessUnit::query()
                        ->orderBy('definition')
                        ->pluck('definition', 'id')
                        ->all())
                    ->searchable(),
                SpecificBusinessUnitTableTools::filter(fn (): array => self::specificBusinessUnitOptions(), self::PATIENT_RELATION),
                Filter::make('invoice_period')
                    ->label('Período de facturación')
                    ->form([
                        DatePicker::make('from')
                            ->label('Facturas desde')
                            ->native(false)
                            ->displayFormat('d/m/Y'),
                        DatePicker::make('until')
                            ->label('Facturas hasta')
                            ->native(false)
                            ->displayFormat('d/m/Y'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'] ?? null, fn (Builder $q, string $date): Builder => $q->whereDate('invoice_date', '>=', $date))
                            ->when($data['until'] ?? null, fn (Builder $q, string $date): Builder => $q->whereDate('invoice_date', '<=', $date));
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if (filled($data['from'] ?? null)) {
                            $indicators[] = 'Desde '.date('d/m/Y', strtotime((string) $data['from']));
                        }

                        if (filled($data['until'] ?? null)) {
                            $indicators[] = 'Hasta '.date('d/m/Y', strtotime((string) $data['until']));
                        }

                        return $indicators;
                    }),
                Filter::make('invoice_registration_range')
                    ->label('Fecha de registro')
                    ->schema([
                        DateRangePicker::make('range')
                            ->label('Fecha de registro de la factura')
                            ->helperText('Toca el día inicial y luego el final. Un solo día filtra esa fecha.'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        ['from' => $from, 'until' => $until] = DateRangePicker::normalize($data['range'] ?? null);

                        if ($from === null || $until === null) {
                            return $query;
                        }

                        return $query->whereBetween('invoice_registration_date', [$from->toDateString(), $until->toDateString()]);
                    })
                    ->indicateUsing(function (array $data): array {
                        $range = DateRangePicker::describe($data['range'] ?? null);

                        return $range !== null ? ['Registradas: '.$range] : [];
                    }),
            ])
            ->recordActions([
                AccountsPayablePaymentReceiptActions::makeRecordAction()
                    ->hidden(fn (OperationAccountsPayable $record): bool => $record->isAnnulled()),
                AccountsPayableInvoicePreview::action(),
                AccountsPayablePaymentReceiptPreview::action(),
                ViewAction::make()->label('Ver'),
                EditAction::make()->label('Editar'),
                AccountsPayableAnnulmentActions::annul(),
                AccountsPayableAnnulmentActions::revert(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('export_accounts_payables_csv')
                        ->label('Exportar CSV')
                        ->icon('heroicon-o-arrow-down-tray')
                        ->color('success')
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records, BulkAction $action): void {
                            if ($records->isEmpty()) {
                                Notification::make()
                                    ->warning()
                                    ->title('Selecciona al menos una factura')
                                    ->body('Marca los registros que deseas exportar o usa «Seleccionar todos» en la tabla.')
                                    ->send();

                                return;
                            }

                            $token = OperationAccountsPayableExportCsvController::storeIdsAndGetToken(
                                $records->pluck('id')->all()
                            );

                            CsvExportDownloadTrigger::fromAction(
                                $action,
                                route('operations.operation-accounts-payables.export-csv', ['token' => $token]),
                            );
                        }),
                    BulkAction::make('export_accounts_payables_supplier_xlsx')
                        ->label('Exportar Excel por proveedor')
                        ->icon('heroicon-o-table-cells')
                        ->color('success')
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records): ?StreamedResponse {
                            if ($records->isEmpty()) {
                                Notification::make()
                                    ->warning()
                                    ->title('Selecciona al menos una factura')
                                    ->body('Marca los registros que deseas exportar o usa «Seleccionar todos» en la tabla.')
                                    ->send();

                                return null;
                            }

                            try {
                                $report = AccountsPayableSupplierReportXlsxService::build($records->pluck('id')->all());
                            } catch (Throwable $exception) {
                                Log::error('No se pudo generar el Excel de cuentas por pagar por proveedor.', [
                                    'ids' => $records->count(),
                                    'exception' => $exception,
                                ]);

                                Notification::make()
                                    ->danger()
                                    ->title('No se pudo generar el Excel')
                                    ->body($exception instanceof RuntimeException
                                        ? $exception->getMessage()
                                        : 'Ocurrió un error al armar el reporte. Inténtalo de nuevo; si persiste, avisa a Sistemas.')
                                    ->send();

                                return null;
                            }

                            SecurityAudit::log('AUDIT_ACCOUNTS_PAYABLE_SUPPLIER_XLSX_EXPORTED', 'operations.accounts-payable.supplier-xlsx', [
                                'rows' => $report['rows'],
                                'sheets' => $report['sheets'],
                                'filename' => $report['filename'],
                            ]);

                            $contents = $report['contents'];

                            return response()->streamDownload(static function () use ($contents): void {
                                echo $contents;
                            }, $report['filename'], [
                                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'X-Content-Type-Options' => 'nosniff',
                            ]);
                        }),
                    AccountsPayablePaymentReceiptActions::makeBulkAction(),
                    DeleteBulkAction::make()
                        ->label('Eliminar seleccionadas')
                        ->requiresConfirmation()
                        ->modalHeading('Eliminar facturas seleccionadas')
                        ->modalDescription('Se eliminarán las facturas marcadas y su historial de pago. Esta acción no se puede deshacer.')
                        ->modalSubmitActionLabel('Eliminar')
                        ->modalCancelActionLabel('Cancelar'),
                ]),
            ])
            ->emptyStateHeading('Todavía no hay facturas registradas')
            ->emptyStateDescription('Las cuentas por pagar se generan al cargar la factura del proveedor en su orden de servicio.')
            ->emptyStateIcon('heroicon-o-banknotes');
    }

    private static function money(mixed $amount, ?string $currency): string
    {
        $symbol = $currency === 'VES' ? 'Bs. ' : 'US$ ';

        return $symbol.number_format((float) $amount, 2, ',', '.');
    }

    /**
     * Unidades específicas que de verdad tienen cuentas por pagar, más la opción
     * «Sin unidad específica». Una sola consulta con DISTINCT.
     *
     * @return array<string, string>
     */
    public static function specificBusinessUnitOptions(): array
    {
        return SpecificBusinessUnitTableTools::options(
            DB::table('operation_accounts_payables as payables')
                ->join('operation_service_orders as orders', 'orders.id', '=', 'payables.operation_service_order_id')
                ->join('operation_coordination_services as coordinations', 'coordinations.id', '=', 'orders.operation_coordination_service_id')
                ->join('telemedicine_patients as patients', 'patients.id', '=', 'coordinations.telemedicine_patient_id')
                ->whereNotNull('patients.specific_business_unit')
                ->where('patients.specific_business_unit', '!=', '')
                ->distinct()
                ->pluck('patients.specific_business_unit'),
        );
    }
}
