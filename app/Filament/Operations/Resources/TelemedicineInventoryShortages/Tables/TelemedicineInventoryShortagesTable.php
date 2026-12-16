<?php

namespace App\Filament\Operations\Resources\TelemedicineInventoryShortages\Tables;

use App\Filament\Operations\Resources\FarmadocTransferOrders\FarmadocTransferOrderResource;
use App\Filament\Operations\Resources\TelemedicineInventoryShortages\Actions\AddShortagesToOrderAction;
use App\Filament\Operations\Resources\TelemedicineInventoryShortages\Actions\InventoryShortageActions;
use App\Models\TelemedicineInventoryShortage;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class TelemedicineInventoryShortagesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->heading('Fallas de inventario')
            ->description('Medicamentos sin existencia en el Inventario TDG: al recetar (agregados a mano o en cero) y al entregar (Farmadoc no tenía lo entregado). Se registran solos.')
            ->defaultSort('created_at', 'desc')
            ->groups([
                Group::make('medicine')->label('Medicamento')->collapsible(),
                Group::make('reason')
                    ->label('Motivo')
                    ->getTitleFromRecordUsing(fn (TelemedicineInventoryShortage $record): string => TelemedicineInventoryShortage::reasonLabel($record->reason)),
                Group::make('doctor_name')->label('Médico'),
            ])
            ->columns([
                TextColumn::make('created_at')
                    ->label('Fecha')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                TextColumn::make('medicine')
                    ->label('Medicamento')
                    ->weight(FontWeight::SemiBold)
                    ->wrap()
                    ->searchable(),
                TextColumn::make('reason')
                    ->label('Motivo')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => TelemedicineInventoryShortage::reasonLabel($state))
                    ->color(fn (?string $state): string => TelemedicineInventoryShortage::reasonColor($state)),
                TextColumn::make('origin')
                    ->label('Origen')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => TelemedicineInventoryShortage::originLabel($state))
                    ->color(fn (?string $state): string => $state === TelemedicineInventoryShortage::ORIGIN_DELIVERY ? 'danger' : 'gray')
                    ->description(fn (TelemedicineInventoryShortage $record): ?string => $record->operation_service_order_id !== null ? 'Orden #'.$record->operation_service_order_id : null),
                TextColumn::make('is_covered')
                    ->label('Cobertura')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Cubierto' : 'No cubierto')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                TextColumn::make('existence')
                    ->label('Existencia')
                    ->numeric()
                    ->alignCenter()
                    ->placeholder('—')
                    ->description(fn (TelemedicineInventoryShortage $record): ?string => $record->requested_quantity !== null ? 'Indicada: '.$record->requested_quantity : null)
                    ->toggleable(),
                TextColumn::make('warehouse')
                    ->label('Almacén')
                    ->placeholder('Catálogo')
                    ->toggleable(),
                TextColumn::make('doctor_name')
                    ->label('Médico')
                    ->placeholder('—')
                    ->wrap()
                    ->searchable(),
                TextColumn::make('patient_name')
                    ->label('Paciente')
                    ->description(fn (TelemedicineInventoryShortage $record): ?string => $record->patient_identification)
                    ->placeholder('—')
                    ->wrap()
                    ->searchable(['patient_name', 'patient_identification']),
                TextColumn::make('case_code')
                    ->label('Caso')
                    ->badge()
                    ->color('info')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => TelemedicineInventoryShortage::statusLabel($state))
                    ->color(fn (?string $state): string => TelemedicineInventoryShortage::statusColor($state))
                    ->sortable(),
                TextColumn::make('farmadocTransferOrder.order_number')
                    ->label('Pedido')
                    ->badge()
                    ->color('primary')
                    ->fontFamily('mono')
                    ->url(fn (TelemedicineInventoryShortage $record): ?string => $record->farmadoc_transfer_order_id !== null && FarmadocTransferOrderResource::canAccess()
                        ? FarmadocTransferOrderResource::getUrl('view', ['record' => $record->farmadoc_transfer_order_id])
                        : null)
                    ->description(fn (TelemedicineInventoryShortage $record): ?string => $record->added_to_order_at?->format('d/m/Y H:i'))
                    ->placeholder(fn (TelemedicineInventoryShortage $record): string => $record->canBeOrdered() ? 'Sin pedido' : '—')
                    ->toggleable(),
                TextColumn::make('farmadoc_sync_status')
                    ->label('Farmadoc')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => TelemedicineInventoryShortage::syncLabel($state))
                    ->color(fn (?string $state): string => TelemedicineInventoryShortage::syncColor($state))
                    ->tooltip(fn (TelemedicineInventoryShortage $record): ?string => match ($record->farmadoc_sync_status) {
                        TelemedicineInventoryShortage::SYNC_DONE => 'Registrada en «Fallas de existencia» de Farmadoc'.($record->farmadoc_synced_at ? ' el '.$record->farmadoc_synced_at->format('d/m/Y H:i') : '').'.',
                        TelemedicineInventoryShortage::SYNC_FAILED => 'No se pudo enviar: '.($record->farmadoc_sync_error ?: 'sin detalle').' Use «Reenviar a Farmadoc».',
                        TelemedicineInventoryShortage::SYNC_PENDING => 'En cola para enviarse a Farmadoc.'.(filled($record->farmadoc_sync_error) ? ' Último error: '.$record->farmadoc_sync_error : ''),
                        TelemedicineInventoryShortage::SYNC_NOT_APPLICABLE => 'Falla del inventario local: no es de una sucursal de Farmadoc.',
                        default => null,
                    })
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('reviewed_at')
                    ->label('Revisada')
                    ->dateTime('d/m/Y H:i')
                    ->description(fn (TelemedicineInventoryShortage $record): ?string => $record->reviewed_by_name)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Estado')
                    ->options(TelemedicineInventoryShortage::statusOptions())
                    ->default(TelemedicineInventoryShortage::STATUS_PENDING),
                TernaryFilter::make('in_order')
                    ->label('Pedido')
                    ->trueLabel('Con pedido')
                    ->falseLabel('Sin pedido')
                    ->placeholder('Todas')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('farmadoc_transfer_order_id'),
                        false: fn (Builder $query): Builder => $query->whereNull('farmadoc_transfer_order_id'),
                        blank: fn (Builder $query): Builder => $query,
                    ),
                SelectFilter::make('reason')
                    ->label('Motivo')
                    ->options(TelemedicineInventoryShortage::reasonOptions()),
                SelectFilter::make('origin')
                    ->label('Origen')
                    ->options(TelemedicineInventoryShortage::originOptions()),
                SelectFilter::make('farmadoc_sync_status')
                    ->label('Farmadoc')
                    ->options(TelemedicineInventoryShortage::syncOptions()),
                TernaryFilter::make('is_covered')
                    ->label('Cobertura')
                    ->trueLabel('Cubierto')
                    ->falseLabel('No cubierto')
                    ->placeholder('Todas'),
                SelectFilter::make('warehouse')
                    ->label('Almacén')
                    ->options(fn (): array => TelemedicineInventoryShortage::query()
                        ->whereNotNull('warehouse')
                        ->distinct()
                        ->orderBy('warehouse')
                        ->pluck('warehouse', 'warehouse')
                        ->all()),
                SelectFilter::make('doctor_name')
                    ->label('Médico')
                    ->searchable()
                    ->options(fn (): array => TelemedicineInventoryShortage::query()
                        ->whereNotNull('doctor_name')
                        ->distinct()
                        ->orderBy('doctor_name')
                        ->pluck('doctor_name', 'doctor_name')
                        ->all()),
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
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('farmadocTransferOrder:id,order_number,status'))
            ->recordActions([
                ViewAction::make()->label('Ver')->modalWidth(Width::FourExtraLarge),
                AddShortagesToOrderAction::make(),
                ActionGroup::make([
                    InventoryShortageActions::markReviewed(),
                    InventoryShortageActions::resyncFarmadoc(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    InventoryShortageActions::markReviewedBulk(),
                    AddShortagesToOrderAction::makeBulk(),
                    InventoryShortageActions::syncFarmadocBulk(),
                ]),
            ])
            ->emptyStateHeading('No hay fallas de inventario')
            ->emptyStateDescription('Se registran cuando un médico, en la consulta de telemedicina, receta un medicamento que agregó a mano o que está sin existencia.');
    }
}
