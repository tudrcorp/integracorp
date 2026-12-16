<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocTransferOrders\Tables;

use App\Filament\Operations\Resources\FarmadocTransferOrders\FarmadocTransferOrderResource;
use App\Models\FarmadocTransferOrder;
use Filament\Actions\ViewAction;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

final class FarmadocTransferOrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('order_number')
                    ->label('Pedido')
                    ->fontFamily(FontFamily::Mono)
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (FarmadocTransferOrder $record): ?string => $record->service_order_number !== null ? 'OS '.$record->service_order_number : null)
                    ->searchable()
                    ->copyable(),
                TextColumn::make('destination_branch_name')
                    ->label('Sucursal destino')
                    ->placeholder('—')
                    ->wrap()
                    ->searchable(),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => FarmadocTransferOrder::statusLabel($state))
                    ->color(fn (?string $state): string => FarmadocTransferOrder::statusColor($state)),
                TextColumn::make('transfer_code')
                    ->label('Traslado')
                    ->placeholder('Sin traslado')
                    ->description(fn (FarmadocTransferOrder $record): ?string => $record->transfer_status)
                    ->searchable(),
                TextColumn::make('items_count')
                    ->label('Productos')
                    ->numeric()
                    ->alignEnd()
                    ->description(function (FarmadocTransferOrder $record): ?string {
                        $manual = is_array($record->manual_items) ? count($record->manual_items) : 0;
                        $parts = array_filter([
                            $record->items_without_stock > 0 ? $record->items_without_stock.' sin existencia' : null,
                            $manual > 0 ? '+'.$manual.' no catalogado(s)' : null,
                        ]);

                        return $parts === [] ? null : implode(' · ', $parts);
                    }),
                TextColumn::make('created_by_name')
                    ->label('Pedido por')
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label('Fecha')
                    ->dateTime('d/m/Y h:i a')
                    ->sortable(),
                TextColumn::make('approved_by_name')
                    ->label('Aprobado por')
                    ->placeholder('—')
                    ->description(fn (FarmadocTransferOrder $record): ?string => $record->approved_at?->format('d/m/Y h:i a'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('destination_branch_name')
                    ->label('Sucursal destino')
                    ->options(fn (): array => FarmadocTransferOrder::query()
                        ->whereNotNull('destination_branch_name')
                        ->distinct()
                        ->orderBy('destination_branch_name')
                        ->limit(200)
                        ->pluck('destination_branch_name', 'destination_branch_name')
                        ->all())
                    ->searchable()
                    ->native(false),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                ViewAction::make()->label('Abrir'),
            ])
            ->recordUrl(fn (FarmadocTransferOrder $record): string => FarmadocTransferOrderResource::getUrl('view', ['record' => $record]))
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading('Aún no hay pedidos')
            ->emptyStateDescription('Use «Nuevo pedido», elija la sucursal destino y pida reposición desde Las Delicias.');
    }
}
