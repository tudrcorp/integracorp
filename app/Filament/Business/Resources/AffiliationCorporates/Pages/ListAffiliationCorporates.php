<?php

declare(strict_types=1);

namespace App\Filament\Business\Resources\AffiliationCorporates\Pages;

use App\Filament\Business\Resources\AffiliationCorporates\AffiliationCorporateResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

/**
 * Tabla de afiliaciones corporativas. Las cifras viven en {@see AffiliationCorporatesDashboard}.
 */
class ListAffiliationCorporates extends ListRecords
{
    protected static string $resource = AffiliationCorporateResource::class;

    protected static ?string $title = 'Afiliaciones Corporativas';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('dashboard')
                ->label('Dashboard')
                ->icon(Heroicon::OutlinedPresentationChartBar)
                ->color('primary')
                ->url(fn (): string => AffiliationCorporatesDashboard::getUrl()),
        ];
    }
}
