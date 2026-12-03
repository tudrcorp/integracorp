<?php

declare(strict_types=1);

namespace App\Filament\Business\Resources\Affiliations\Pages;

use App\Filament\Business\Resources\Affiliations\AffiliationResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

/**
 * Tabla de afiliaciones individuales. Las cifras viven en {@see AffiliationsDashboard}.
 */
class ListAffiliations extends ListRecords
{
    protected static string $resource = AffiliationResource::class;

    protected static ?string $title = 'Afiliaciones Individuales';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('dashboard')
                ->label('Dashboard')
                ->icon(Heroicon::OutlinedPresentationChartBar)
                ->color('primary')
                ->url(fn (): string => AffiliationsDashboard::getUrl()),
        ];
    }
}
