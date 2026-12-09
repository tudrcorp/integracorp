<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\FarmadocBranchDispatches\Pages;

use App\Filament\Operations\Resources\FarmadocBranchDispatches\FarmadocBranchDispatchResource;
use Filament\Resources\Pages\ListRecords;

class ListFarmadocBranchDispatches extends ListRecords
{
    protected static string $resource = FarmadocBranchDispatchResource::class;

    protected static ?string $title = 'Descuentos Inventario TDG';
}
