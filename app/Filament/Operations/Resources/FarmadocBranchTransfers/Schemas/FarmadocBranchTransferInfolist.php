<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocBranchTransfers\Schemas;

use App\Models\FarmadocBranchTransfer;
use App\Support\Farmadoc\FarmadocMeneGrandeInventory;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Throwable;

final class FarmadocBranchTransferInfolist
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
                                    ->formatStateUsing(fn (?string $state): string => FarmadocBranchTransfer::statusLabel($state))
                                    ->color(fn (?string $state): string => FarmadocBranchTransfer::statusColor($state)),
                                TextEntry::make('transfer_code')
                                    ->label('Traslado en Farmadoc')
                                    ->placeholder('Aún sin confirmar')
                                    ->fontFamily(FontFamily::Mono)
                                    ->copyable(),
                                TextEntry::make('origin_branch_name')
                                    ->label('Origen')
                                    ->icon(Heroicon::OutlinedBuildingStorefront)
                                    ->weight(FontWeight::SemiBold),
                                TextEntry::make('destination_branch_name')
                                    ->label('Destino')
                                    ->icon(Heroicon::OutlinedMapPin)
                                    ->weight(FontWeight::SemiBold),
                                TextEntry::make('created_by_name')
                                    ->label('Solicitado por')
                                    ->helperText(fn (FarmadocBranchTransfer $record): ?string => $record->created_at?->format('d/m/Y h:i a')),
                                TextEntry::make('items_count')
                                    ->label('Productos')
                                    ->helperText(fn (FarmadocBranchTransfer $record): string => number_format((float) $record->units_count, 0, ',', '.').' unidades'),
                                TextEntry::make('completed_by')
                                    ->label('Completado en Farmadoc por')
                                    ->placeholder('—')
                                    ->helperText(fn (FarmadocBranchTransfer $record): ?string => $record->completed_at?->format('d/m/Y h:i a')),
                                TextEntry::make('status_checked_at')
                                    ->label('Consultado en Farmadoc')
                                    ->since()
                                    ->placeholder('Nunca'),
                                TextEntry::make('cancelled_by')
                                    ->label('Cancelado en Farmadoc por')
                                    ->helperText(fn (FarmadocBranchTransfer $record): ?string => $record->cancelled_at?->format('d/m/Y h:i a'))
                                    ->visible(fn (FarmadocBranchTransfer $record): bool => $record->status === FarmadocBranchTransfer::STATUS_CANCELLED),
                                TextEntry::make('notes')
                                    ->label('Motivo del traslado')
                                    ->placeholder('—')
                                    ->columnSpanFull(),
                                TextEntry::make('status_check_error')
                                    ->label(fn (FarmadocBranchTransfer $record): string => $record->status === FarmadocBranchTransfer::STATUS_REJECTED ? 'Motivo del rechazo' : 'Último error de conexión')
                                    ->color('danger')
                                    ->visible(fn (FarmadocBranchTransfer $record): bool => filled($record->status_check_error))
                                    ->columnSpanFull(),
                            ]),
                    ]),
                Section::make('Productos')
                    ->icon(Heroicon::OutlinedCube)
                    ->description('Lo solicitado, el disponible en origen en ese momento y lo que tiene hoy el traslado en Farmadoc (puede ajustarlo antes de despacharlo).')
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('lines')
                            ->hiddenLabel()
                            ->state(fn (FarmadocBranchTransfer $record): array => self::lines($record))
                            ->table([
                                TableColumn::make('Producto'),
                                TableColumn::make('Código'),
                                TableColumn::make('Solicitado'),
                                TableColumn::make('Disponible al solicitar'),
                                TableColumn::make('En el traslado'),
                            ])
                            ->schema([
                                TextEntry::make('name'),
                                TextEntry::make('code')->fontFamily(FontFamily::Mono)->placeholder('—'),
                                TextEntry::make('quantity'),
                                TextEntry::make('origin_available')->color('gray'),
                                TextEntry::make('in_transfer')
                                    ->weight(FontWeight::Medium),
                            ]),
                    ]),
                Section::make('Bitácora')
                    ->icon(Heroicon::OutlinedClock)
                    ->description('Cada cambio de estado, con fecha y quién lo hizo.')
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('timeline')
                            ->hiddenLabel()
                            ->state(fn (FarmadocBranchTransfer $record): array => self::timeline($record))
                            ->placeholder('Sin movimientos.')
                            ->table([
                                TableColumn::make('Estado'),
                                TableColumn::make('Fecha'),
                                TableColumn::make('Por'),
                            ])
                            ->schema([
                                TextEntry::make('label')->badge()->color('gray'),
                                TextEntry::make('at'),
                                TextEntry::make('by')->placeholder('—'),
                            ]),
                    ]),
            ]);
    }

    /**
     * @return list<array{name: string, code: string|null, quantity: string, origin_available: string, in_transfer: string}>
     */
    public static function lines(FarmadocBranchTransfer $record): array
    {
        $remote = [];

        foreach ($record->transfer_lines ?? [] as $line) {
            $remote[(int) $line['product_id']] = (float) $line['quantity'];
        }

        $confirmed = $record->transfer_lines !== null;
        $lines = [];

        foreach ($record->items ?? [] as $item) {
            $productId = (int) $item['product_id'];

            $lines[] = [
                'name' => (string) $item['name'],
                'code' => $item['code'] ?? null,
                'quantity' => FarmadocMeneGrandeInventory::quantity((float) $item['quantity']),
                'origin_available' => FarmadocMeneGrandeInventory::quantity((float) ($item['origin_available'] ?? 0)),
                'in_transfer' => ! $confirmed ? '—' : (isset($remote[$productId]) ? FarmadocMeneGrandeInventory::quantity($remote[$productId]) : 'Quitado'),
            ];
        }

        foreach ($record->transfer_lines ?? [] as $line) {
            if (! in_array((int) $line['product_id'], array_map(fn (array $item): int => (int) $item['product_id'], $record->items ?? []), true)) {
                $lines[] = [
                    'name' => (string) ($line['name'] ?? 'Producto #'.$line['product_id']),
                    'code' => $line['code'] ?? null,
                    'quantity' => '—',
                    'origin_available' => '—',
                    'in_transfer' => FarmadocMeneGrandeInventory::quantity((float) $line['quantity']).' (agregado en Farmadoc)',
                ];
            }
        }

        return $lines;
    }

    /**
     * @return list<array{label: string, at: string, by: string|null}>
     */
    public static function timeline(FarmadocBranchTransfer $record): array
    {
        $timezone = (string) config('app.timezone');

        return array_map(function (array $event) use ($timezone): array {
            try {
                $at = Carbon::parse((string) ($event['at'] ?? ''))->timezone($timezone)->format('d/m/Y h:i a');
            } catch (Throwable) {
                $at = '—';
            }

            return [
                'label' => FarmadocBranchTransfer::statusLabel(is_string($event['status'] ?? null) ? $event['status'] : null),
                'at' => $at,
                'by' => is_string($event['by'] ?? null) ? $event['by'] : null,
            ];
        }, array_values(array_filter($record->events ?? [], 'is_array')));
    }
}
