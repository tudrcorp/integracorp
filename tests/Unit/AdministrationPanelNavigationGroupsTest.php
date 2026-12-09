<?php

declare(strict_types=1);

use App\Support\Filament\AdministrationPanelNavigationGroups;

it('grupos de navegacion de administracion inician colapsados, salvo DEL USUARIO que va primero y abierto', function (): void {
    $collapsedCount = collect(AdministrationPanelNavigationGroups::definitions())
        ->filter(fn ($group) => $group->isCollapsed())
        ->count();

    expect($collapsedCount)->toBe(count(AdministrationPanelNavigationGroups::labels()) - 1)
        ->and(AdministrationPanelNavigationGroups::labels()[0])->toBe(App\Support\Filament\SharedNavigationGroups::USER)
        ->and(AdministrationPanelNavigationGroups::definitions()[0]->isCollapsed())->toBeFalse()
        ->and(AdministrationPanelNavigationGroups::labels())->toContain('ESTRUCTURA COMERCIAL', 'ADMINISTRACIÓN', 'NOMINA');
});

it('panel de administracion registra acordeon en sidebar', function (): void {
    $provider = file_get_contents(__DIR__.'/../../app/Providers/Filament/AdministrationPanelProvider.php');
    $appProvider = file_get_contents(__DIR__.'/../../app/Providers/AppServiceProvider.php');
    $sharedScript = file_get_contents(__DIR__.'/../../resources/views/filament/panels/partials/sidebar-navigation-accordion-script.blade.php');

    expect($provider)->toContain('AdministrationPanelNavigationGroups::definitions()')
        ->and($provider)->not->toContain('sidebar-navigation-accordion-script')
        ->and($appProvider)->toContain("PanelsRenderHook::SIDEBAR_NAV_END, fn (): string => view('filament.panels.partials.sidebar-navigation-accordion-script')")
        ->and($sharedScript)->toContain('toggleCollapsedGroup');
});
