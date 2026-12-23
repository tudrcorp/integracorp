<?php

declare(strict_types=1);

use App\Support\Filament\AdministrationPanelNavigationGroups;
use App\Support\Filament\BusinessPanelNavigationGroups;
use App\Support\Filament\OperationsPanelNavigationGroups;
use App\Support\Filament\SharedNavigationGroups;

it('agrupa todo Atención WhatsApp bajo «ARM/CRM» en el orden de trabajo', function (string $class, int $sort): void {
    expect($class::getNavigationGroup())->toBe(SharedNavigationGroups::ARM_CRM)
        ->and($class::getNavigationSort())->toBe($sort);
})->with([
    [App\Filament\Business\Pages\AtencionWhatsapp::class, 1],
    [App\Filament\Business\Pages\SupervisionWhatsapp::class, 2],
    [App\Filament\Business\Pages\BibliotecaAtencion::class, 3],
    [App\Filament\Business\Pages\AuditoriaWhatsapp::class, 4],
    [App\Filament\Business\Pages\GestionAnalistasWhatsapp::class, 5],
    [App\Filament\Operations\Pages\AtencionWhatsapp::class, 1],
    [App\Filament\Administration\Pages\AtencionWhatsapp::class, 1],
]);

it('registra el grupo «ARM/CRM» plegado en Negocios, Operaciones y Administración', function (string $groups): void {
    $group = collect($groups::definitions())->first(fn ($group) => $group->getLabel() === SharedNavigationGroups::ARM_CRM);

    expect($group)->not->toBeNull()
        ->and($group->isCollapsed())->toBeTrue();
})->with([
    BusinessPanelNavigationGroups::class,
    OperationsPanelNavigationGroups::class,
    AdministrationPanelNavigationGroups::class,
]);
