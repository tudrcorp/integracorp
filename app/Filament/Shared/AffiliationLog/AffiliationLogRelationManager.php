<?php

declare(strict_types=1);

namespace App\Filament\Shared\AffiliationLog;

use App\Models\AffiliationLogEntry;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * «Bitácora» de una afiliación individual o corporativa: todo lo que le pasó a la afiliación
 * y a sus afiliados (cambios de datos, pagos, comprobantes, vouchers, cobranza, documentos,
 * estatus, observaciones y renovaciones), del más reciente al más viejo.
 * Solo lectura: la bitácora no se edita ni se borra.
 */
class AffiliationLogRelationManager extends RelationManager
{
    protected static string $relationship = 'logEntries';

    protected static ?string $title = 'Bitácora';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedClock;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return method_exists($ownerRecord, 'logEntries');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Bitácora de la afiliación')
            ->description('Auditoría de la afiliación: cambios de datos, inclusiones y exclusiones de afiliados, pagos, comprobantes, vouchers, cobranza, documentos, estatus, observaciones y renovaciones.')
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('occurred_at')->orderByDesc('id'))
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->emptyStateIcon(Heroicon::OutlinedClock)
            ->emptyStateHeading('Sin movimientos registrados')
            ->emptyStateDescription('Aquí aparecerá cada cambio relevante, pago o voucher de esta afiliación apenas ocurra.')
            ->columns([
                TextColumn::make('occurred_at')
                    ->label('Fecha')
                    ->dateTime('d/m/Y h:i A')
                    ->description(fn (AffiliationLogEntry $record): string => $record->occurred_at->diffForHumans())
                    ->sortable(),
                TextColumn::make('category')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => AffiliationLogEntry::CATEGORIES[$state] ?? ucfirst($state))
                    ->color(fn (string $state): string => AffiliationLogEntry::CATEGORY_COLORS[$state] ?? 'gray'),
                TextColumn::make('title')
                    ->label('Qué pasó')
                    ->wrap()
                    ->searchable()
                    ->description(fn (AffiliationLogEntry $record): ?string => self::changesPreview($record)),
                TextColumn::make('affiliate_name')
                    ->label('Afiliado')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('user_name')
                    ->label('Quién')
                    ->placeholder('Sistema')
                    ->description(fn (AffiliationLogEntry $record): ?string => self::originLabel($record))
                    ->searchable(),
            ])
            ->filters([
                SelectFilter::make('category')
                    ->label('Tipo')
                    ->multiple()
                    ->options(AffiliationLogEntry::CATEGORIES),
                SelectFilter::make('affiliate_id')
                    ->label('Afiliado')
                    ->searchable()
                    ->options(fn (): array => $this->affiliateOptions()),
                Filter::make('occurred_at')
                    ->label('Fechas')
                    ->schema([
                        DatePicker::make('desde')->label('Desde'),
                        DatePicker::make('hasta')->label('Hasta'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['desde'] ?? null, fn (Builder $query, string $date): Builder => $query->where('occurred_at', '>=', Carbon::parse($date)->startOfDay()))
                        ->when($data['hasta'] ?? null, fn (Builder $query, string $date): Builder => $query->where('occurred_at', '<=', Carbon::parse($date)->endOfDay())))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if ($data['desde'] ?? null) {
                            $indicators['desde'] = 'Desde '.Carbon::parse($data['desde'])->format('d/m/Y');
                        }

                        if ($data['hasta'] ?? null) {
                            $indicators['hasta'] = 'Hasta '.Carbon::parse($data['hasta'])->format('d/m/Y');
                        }

                        return $indicators;
                    }),
            ], layout: FiltersLayout::AboveContentCollapsible)
            ->recordAction('detail')
            ->recordActions([
                Action::make('detail')
                    ->label('Ver detalle')
                    ->icon(Heroicon::OutlinedEye)
                    ->color('gray')
                    ->modalHeading(fn (AffiliationLogEntry $record): string => $record->categoryLabel())
                    ->modalWidth(Width::TwoExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalContent(fn (AffiliationLogEntry $record) => view('filament.shared.affiliation-log.detail', [
                        'entry' => $record,
                        'origin' => self::originLabel($record),
                    ])),
            ]);
    }

    /**
     * Afiliados que aparecen en esta bitácora (para filtrar).
     *
     * @return array<int, string>
     */
    private function affiliateOptions(): array
    {
        return $this->getOwnerRecord()->logEntries()
            ->whereNotNull('affiliate_id')
            ->select(['affiliate_id', 'affiliate_name'])
            ->distinct()
            ->orderBy('affiliate_name')
            ->limit(500)
            ->get()
            ->mapWithKeys(fn (AffiliationLogEntry $entry): array => [(int) $entry->affiliate_id => (string) ($entry->affiliate_name ?: 'Afiliado #'.$entry->affiliate_id)])
            ->all();
    }

    private static function changesPreview(AffiliationLogEntry $record): ?string
    {
        $changes = (array) ($record->details['changes'] ?? []);

        if ($changes === [] || str_ends_with($record->event, '.created')) {
            return null;
        }

        $first = array_slice($changes, 0, 2);
        $text = implode(' · ', array_map(fn (array $change): string => ($change['label'] ?? '').': '.($change['old'] ?? '—').' → '.($change['new'] ?? '—'), $first));

        return mb_strimwidth($text.(count($changes) > 2 ? ' · y '.(count($changes) - 2).' más' : ''), 0, 220, '…');
    }

    private static function originLabel(AffiliationLogEntry $record): ?string
    {
        $panel = match ($record->panel) {
            'business' => 'Negocios',
            'administration' => 'Administración',
            'operations' => 'Operaciones',
            'marketing' => 'Marketing',
            'admin' => 'Administrador',
            'agents' => 'Portal de agentes',
            'master', 'general' => 'Portal de agencias',
            'telemedicina' => 'Telemedicina',
            null, '' => null,
            default => ucfirst((string) $record->panel),
        };

        return $panel ?? match ($record->source) {
            'cola' => 'Proceso automático',
            'consola' => 'Tarea programada',
            'historial' => 'Historial anterior',
            default => null,
        };
    }
}
