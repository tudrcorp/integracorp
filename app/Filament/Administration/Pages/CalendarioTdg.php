<?php

declare(strict_types=1);

namespace App\Filament\Administration\Pages;

use App\Filament\Business\Pages\CalendarioTdg as BusinessCalendarioTdg;

/**
 * Calendario TDG en este panel: mismas capas, con las pantallas de origen de este panel.
 */
class CalendarioTdg extends BusinessCalendarioTdg
{
    protected static string $agendaPage = AgendaCorporativa::class;

    protected static string $officesPage = CalendariosTdg::class;

    protected static string $guardsPage = GuardiasOperaciones::class;
}
