<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocInventoryAdjustments\Tables;

use App\Models\FarmadocInventoryAdjustment;
use App\Support\Farmadoc\FarmadocMeneGrandeInventory;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class FarmadocInventoryAdjustmentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('adjustment_number')
                    ->label('Ajuste')
                    ->fontFamily(FontFamily::Mono)
                    ->weight(FontWeight::SemiBold)
                    ->searchable()
                    ->copyable(),
                TextColumn::make('created_at')
                    ->label('Fecha')
                    ->dateTime('d/m/Y h:i a')
                    ->sortable(),
                TextColumn::make('branch_name')
                    ->label('Sucursal')
                    ->icon(Heroicon::OutlinedBuildingStorefront)
                    ->iconColor('gray')
                    ->wrap()
                    ->searchable(),
                TextColumn::make('direction')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => FarmadocInventoryAdjustment::directionLabel($state))
                    ->color(fn (?string $state): string => $state === FarmadocInventoryAdjustment::DIRECTION_INCREASE ? 'success' : 'danger')
                    ->icon(fn (?string $state): Heroicon => $state === FarmadocInventoryAdjustment::DIRECTION_INCREASE ? Heroicon::OutlinedArrowTrendingUp : Heroicon::OutlinedArrowTrendingDown),
                TextColumn::make('reason_label')
                    ->label('Motivo')
                    ->description(fn (FarmadocInventoryAdjustment $record): string => str($record->notes)->limit(70)->toString())
                    ->wrap()
                    ->searchable(['reason_label', 'notes']),
                TextColumn::make('items_count')
                    ->label('Productos')
                    ->alignCenter()
                    ->description(fn (FarmadocInventoryAdjustment $record): string => ($record->isIncrease() ? '+' : '−').FarmadocMeneGrandeInventory::quantity((float) $record->units_count).' u.'),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => FarmadocInventoryAdjustment::statusLabel($state))
                    ->color(fn (?string $state): string => FarmadocInventoryAdjustment::statusColor($state))
                    ->tooltip(fn (FarmadocInventoryAdjustment $record): ?string => $record->error),
                TextColumn::make('created_by_name')
                    ->label('Hecho por')
                    ->searchable()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Estado')
                    ->options(FarmadocInventoryAdjustment::statusOptions()),
                SelectFilter::make('direction')
                    ->label('Tipo')
                    ->options([
                        FarmadocInventoryAdjustment::DIRECTION_INCREASE => 'Aumento',
                        FarmadocInventoryAdjustment::DIRECTION_DECREASE => 'Disminución',
                    ]),
                SelectFilter::make('branch_id')
                    ->label('Sucursal')
                    ->options(fn (): array => FarmadocInventoryAdjustment::query()
                        ->select(['branch_id', 'branch_name'])
                        ->distinct()
                        ->orderBy('branch_name')
                        ->pluck('branch_name', 'branch_id')
                        ->all()),
                Filter::make('created_at')
                    ->label('Fecha')
                    ->schema([
                        DatePicker::make('from')->label('Desde')->native(false)->displayFormat('d/m/Y'),
                        DatePicker::make('until')->label('Hasta')->native(false)->displayFormat('d/m/Y'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $date): Builder => $q->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date): Builder => $q->whereDate('created_at', '<=', $date))),
            ])
            ->recordActions([
                ViewAction::make()->label('Abrir'),
            ])
            ->emptyStateIcon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->emptyStateHeading('Aún no hay ajustes de inventario')
            ->emptyStateDescription('Use «Nuevo ajuste» para aumentar o disminuir la existencia de una sucursal TDG con su motivo.');
    }
}
