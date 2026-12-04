<?php

declare(strict_types=1);

namespace App\Filament\Business\Pages;

use App\Filament\Shared\Theme\Pages\ThemeSettingsPage;
use UnitEnum;

/**
 * En Negocios, «Tema» vive en CONFIGURACIÓN junto a la Galería de imágenes.
 */
class Tema extends ThemeSettingsPage
{
    protected static string|UnitEnum|null $navigationGroup = 'CONFIGURACIÓN';
}
