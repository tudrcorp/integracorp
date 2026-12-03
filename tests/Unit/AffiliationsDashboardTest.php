<?php

declare(strict_types=1);

use App\Support\Affiliations\Dashboard\AffiliationsDashboardData as Dashboard;
use App\Support\Affiliations\Dashboard\AffiliationsDashboardScope as Scope;

/**
 * Dashboards de afiliaciones individuales y corporativas (Negocios). Sin base de datos: valida la limpieza de
 * filtros y que las piezas estén conectadas.
 */
it('limpia los filtros que llegan de la URL', function (): void {
    $filters = Dashboard::normalize([
        'period' => 'custom',
        'from' => '2026-11-30',
        'to' => '2026-11-01',
        'status' => "ACTIVO'; DROP",
        'plan' => '3',
        'state' => '-1',
        'agency' => 'TDG-102',
        'agent' => 'abc',
        'master' => str_repeat('X', 60),
        'company' => '12',
    ]);

    expect($filters['period'])->toBe('custom')
        ->and([$filters['from'], $filters['to']])->toBe(['2026-11-01', '2026-11-30'])
        ->and($filters['status'])->toBeNull()
        ->and($filters['plan'])->toBe(3)
        ->and($filters['state'])->toBeNull()
        ->and($filters['agency'])->toBe('TDG-102')
        ->and($filters['agent'])->toBeNull()
        ->and($filters['master'])->toBeNull()
        ->and($filters['company'])->toBe(12);
});

it('cada alcance sabe de qué tablas salen las cifras', function (): void {
    expect(Scope::individual()->personTable)->toBe('affiliates')
        ->and(Scope::individual()->personState)->toBe('COALESCE(p.state_id, a.state_id_ti)')
        ->and(Scope::individual()->hasCompanies)->toBeFalse()
        ->and(Scope::corporate()->personTable)->toBe('affiliate_corporates')
        ->and(Scope::corporate()->foreignKey)->toBe('affiliation_corporate_id')
        ->and(Scope::corporate()->personState)->toBe('a.state_id')
        ->and(Scope::corporate()->hasCompanies)->toBeTrue();
});

it('ignora fechas inválidas, periodos desconocidos y fechas fuera de «Rango»', function (): void {
    expect(Dashboard::normalize(['period' => 'siempre'])['period'])->toBe('all')
        ->and(Dashboard::normalize(['period' => 'custom', 'from' => '2026-02-31'])['from'])->toBeNull()
        ->and(Dashboard::normalize(['period' => 'month', 'from' => '2026-01-01'])['from'])->toBeNull();
});

it('nombra y colorea los estatus de las personas', function (): void {
    expect(Dashboard::statusLabel('ACTIVO'))->toBe('Activos')
        ->and(Dashboard::statusLabel('PRE-APROBADA'))->toBe('Pre-aprobados')
        ->and(Dashboard::statusTone('EXCLUIDO'))->toBe('danger')
        ->and(Dashboard::statusTone('OTRO'))->toBe('gray');
});

it('las piezas quedan conectadas: rutas, permisos, botones de las tablas y filtros equivalentes', function (): void {
    $root = dirname(__DIR__, 2);
    $read = fn (string $path): string => (string) file_get_contents($root.'/'.$path);

    $individual = $read('app/Filament/Business/Resources/Affiliations/AffiliationResource.php');
    $corporate = $read('app/Filament/Business/Resources/AffiliationCorporates/AffiliationCorporateResource.php');

    expect($individual)->toContain("'dashboard' => AffiliationsDashboard::route('/dashboard')")
        ->and(strpos($individual, "'dashboard' =>"))->toBeLessThan(strpos($individual, "'view' =>"))
        ->and($corporate)->toContain("'dashboard' => AffiliationCorporatesDashboard::route('/dashboard')")
        ->and(strpos($corporate, "'dashboard' =>"))->toBeLessThan(strpos($corporate, "'view' =>"))
        ->and($read('app/Filament/Business/Resources/Affiliations/Pages/AffiliationsDashboard.php'))->toContain('return AffiliationResource::canAccess();')
        ->and($read('app/Filament/Business/Resources/AffiliationCorporates/Pages/AffiliationCorporatesDashboard.php'))->toContain('return AffiliationCorporateResource::canAccess();')
        ->and($read('app/Filament/Business/Concerns/InteractsWithAffiliationsDashboard.php'))->toContain('abort_unless(static::canAccess(), 403);')
        ->and($read('app/Filament/Business/Resources/Affiliations/Tables/AffiliationsTable.php'))->toContain("SelectFilter::make('person_state')")
        ->and($read('app/Filament/Business/Resources/AffiliationCorporates/Tables/AffiliationCorporatesTable.php'))->toContain("SelectFilter::make('company_state')")
        ->and($read('app/Filament/Business/Resources/AffiliationCorporates/Tables/AffiliationCorporatesTable.php'))->toContain("SelectFilter::make('person_plan')")
        ->and($read('resources/views/filament/business/affiliations-dashboard.blade.php'))->not->toMatch('/@php\(/');
});

it('las tablas ya no cargan widgets: solo el botón al dashboard', function (string $page, string $dashboard): void {
    $code = (string) file_get_contents(dirname(__DIR__, 2).'/'.$page);

    expect($code)->not->toContain('getHeaderWidgets')
        ->and($code)->not->toContain('ExposesTableToWidgets')
        ->and($code)->toContain("Action::make('dashboard')")
        ->and($code)->toContain($dashboard.'::getUrl()');
})->with([
    'individuales' => ['app/Filament/Business/Resources/Affiliations/Pages/ListAffiliations.php', 'AffiliationsDashboard'],
    'corporativas' => ['app/Filament/Business/Resources/AffiliationCorporates/Pages/ListAffiliationCorporates.php', 'AffiliationCorporatesDashboard'],
]);
