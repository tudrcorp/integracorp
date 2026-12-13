<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocInventoryAdjustments\Schemas;

use App\Models\FarmadocInventoryAdjustment;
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

final class FarmadocInventoryAdjustmentInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Ajuste')
                    ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(['default' => 1, 'sm' => 2, 'lg' => 4])
                            ->schema([
                                TextEntry::make('status')
                                    ->label('Estado')
                                    ->badge()
                                    ->formatStateUsing(fn (?string $state): string => FarmadocInventoryAdjustment::statusLabel($state))
                                    ->color(fn (?string $state): string => FarmadocInventoryAdjustment::statusColor($state)),
                                TextEntry::make('branch_name')
                                    ->label('Sucursal')
                                    ->icon(Heroicon::OutlinedBuildingStorefront)
                                    ->weight(FontWeight::SemiBold),
                                TextEntry::make('direction')
                                    ->label('Tipo')
                                    ->badge()
                                    ->formatStateUsing(fn (?string $state): string => FarmadocInventoryAdjustment::directionLabel($state))
                                    ->color(fn (?string $state): string => $state === FarmadocInventoryAdjustment::DIRECTION_INCREASE ? 'success' : 'danger'),
                                TextEntry::make('reason_label')
                                    ->label('Motivo'),
                                TextEntry::make('created_by_name')
                                    ->label('Hecho por')
                                    ->helperText(fn (FarmadocInventoryAdjustment $record): ?string => $record->created_at?->format('d/m/Y h:i a')),
                                TextEntry::make('applied_at')
                                    ->label('Aplicado en Farmadoc')
                                    ->dateTime('d/m/Y h:i a')
                                    ->placeholder('Aún no'),
                                TextEntry::make('items_count')
                                    ->label('Productos')
                                    ->helperText(fn (FarmadocInventoryAdjustment $record): string => ($record->isIncrease() ? '+' : '−').FarmadocMeneGrandeInventory::quantity((float) $record->units_count).' unidades'),
                                TextEntry::make('adjustment_number')
                                    ->label('Número')
                                    ->fontFamily(FontFamily::Mono)
                                    ->copyable(),
                                TextEntry::make('notes')
                                    ->label('Explicación')
                                    ->columnSpanFull(),
                                TextEntry::make('error')
                                    ->label(fn (FarmadocInventoryAdjustment $record): string => $record->status === FarmadocInventoryAdjustment::STATUS_REJECTED ? 'Motivo del rechazo' : 'Último error de conexión')
                                    ->color('danger')
                                    ->visible(fn (FarmadocInventoryAdjustment $record): bool => filled($record->error))
                                    ->columnSpanFull(),
                            ]),
                    ]),
                Section::make('Productos')
                    ->icon(Heroicon::OutlinedCube)
                    ->description('Lo ajustado y la existencia antes y después que informó Farmadoc.')
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('lines')
                            ->hiddenLabel()
                            ->state(fn (FarmadocInventoryAdjustment $record): array => self::lines($record))
                            ->table([
                                TableColumn::make('Producto'),
                                TableColumn::make('Código'),
                                TableColumn::make('Ajuste'),
                                TableColumn::make('Existencia antes'),
                                TableColumn::make('Existencia después'),
                                TableColumn::make('Costo indicado'),
                            ])
                            ->schema([
                                TextEntry::make('name'),
                                TextEntry::make('code')->fontFamily(FontFamily::Mono)->placeholder('—'),
                                TextEntry::make('delta')->weight(FontWeight::SemiBold)->color(fn (FarmadocInventoryAdjustment $record): string => $record->isIncrease() ? 'success' : 'danger'),
                                TextEntry::make('before')->color('gray'),
                                TextEntry::make('after')->weight(FontWeight::Medium),
                                TextEntry::make('unit_cost')->placeholder('—'),
                            ]),
                    ]),
                Section::make('Bitácora')
                    ->icon(Heroicon::OutlinedClock)
                    ->columnSpanFull()
                    ->collapsible()
                    ->schema([
                        RepeatableEntry::make('timeline')
                            ->hiddenLabel()
                            ->state(fn (FarmadocInventoryAdjustment $record): array => self::timeline($record))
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
     * @return list<array{name: string, code: string|null, delta: string, before: string, after: string, unit_cost: string|null}>
     */
    public static function lines(FarmadocInventoryAdjustment $record): array
    {
        $remote = [];

        foreach ($record->result_lines ?? [] as $line) {
            $remote[(int) $line['product_id']] = $line;
        }

        $sign = $record->isIncrease() ? '+' : '−';
        $lines = [];

        foreach ($record->items ?? [] as $item) {
            $result = $remote[(int) $item['product_id']] ?? null;

            $lines[] = [
                'name' => (string) $item['name'],
                'code' => $item['code'] ?? null,
                'delta' => $sign.FarmadocMeneGrandeInventory::quantity((float) $item['quantity']),
                'before' => FarmadocMeneGrandeInventory::quantity((float) ($result['quantity_before'] ?? $item['stock_before'] ?? 0)).($result === null ? ' (al pedir)' : ''),
                'after' => $result !== null ? FarmadocMeneGrandeInventory::quantity((float) $result['quantity_after']) : '—',
                'unit_cost' => isset($item['unit_cost']) && $item['unit_cost'] !== null ? 'US$ '.number_format((float) $item['unit_cost'], 2, ',', '.') : null,
            ];
        }

        return $lines;
    }

    /**
     * @return list<array{label: string, at: string, by: string|null}>
     */
    public static function timeline(FarmadocInventoryAdjustment $record): array
    {
        $timezone = (string) config('app.timezone');

        return array_map(function (array $event) use ($timezone): array {
            try {
                $at = Carbon::parse((string) ($event['at'] ?? ''))->timezone($timezone)->format('d/m/Y h:i a');
            } catch (Throwable) {
                $at = '—';
            }

            return [
                'label' => FarmadocInventoryAdjustment::statusLabel(is_string($event['status'] ?? null) ? $event['status'] : null),
                'at' => $at,
                'by' => is_string($event['by'] ?? null) ? $event['by'] : null,
            ];
        }, array_values(array_filter($record->events ?? [], 'is_array')));
    }
}
