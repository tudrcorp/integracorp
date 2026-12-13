<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocBranchTransfers\Tables;

use App\Filament\Operations\Resources\FarmadocBranchTransfers\FarmadocBranchTransferResource;
use App\Models\FarmadocBranchTransfer;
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

final class FarmadocBranchTransfersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('transfer_number')
                    ->label('Traslado')
                    ->fontFamily(FontFamily::Mono)
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (FarmadocBranchTransfer $record): ?string => $record->transfer_code !== null ? 'Farmadoc '.$record->transfer_code : null)
                    ->searchable(['transfer_number', 'transfer_code'])
                    ->copyable(),
                TextColumn::make('origin_branch_name')
                    ->label('Origen')
                    ->icon(Heroicon::OutlinedBuildingStorefront)
                    ->iconColor('gray')
                    ->wrap()
                    ->searchable(),
                TextColumn::make('destination_branch_name')
                    ->label('Destino')
                    ->icon(Heroicon::OutlinedMapPin)
                    ->iconColor('gray')
                    ->wrap()
                    ->searchable(),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => FarmadocBranchTransfer::statusLabel($state))
                    ->color(fn (?string $state): string => FarmadocBranchTransfer::statusColor($state)),
                TextColumn::make('items_count')
                    ->label('Productos')
                    ->numeric()
                    ->alignEnd()
                    ->description(fn (FarmadocBranchTransfer $record): string => number_format((float) $record->units_count, 0, ',', '.').' unidades'),
                TextColumn::make('created_by_name')
                    ->label('Solicitado por')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('created_at')
                    ->label('Fecha')
                    ->dateTime('d/m/Y h:i a')
                    ->sortable(),
                TextColumn::make('completed_by')
                    ->label('Completado por')
                    ->placeholder('—')
                    ->description(fn (FarmadocBranchTransfer $record): ?string => $record->completed_at?->format('d/m/Y h:i a'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Estado')
                    ->options(FarmadocBranchTransfer::statusOptions())
                    ->native(false),
                SelectFilter::make('origin_branch_name')
                    ->label('Origen')
                    ->options(fn (): array => self::branchOptions('origin_branch_name'))
                    ->searchable()
                    ->native(false),
                SelectFilter::make('destination_branch_name')
                    ->label('Destino')
                    ->options(fn (): array => self::branchOptions('destination_branch_name'))
                    ->searchable()
                    ->native(false),
                Filter::make('created_at')
                    ->label('Fecha')
                    ->schema([
                        DatePicker::make('from')->label('Desde')->native(false)->displayFormat('d/m/Y'),
                        DatePicker::make('until')->label('Hasta')->native(false)->displayFormat('d/m/Y'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '<=', $date)))
                    ->indicateUsing(fn (array $data): ?string => match (true) {
                        filled($data['from'] ?? null) && filled($data['until'] ?? null) => 'Del '.date('d/m/Y', (int) strtotime($data['from'])).' al '.date('d/m/Y', (int) strtotime($data['until'])),
                        filled($data['from'] ?? null) => 'Desde '.date('d/m/Y', (int) strtotime($data['from'])),
                        filled($data['until'] ?? null) => 'Hasta '.date('d/m/Y', (int) strtotime($data['until'])),
                        default => null,
                    }),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                ViewAction::make()->label('Abrir'),
            ])
            ->recordUrl(fn (FarmadocBranchTransfer $record): string => FarmadocBranchTransferResource::getUrl('view', ['record' => $record]))
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(25)
            ->emptyStateIcon(Heroicon::OutlinedTruck)
            ->emptyStateHeading('Aún no hay traslados')
            ->emptyStateDescription('Se solicitan desde Inventario TDG: elija la sucursal de origen, marque los productos y use «Trasladar seleccionados».');
    }

    /**
     * @return array<string, string>
     */
    private static function branchOptions(string $column): array
    {
        return FarmadocBranchTransfer::query()
            ->distinct()
            ->orderBy($column)
            ->limit(200)
            ->pluck($column, $column)
            ->all();
    }
}
