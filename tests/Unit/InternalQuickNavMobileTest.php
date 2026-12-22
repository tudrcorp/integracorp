<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Filament\InternalPanelsQuickNavigation;
use Filament\Facades\Filament;

uses(Tests\TestCase::class);

/*
 * Menú de óvalos en celular y tablet (18/12/2026): desplegable justo antes de la foto del usuario, con los
 * mismos accesos que los óvalos de escritorio. Solo lee: el usuario es make(), nunca create().
 */
function quickNavMobileUser(array $departments): User
{
    return User::factory()->make([
        'id' => 987654321,
        'email' => 'quick-nav-mobile@tudrencasa.com',
        'departament' => $departments,
        'status' => 'ACTIVO',
        'is_admin' => true,
    ]);
}

it('se registra antes del menú de usuario, después del indicador de almuerzo', function (): void {
    $provider = (string) file_get_contents(app_path('Providers/AppServiceProvider.php'));

    $workBreak = strpos($provider, "view('filament.hooks.work-break-toggle')");
    $mobile = strpos($provider, "PanelsRenderHook::USER_MENU_BEFORE, fn (): string => view('filament.panels.internal-quick-nav-mobile')");

    expect($workBreak)->not->toBeFalse()
        ->and($mobile)->not->toBeFalse()
        ->and($mobile)->toBeGreaterThan($workBreak);
});

it('los óvalos siguen solo en escritorio (lg) y comparten los íconos con el desplegable', function (): void {
    $desktop = (string) file_get_contents(resource_path('views/filament/panels/internal-quick-nav.blade.php'));
    $mobile = (string) file_get_contents(resource_path('views/filament/panels/internal-quick-nav-mobile.blade.php'));

    expect($desktop)->toContain('hidden min-w-0 max-w-full flex-1 flex-col gap-0.5 py-1.5 lg:flex')
        ->and($desktop)->toContain('@media (min-width: 1024px) { .fi-business-panel-stepper-root[data-fi-business-panel-stepper] { display: flex; } }')
        ->and($desktop)->toContain("@include('filament.panels.partials.internal-quick-nav-icon'")
        ->and($mobile)->toContain("@include('filament.panels.partials.internal-quick-nav-icon'")
        ->and($mobile)->toContain('InternalPanelsQuickNavigation::navigationItems(')
        ->and($mobile)->toContain('lg:hidden')
        ->and($mobile)->toContain('@media (min-width: 1024px)');
});

it('no imprime nada sin sesión', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('business'));

    expect(trim(view('filament.panels.internal-quick-nav-mobile')->render()))->toBe('');
});

it('muestra en el desplegable los mismos accesos que los óvalos, con el módulo actual marcado', function (): void {
    $this->actingAs(quickNavMobileUser(['SUPERADMIN', 'NEGOCIOS']));
    Filament::setCurrentPanel(Filament::getPanel('business'));

    $items = InternalPanelsQuickNavigation::navigationItems('business');
    $html = view('filament.panels.internal-quick-nav-mobile')->render();

    expect($items)->not->toBeEmpty()
        ->and($html)->toContain('data-fi-quick-nav-mobile', 'Módulos y accesos rápidos', 'aria-current="page"', 'Estás aquí');

    foreach ($items as $item) {
        expect($html)->toContain(e($item['label']));

        if ($item['kind'] === 'panel' && $item['accessible']) {
            expect($html)->toContain('href="'.e($item['url']).'"');
        }

        if ($item['kind'] === 'panel' && ! $item['accessible']) {
            expect($html)->toContain('· Sin acceso', 'new FilamentNotification()', 'fi-quick-nav-mobile-item--restricted');
        }
    }
});

it('en Operaciones incluye el chat de casos con su contador y lo abre por Livewire', function (): void {
    $this->actingAs(quickNavMobileUser(['OPERACIONES']));
    Filament::setCurrentPanel(Filament::getPanel('operations'));

    $html = view('filament.panels.internal-quick-nav-mobile')->render();

    expect($html)->toContain('Chat casos', "Livewire.dispatch('operations-case-chat-open')", 'operations-case-chat-unread-updated.window', 'fi-quick-nav-mobile-count')
        ->and($html)->not->toContain('>Marketing<');
});

it('no aparece en paneles que no son internos', function (): void {
    $this->actingAs(quickNavMobileUser(['SUPERADMIN']));
    Filament::setCurrentPanel(Filament::getPanel('agents'));

    expect(trim(view('filament.panels.internal-quick-nav-mobile')->render()))->toBe('');
});
