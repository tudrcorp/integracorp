<?php

namespace App\Filament\Operations\Resources\TelemedicineInventoryShortages\Pages;

use App\Filament\Operations\Resources\TelemedicineInventoryShortages\TelemedicineInventoryShortageResource;
use Filament\Resources\Pages\ListRecords;

class ListTelemedicineInventoryShortages extends ListRecords
{
    protected static string $resource = TelemedicineInventoryShortageResource::class;

    protected static ?string $title = 'Fallas de inventario';
}
