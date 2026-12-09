<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocBranchDispatches\Tables;

use App\Filament\Operations\Resources\FarmadocBranchDispatches\Actions\FarmadocBranchDispatchActions;
use App\Filament\Operations\Resources\FarmadocBranchDispatches\FarmadocBranchDispatchResource;
use App\Filament\Operations\Resources\OperationServiceOrders\OperationServiceOrderResource;
use App\Models\FarmadocBranchDispatch;
use App\Support\Operations\CoordinationServiceQuoteManager;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class FarmadocBranchDispatchesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->heading('Descuentos Inventario TDG')
            ->description('Lo que se descontó de cada sucursal de Farmadoc al entregar medicamentos: orden, cotización, lo pedido, lo descontado y lo que faltó (eso queda en Fallas de inventario).')
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Fecha')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                TextColumn::make('reference')
                    ->label('Referencia')
                    ->weight(FontWeight::SemiBold)
                    ->copyable()
                    ->copyMessage('Referencia copiada')
                    ->description(fn (FarmadocBranchDispatch $record): string => FarmadocBranchDispatch::originOptions()[$record->origin] ?? 'Orden de servicio')
                    ->searchable(),
                TextColumn::make('farmadoc_branch_name')
                    ->label('Sucursal')
                    ->badge()
                    ->color('info')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('operationServiceOrder.order_number')
                    ->label('Orden / cotización')
                    ->placeholder('—')
                    ->url(fn (FarmadocBranchDispatch $record): ?string => filled($record->operation_service_order_id)
                        ? OperationServiceOrderResource::getUrl('view', ['record' => $record->operation_service_order_id])
                        : null)
                    ->color('primary')
                    ->description(fn (FarmadocBranchDispatch $record): string => $record->quote !== null
                        ? CoordinationServiceQuoteManager::formatCoordinationQuoteNumber((int) $record->quote->getKey())
                        : 'Sin cotización')
                    ->searchable(),
                TextColumn::make('operationCoordinationService.patient')
                    ->label('Paciente / caso')
                    ->placeholder('—')
                    ->wrap()
                    ->description(fn (FarmadocBranchDispatch $record): ?string => collect([
                        $record->operationCoordinationService?->ci_patient,
                        $record->operationCoordinationService?->telemedicineCase?->code ? 'Caso '.$record->operationCoordinationService->telemedicineCase->code : null,
                    ])->filter()->implode(' · ') ?: null)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas(
                        'operationCoordinationService',
                        fn (Builder $coordination): Builder => $coordination->where(fn (Builder $inner): Builder => $inner
                            ->where('patient', 'like', '%'.$search.'%')
                            ->orWhere('ci_patient', 'like', '%'.$search.'%')),
                    )),
                TextColumn::make('lines')
                    ->label('Medicamentos')
                    ->state(fn (FarmadocBranchDispatch $record): string => collect($record->lineSummaries())
                        ->map(fn (array $line): string => $line['name'].' × '.$line['requested'])
                        ->implode('; '))
                    ->wrap()
                    ->lineClamp(3),
                TextColumn::make('totals')
                    ->label('Pedido / descontado / faltó')
                    ->state(function (FarmadocBranchDispatch $record): string {
                        $totals = $record->totals();

                        return $totals['dispatched'] === null
                            ? $totals['requested'].' / — / —'
                            : $totals['requested'].' / '.self::quantity($totals['dispatched']).' / '.self::quantity($totals['shortfall'] ?? 0);
                    })
                    ->color(fn (FarmadocBranchDispatch $record): string => ($record->totals()['shortfall'] ?? 0) > 0 ? 'danger' : 'gray')
                    ->alignCenter(),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => FarmadocBranchDispatch::statusLabel($state))
                    ->color(fn (?string $state): string => FarmadocBranchDispatch::statusColor($state))
                    ->description(fn (FarmadocBranchDispatch $record): ?string => (int) $record->attempts > 0 ? $record->attempts.' intento(s)' : null)
                    ->tooltip(fn (FarmadocBranchDispatch $record): ?string => match ($record->status) {
                        FarmadocBranchDispatch::STATUS_APPLIED => 'Descontado en Farmadoc el '.$record->applied_at?->format('d/m/Y H:i').'. Movimiento «Despacho a aliado» con esta referencia.',
                        default => filled($record->last_error) ? 'Último error: '.$record->last_error : 'En cola para enviarse a Farmadoc.',
                    })
                    ->sortable(),
                TextColumn::make('requested_by')
                    ->label('Entregó')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('applied_at')
                    ->label('Aplicado')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('farmadoc_branch_id')
                    ->label('Sucursal')
                    // Pocas sucursales y cambian poco: en caché 5 minutos, no un DISTINCT por cada carga.
                    ->options(fn (): array => Cache::remember('farmadoc-branch-dispatches:branch-options', 300, fn (): array => FarmadocBranchDispatch::query()
                        ->select(['farmadoc_branch_id', 'farmadoc_branch_name'])
                        ->distinct()
                        ->orderBy('farmadoc_branch_name')
                        ->limit(200)
                        ->get()
                        ->mapWithKeys(fn (FarmadocBranchDispatch $row): array => [(string) $row->farmadoc_branch_id => (string) ($row->farmadoc_branch_name ?: 'Sucursal '.$row->farmadoc_branch_id)])
                        ->all())),
                SelectFilter::make('status')
                    ->label('Estado')
                    ->options(FarmadocBranchDispatch::statusOptions()),
                SelectFilter::make('origin')
                    ->label('Origen')
                    ->options(FarmadocBranchDispatch::originOptions()),
                Filter::make('created_between')
                    ->label('Fecha')
                    ->schema([
                        DatePicker::make('from')->label('Desde')->native(false)->displayFormat('d/m/Y'),
                        DatePicker::make('until')->label('Hasta')->native(false)->displayFormat('d/m/Y'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->where('created_at', '>=', Carbon::parse($date)->startOfDay()))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->where('created_at', '<', Carbon::parse($date)->addDay()->startOfDay())))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if (filled($data['from'] ?? null)) {
                            $indicators[] = 'Desde '.Carbon::parse((string) $data['from'])->format('d/m/Y');
                        }

                        if (filled($data['until'] ?? null)) {
                            $indicators[] = 'Hasta '.Carbon::parse((string) $data['until'])->format('d/m/Y');
                        }

                        return $indicators;
                    }),
            ])
            ->recordUrl(fn (FarmadocBranchDispatch $record): string => FarmadocBranchDispatchResource::getUrl('view', ['record' => $record]))
            ->recordActions([
                ViewAction::make()->label('Ver'),
                ActionGroup::make([
                    FarmadocBranchDispatchActions::retry(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    FarmadocBranchDispatchActions::retryBulk(),
                ]),
            ])
            ->emptyStateHeading('No hay descuentos todavía')
            ->emptyStateDescription('Se registran solos al finalizar una orden de medicamentos de TU DOCTOR EN CASA con el comprobante de entrega, o en la gestión directa del médico.');
    }

    private static function quantity(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, ',', '.'), '0'), ',');
    }
}
