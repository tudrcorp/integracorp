<?php

declare(strict_types=1);

namespace App\Support\Filament;

use Filament\Navigation\NavigationGroup;

final class BusinessPanelNavigationGroups
{
    /**
     * Atención WhatsApp (ARM/CRM): bandeja, supervisión, biblioteca y auditoría.
     */
    public const ARM_CRM = SharedNavigationGroups::ARM_CRM;

    /**
     * @return list<string>
     */
    public static function labels(): array
    {
        return array_map(
            fn (NavigationGroup $group): string => (string) $group->getLabel(),
            self::definitions(),
        );
    }

    /**
     * @return list<NavigationGroup>
     */
    public static function definitions(): array
    {
        return [
            SharedNavigationGroups::user(),
            NavigationGroup::make()
                ->label('ESTRUCTURA COMERCIAL')
                ->icon('heroicon-o-building-office-2')
                ->collapsed(),
            NavigationGroup::make()
                ->label('COTIZACIONES')
                ->icon('heroicon-o-currency-dollar')
                ->collapsed(),
            NavigationGroup::make()
                ->label('SOLICITUDES')
                ->icon('heroicon-o-square-3-stack-3d')
                ->collapsed(),
            NavigationGroup::make()
                ->label('AFILIACIONES')
                ->icon('heroicon-o-identification')
                ->collapsed(),
            SharedNavigationGroups::armCrm(),
            NavigationGroup::make()
                ->label('CONFIGURACIÓN')
                ->icon('heroicon-o-cog-8-tooth')
                ->collapsed(),
            NavigationGroup::make()
                ->label('ZONA DE DESCARGA')
                ->icon('heroicon-o-cloud-arrow-down')
                ->collapsed(),
            SharedNavigationGroups::monitoring(),
        ];
    }
}
