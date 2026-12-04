<?php

declare(strict_types=1);

use App\Models\Affiliation;
use App\Models\Renovation;
use App\Support\Renovations\StaleRenovations;
use Illuminate\Support\Facades\DB;

uses(Tests\TestCase::class);

beforeEach(fn () => DB::beginTransaction());
afterEach(fn () => DB::rollBack());

/**
 * Afiliación ACTIVA con fecha efectiva y su propuesta de renovación pendiente de esa fecha.
 *
 * @return array{0: Affiliation, 1: Renovation}
 */
function activeAffiliationWithProposal(): array
{
    $affiliation = Affiliation::query()->where('status', 'ACTIVA')->whereNotNull('effective_date')
        ->whereIn('id', Renovation::query()->pending()->select('affiliation_id'))
        ->firstOrFail();
    $proposal = Renovation::query()->pending()->where('affiliation_id', $affiliation->id)->firstOrFail();

    return [$affiliation, $proposal];
}

it('anula en el acto la propuesta de una afiliación excluida y la saca de la cola', function (): void {
    [$affiliation, $proposal] = activeAffiliationWithProposal();

    $affiliation->status = 'EXCLUIDO';
    $affiliation->save();

    $row = DB::table('renovations')->where('id', $proposal->id)->first();

    expect($row->status)->toBe(Renovation::STATUS_ANNULLED)
        ->and($row->annulled_reason)->toContain('EXCLUIDO')
        ->and($row->annulled_at)->not->toBeNull()
        ->and(Renovation::query()->pending()->whereKey($proposal->id)->exists())->toBeFalse()
        ->and(DB::table('renovations')->where('id', $proposal->id)->exists())->toBeTrue();
});

it('restituye la propuesta cuando la afiliación vuelve a estar ACTIVA', function (): void {
    [$affiliation, $proposal] = activeAffiliationWithProposal();

    $affiliation->status = 'EXCLUIDO';
    $affiliation->save();
    $affiliation->refresh();
    $affiliation->status = 'ACTIVA';
    $affiliation->save();

    $row = DB::table('renovations')->where('id', $proposal->id)->first();

    expect($row->status)->not->toBe(Renovation::STATUS_ANNULLED)
        ->and($row->annulled_reason)->toBeNull()
        ->and(Renovation::query()->pending()->whereKey($proposal->id)->exists())->toBeTrue();
});

it('anula la propuesta de una fecha que ya no es la de renovación, sin tocar la vigente', function (): void {
    [$affiliation, $proposal] = activeAffiliationWithProposal();

    $staleId = DB::table('renovations')->insertGetId([
        ...collect((array) DB::table('renovations')->where('id', $proposal->id)->first())->except('id')->all(),
        'date_renewal' => '2001-01-01',
    ]);

    $result = StaleRenovations::annul([StaleRenovations::INDIVIDUAL], 'PRUEBA', (int) $affiliation->id);

    expect($result[StaleRenovations::INDIVIDUAL])->toBe(1)
        ->and(DB::table('renovations')->where('id', $staleId)->value('status'))->toBe(Renovation::STATUS_ANNULLED)
        ->and(DB::table('renovations')->where('id', $proposal->id)->value('status'))->not->toBe(Renovation::STATUS_ANNULLED);
});

it('es idempotente: una segunda pasada no encuentra nada', function (): void {
    StaleRenovations::annul();

    expect(StaleRenovations::find())->toBe([]);
});

it('las pantallas, los indicadores y la corrida diaria usan solo propuestas pendientes', function (): void {
    foreach ([
        'app/Filament/Business/Resources/Renovations/RenovationResource.php',
        'app/Filament/Administration/Resources/Renovations/RenovationResource.php',
        'app/Filament/Business/Resources/RenovationCorporates/RenovationCorporateResource.php',
        'app/Filament/Administration/Resources/RenovationCorporates/RenovationCorporateResource.php',
    ] as $resource) {
        expect(file_get_contents(base_path($resource)))->toContain('getEloquentQuery()->pending()');
    }

    expect(file_get_contents(app_path('Support/Renovations/RenovationKpiCalculator.php')))->toContain('Renovation::query()->pending()')
        ->and(file_get_contents(app_path('Jobs/PrepareAffiliationRenovations.php')))->toContain('StaleRenovations::annul([StaleRenovations::INDIVIDUAL])')
        ->and(file_get_contents(app_path('Jobs/PrepareAffiliationCorporateRenovations.php')))->toContain('StaleRenovations::annul([StaleRenovations::CORPORATE])')
        ->and(file_get_contents(app_path('Providers/AppServiceProvider.php')))->toContain('AffiliationRenovationSyncObserver');
});
