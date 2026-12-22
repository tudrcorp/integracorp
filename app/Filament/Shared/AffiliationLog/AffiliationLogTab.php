<?php

declare(strict_types=1);

namespace App\Filament\Shared\AffiliationLog;

use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * Pestaña «Bitácora» dentro de la ficha de una afiliación (individual o corporativa). Las
 * fichas de Negocios y Administración muestran todo en pestañas propias y no la lista de
 * relaciones de abajo, así que la bitácora se incrusta aquí. Carga diferida: no pesa en la
 * apertura de la ficha.
 */
final class AffiliationLogTab
{
    public const KEY = 'bitacora';

    public static function make(): Tab
    {
        return Tab::make('Bitácora')
            ->icon(Heroicon::OutlinedClock)
            ->schema([
                Livewire::make(AffiliationLogRelationManager::class, fn (Model $record, mixed $livewire): array => [
                    'ownerRecord' => $record,
                    'pageClass' => is_object($livewire) ? $livewire::class : (string) $livewire,
                ])
                    ->key('affiliation-log')
                    ->lazy()
                    ->columnSpanFull(),
            ]);
    }
}
