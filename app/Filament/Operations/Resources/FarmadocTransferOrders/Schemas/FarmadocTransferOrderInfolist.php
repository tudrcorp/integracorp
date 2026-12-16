<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocTransferOrders\Schemas;

use App\Models\FarmadocTransferOrder;
use App\Support\Farmadoc\FarmadocManualOrderItems;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;

final class FarmadocTransferOrderInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Estado')
                    ->icon(Heroicon::OutlinedSignal)
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(['default' => 1, 'sm' => 2, 'lg' => 4])
                            ->schema([
                                TextEntry::make('status')
                                    ->label('Estado')
                                    ->badge()
                                    ->formatStateUsing(fn (?string $state): string => FarmadocTransferOrder::statusLabel($state))
                                    ->color(fn (?string $state): string => FarmadocTransferOrder::statusColor($state)),
                                TextEntry::make('transfer_code')
                                    ->label('Traslado en Farmadoc')
                                    ->placeholder('Aún no creado')
                                    ->fontFamily(FontFamily::Mono)
                                    ->helperText(fn (FarmadocTransferOrder $record): ?string => $record->transfer_status),
                                TextEntry::make('service_order_number')
                                    ->label('Orden de servicio')
                                    ->placeholder('—')
                                    ->fontFamily(FontFamily::Mono),
                                TextEntry::make('destination_branch_name')
                                    ->label('Sucursal destino')
                                    ->state(fn (FarmadocTransferOrder $record): string => $record->destinationLabel())
                                    ->icon(Heroicon::OutlinedBuildingStorefront)
                                    ->weight(FontWeight::SemiBold),
                                TextEntry::make('created_by_name')
                                    ->label('Pedido por')
                                    ->helperText(fn (FarmadocTransferOrder $record): ?string => $record->created_at?->format('d/m/Y h:i a')),
                                TextEntry::make('items_count')
                                    ->label('Productos')
                                    ->helperText(fn (FarmadocTransferOrder $record): string => number_format((float) $record->units_count, 0, ',', '.').' unidades'
                                        .(($manual = count(FarmadocManualOrderItems::clean($record->manual_items))) > 0 ? ' · '.$manual.' no catalogado(s)' : '')),
                                TextEntry::make('items_without_stock')
                                    ->label('Sin existencia al pedir')
                                    ->badge()
                                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'gray'),
                                TextEntry::make('status_checked_at')
                                    ->label('Consultado en Farmadoc')
                                    ->since()
                                    ->placeholder('Nunca'),
                                TextEntry::make('notes')
                                    ->label('Nota para Farmadoc')
                                    ->placeholder('—')
                                    ->columnSpanFull(),
                                TextEntry::make('status_check_error')
                                    ->label('Último error de conexión')
                                    ->color('danger')
                                    ->visible(fn (FarmadocTransferOrder $record): bool => filled($record->status_check_error))
                                    ->columnSpanFull(),
                            ]),
                    ]),
                Section::make('Notas de entrega y de recibido')
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->description('Las emite Farmadoc con el mismo número en los dos sistemas. Imprímalas para firmarlas al recibir.')
                    ->visible(fn (FarmadocTransferOrder $record): bool => in_array($record->status, [
                        FarmadocTransferOrder::STATUS_IN_PROGRESS,
                        FarmadocTransferOrder::STATUS_DIFFERENCE,
                        FarmadocTransferOrder::STATUS_COMPLETED,
                        FarmadocTransferOrder::STATUS_CANCELLED,
                    ], true) || filled($record->documents))
                    ->columnSpanFull()
                    ->schema([
                        ViewEntry::make('documents')
                            ->hiddenLabel()
                            ->view('filament.operations.farmadoc-transfer-orders.documents'),
                    ]),
                Section::make('Lo pedido y lo que viene en el traslado')
                    ->icon(Heroicon::OutlinedArrowsRightLeft)
                    ->description(fn (FarmadocTransferOrder $record): string => $record->transfer_lines !== null && $record->transfer_code !== null
                        ? 'Compare con lo que recibió. Las líneas resaltadas no llegan completas.'
                        : 'Cuando Farmadoc cree el traslado verá aquí lo que envía de cada producto.')
                    ->columnSpanFull()
                    ->schema([
                        ViewEntry::make('comparison')
                            ->hiddenLabel()
                            ->view('filament.operations.farmadoc-transfer-orders.comparison'),
                    ]),
                Section::make('Atendido por Farmadoc')
                    ->icon(Heroicon::OutlinedCheckBadge)
                    ->description('Pedido solo con productos no catalogados: no lleva traslado. Farmadoc lo gestionó aparte.')
                    ->visible(fn (FarmadocTransferOrder $record): bool => $record->isManuallyResolved())
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('manual_resolution.note')
                            ->label('Cómo se atendió')
                            ->helperText(fn (FarmadocTransferOrder $record): string => 'Por '.($record->manual_resolution['resolved_by'] ?? '—')
                                .(isset($record->manual_resolution['resolved_at']) ? ' el '.\Illuminate\Support\Carbon::parse($record->manual_resolution['resolved_at'])->timezone((string) config('app.timezone'))->format('d/m/Y h:i a') : '')),
                    ]),
                Section::make('Productos no catalogados')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->description('Escritos a mano porque no existen en Farmadoc. Van en el pedido como informativos: Farmadoc los gestiona aparte y no entran en el traslado.')
                    ->visible(fn (FarmadocTransferOrder $record): bool => FarmadocManualOrderItems::clean($record->manual_items) !== [])
                    ->columnSpanFull()
                    ->schema([
                        ViewEntry::make('manual_items')
                            ->hiddenLabel()
                            ->view('filament.operations.farmadoc-transfer-orders.manual-items'),
                    ]),
                                Section::make('Diferencia reportada')
                    ->icon(Heroicon::OutlinedExclamationTriangle)
                    ->visible(fn (FarmadocTransferOrder $record): bool => filled($record->difference_note))
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('difference_note')
                            ->label(fn (FarmadocTransferOrder $record): string => $record->difference_current
                                ? 'Pendiente de corrección en Farmadoc'
                                : 'Farmadoc ya corrigió el traslado: valídelo de nuevo')
                            ->helperText(fn (FarmadocTransferOrder $record): ?string => $record->difference_reported_at !== null
                                ? 'Reportado por '.($record->difference_reported_by ?? '—').' el '.$record->difference_reported_at->format('d/m/Y h:i a')
                                : null),
                    ]),
                Section::make('Aprobación')
                    ->icon(Heroicon::OutlinedCheckBadge)
                    ->visible(fn (FarmadocTransferOrder $record): bool => $record->approved_at !== null || $record->status === FarmadocTransferOrder::STATUS_COMPLETED)
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(['default' => 1, 'sm' => 2])
                            ->schema([
                                TextEntry::make('approved_by_name')->label('Aprobado por')->placeholder('—'),
                                TextEntry::make('completed_at')->label('Inventario movido')->dateTime('d/m/Y h:i a')->placeholder('—'),
                            ]),
                    ]),
            ]);
    }
}
