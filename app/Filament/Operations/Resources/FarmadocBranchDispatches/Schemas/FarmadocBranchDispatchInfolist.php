<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocBranchDispatches\Schemas;

use App\Filament\Operations\Resources\OperationCoordinationServices\OperationCoordinationServiceResource;
use App\Filament\Operations\Resources\OperationServiceOrders\OperationServiceOrderResource;
use App\Models\FarmadocBranchDispatch;
use App\Support\Operations\CoordinationServiceQuoteManager;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;

class FarmadocBranchDispatchInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Descuento')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->schema([
                        TextEntry::make('reference')->label('Referencia')->weight(FontWeight::SemiBold)->copyable()
                            ->helperText('En Farmadoc: Movimientos de inventario, tipo «Despacho a aliado», con esta referencia.'),
                        TextEntry::make('status')
                            ->label('Estado')
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => FarmadocBranchDispatch::statusLabel($state))
                            ->color(fn (?string $state): string => FarmadocBranchDispatch::statusColor($state))
                            ->helperText(fn (FarmadocBranchDispatch $record): ?string => (int) $record->attempts > 0 ? $record->attempts.' intento(s)' : null),
                        TextEntry::make('farmadoc_branch_name')->label('Sucursal')->badge()->color('info')
                            ->helperText(fn (FarmadocBranchDispatch $record): string => 'Sucursal #'.$record->farmadoc_branch_id),
                        TextEntry::make('origin')->label('Origen')
                            ->formatStateUsing(fn (?string $state): string => FarmadocBranchDispatch::originOptions()[(string) $state] ?? 'Orden de servicio'),
                        TextEntry::make('operationServiceOrder.order_number')
                            ->label('Orden de servicio')
                            ->placeholder('—')
                            ->color('primary')
                            ->url(fn (FarmadocBranchDispatch $record): ?string => filled($record->operation_service_order_id)
                                ? OperationServiceOrderResource::getUrl('view', ['record' => $record->operation_service_order_id])
                                : null),
                        TextEntry::make('quote_number')
                            ->label('Cotización')
                            ->state(fn (FarmadocBranchDispatch $record): string => $record->quote !== null
                                ? CoordinationServiceQuoteManager::formatCoordinationQuoteNumber((int) $record->quote->getKey())
                                : 'Sin cotización'),
                        TextEntry::make('operationCoordinationService.patient')
                            ->label('Paciente')
                            ->placeholder('—')
                            ->helperText(fn (FarmadocBranchDispatch $record): ?string => $record->operationCoordinationService?->ci_patient),
                        TextEntry::make('operationCoordinationService.telemedicineCase.code')
                            ->label('Caso / servicio')
                            ->placeholder('—')
                            ->color('primary')
                            ->url(fn (FarmadocBranchDispatch $record): ?string => filled($record->operation_coordination_service_id)
                                ? OperationCoordinationServiceResource::getUrl('view', ['record' => $record->operation_coordination_service_id])
                                : null),
                        TextEntry::make('requested_by')->label('Entregó')->placeholder('—'),
                        TextEntry::make('created_at')->label('Registrado')->dateTime('d/m/Y H:i'),
                        TextEntry::make('applied_at')->label('Aplicado en Farmadoc')->dateTime('d/m/Y H:i')->placeholder('—'),
                        TextEntry::make('last_error')
                            ->label('Último error')
                            ->color('danger')
                            ->visible(fn (FarmadocBranchDispatch $record): bool => filled($record->last_error) && ! $record->isApplied())
                            ->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
                Section::make('Medicamentos')
                    ->icon(Heroicon::OutlinedBeaker)
                    ->description(fn (FarmadocBranchDispatch $record): string => $record->isApplied()
                        ? 'Lo que faltó quedó registrado en Fallas de inventario (al entregar).'
                        : 'Lo descontado se verá cuando Farmadoc aplique el descuento.')
                    ->schema([
                        RepeatableEntry::make('line_summaries')
                            ->hiddenLabel()
                            ->state(fn (FarmadocBranchDispatch $record): array => $record->lineSummaries())
                            ->schema([
                                TextEntry::make('name')->label('Medicamento')->weight(FontWeight::SemiBold)->columnSpan(2),
                                TextEntry::make('requested')->label('Pedido'),
                                TextEntry::make('dispatched')->label('Descontado')->placeholder('—'),
                                TextEntry::make('shortfall')->label('Faltó')->placeholder('—')
                                    ->color(fn (mixed $state): string => (float) $state > 0 ? 'danger' : 'gray'),
                                TextEntry::make('status')->label('Resultado')
                                    ->formatStateUsing(fn (?string $state): string => FarmadocBranchDispatch::lineStatusLabel($state))
                                    ->placeholder('—'),
                            ])
                            ->columns(6),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
