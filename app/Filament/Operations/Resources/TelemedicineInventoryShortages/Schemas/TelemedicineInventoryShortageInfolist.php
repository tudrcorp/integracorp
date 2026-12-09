<?php

namespace App\Filament\Operations\Resources\TelemedicineInventoryShortages\Schemas;

use App\Models\TelemedicineInventoryShortage;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;

class TelemedicineInventoryShortageInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Medicamento')
                    ->icon(Heroicon::OutlinedArchiveBoxXMark)
                    ->schema([
                        TextEntry::make('medicine')->label('Medicamento recetado')->weight(FontWeight::SemiBold)->columnSpan(2),
                        TextEntry::make('reason')
                            ->label('Motivo')
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => TelemedicineInventoryShortage::reasonLabel($state))
                            ->color(fn (?string $state): string => TelemedicineInventoryShortage::reasonColor($state)),
                        TextEntry::make('status')
                            ->label('Estado')
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => TelemedicineInventoryShortage::statusLabel($state))
                            ->color(fn (?string $state): string => TelemedicineInventoryShortage::statusColor($state)),
                        TextEntry::make('origin')
                            ->label('Origen')
                            ->formatStateUsing(fn (?string $state): string => TelemedicineInventoryShortage::originLabel($state)),
                        TextEntry::make('operation_service_order_id')->label('Orden de servicio')->prefix('#')->placeholder('—'),
                        TextEntry::make('is_covered')
                            ->label('Cobertura')
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Cubierto' : 'No cubierto'),
                        TextEntry::make('warehouse')->label('Almacén')->placeholder('Catálogo (sin almacén)'),
                        TextEntry::make('existence')->label('Existencia al recetar')->placeholder('—'),
                        TextEntry::make('requested_quantity')->label('Cantidad indicada')->placeholder('—'),
                        TextEntry::make('farmadoc_sync_status')
                            ->label('Farmadoc')
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => TelemedicineInventoryShortage::syncLabel($state))
                            ->color(fn (?string $state): string => TelemedicineInventoryShortage::syncColor($state))
                            ->helperText(fn (TelemedicineInventoryShortage $record): ?string => $record->farmadoc_sync_status === TelemedicineInventoryShortage::SYNC_DONE
                                ? 'Fallas de existencia #'.$record->farmadoc_failure_id.' · '.$record->farmadoc_synced_at?->format('d/m/Y H:i')
                                : $record->farmadoc_sync_error)
                            ->placeholder('—')
                            ->columnSpan(2),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
                Section::make('Origen')
                    ->icon(Heroicon::OutlinedUserGroup)
                    ->schema([
                        TextEntry::make('doctor_name')->label('Médico')->placeholder('—'),
                        TextEntry::make('patient_name')
                            ->label('Paciente')
                            ->helperText(fn (TelemedicineInventoryShortage $record): ?string => $record->patient_identification)
                            ->placeholder('—'),
                        TextEntry::make('case_code')->label('Caso')->badge()->color('info')->placeholder('—'),
                        TextEntry::make('created_at')
                            ->label('Registrada')
                            ->dateTime('d/m/Y H:i')
                            ->helperText(fn (TelemedicineInventoryShortage $record): ?string => $record->created_by),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
                Section::make('Revisión')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->visible(fn (TelemedicineInventoryShortage $record): bool => ! $record->isPending())
                    ->schema([
                        TextEntry::make('reviewed_by_name')
                            ->label('Revisada por')
                            ->helperText(fn (TelemedicineInventoryShortage $record): ?string => $record->reviewed_at?->format('d/m/Y H:i'))
                            ->placeholder('—'),
                        TextEntry::make('review_notes')->label('Nota')->placeholder('—')->columnSpan(3),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
            ]);
    }
}
