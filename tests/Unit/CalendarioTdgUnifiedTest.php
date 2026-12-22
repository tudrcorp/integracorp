<?php

declare(strict_types=1);

use App\Filament\Business\Pages\AgendaCorporativa;
use App\Filament\Business\Pages\CalendarioTdg;
use App\Filament\Business\Pages\CalendariosTdg;
use App\Filament\Business\Pages\GuardiasOperaciones;
use App\Models\User;
use App\Support\TdgCalendar\TdgUnifiedCalendar;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Livewire\Livewire;

uses(Tests\TestCase::class);

/*
 * Calendario TDG (21/12/2026): Agenda, Marketing, Guardia Oficinas y Guardias Operaciones en un solo
 * almanaque. Solo lee: el usuario es make(), y los editores que se abren no guardan nada.
 */
beforeEach(function (): void {
    $this->superAdmin = User::query()->where('departament', 'like', '%SUPERADMIN%')->where('status', 'ACTIVO')->firstOrFail();
    Filament::setCurrentPanel(Filament::getPanel('business'));
});

it('une las cuatro capas por fecha con las fuentes que el usuario puede abrir', function (): void {
    $this->actingAs($this->superAdmin);

    $month = TdgUnifiedCalendar::month(Carbon::parse('2026-12-01'), CalendarioTdg::sourcePages());

    expect($month['days'])->toHaveCount(35)
        ->and($month['days'][0]['date'])->toBe('2026-11-30')
        ->and($month['failed'])->toBe([])
        ->and(array_keys($month['days'][5]['layers']))->toBe(['agenda', 'marketing', 'offices', 'guards'])
        ->and(array_keys($month['totals']))->toBe(['agenda', 'marketing', 'offices', 'guards']);
});

it('una capa que falla no tumba las demás', function (): void {
    $this->actingAs($this->superAdmin);

    $month = TdgUnifiedCalendar::month(Carbon::parse('2026-12-01'), ['agenda' => stdClass::class, 'guards' => GuardiasOperaciones::class]);

    expect($month['failed'])->toBe(['agenda'])
        ->and($month['days'])->toHaveCount(35);
});

it('muestra como máximo tres píldoras por día, solo de las capas activas', function (): void {
    $layer = fn (int $count, ?string $pill): array => ['count' => $count, 'pill' => $pill, 'pending' => 0, 'items' => [], 'people' => []];
    $day = ['layers' => [
        'agenda' => $layer(2, '2 actividades'),
        'marketing' => $layer(1, 'Publicación: Instagram'),
        'offices' => $layer(5, 'Oficinas · 5 personas'),
        'guards' => $layer(1, 'Guardia · H. Leal'),
    ]];

    $all = TdgUnifiedCalendar::pills($day, ['agenda', 'marketing', 'offices', 'guards']);
    $some = TdgUnifiedCalendar::pills($day, ['offices']);

    expect(array_column($all['pills'], 'layer'))->toBe(['agenda', 'marketing', 'guards'])
        ->and($all['more'])->toBe(1)
        ->and(array_column($some['pills'], 'layer'))->toBe(['offices'])
        ->and($some['more'])->toBe(0);
});

it('la página carga, cambia de mes y deja las tres pantallas viejas fuera del menú', function (): void {
    $this->actingAs($this->superAdmin);

    $component = Livewire::test(CalendarioTdg::class)
        ->assertSee('Capas visibles')
        ->call('goToMonth', 2026, 12)
        ->assertSet('cursorMonth', '2026-12-01')
        ->call('nextMonth')
        ->assertSet('cursorMonth', '2027-01-01')
        ->call('goToMonth', 1999, 1)
        ->assertSet('cursorMonth', '2027-01-01');

    expect($component->instance()->calendar()['links']['guards'])->toContain('guardias-operaciones')
        ->and(CalendarioTdg::shouldRegisterNavigation())->toBeTrue()
        ->and(AgendaCorporativa::shouldRegisterNavigation())->toBeFalse()
        ->and(CalendariosTdg::shouldRegisterNavigation())->toBeFalse()
        ->and(GuardiasOperaciones::shouldRegisterNavigation())->toBeFalse();
});

it('sin acceso a ninguna pantalla de origen no puede entrar', function (): void {
    $this->actingAs(User::factory()->make(['departament' => [], 'status' => 'ACTIVO', 'email' => 'sin-modulos@tudrencasa.com']));

    expect(CalendarioTdg::sourcePages())->toBe([])
        ->and(CalendarioTdg::canAccess())->toBeFalse();
});

it('el enlace del calendario abre el editor del día en la pantalla de origen', function (): void {
    $this->actingAs($this->superAdmin);
    $future = now()->addDays(3)->toDateString();

    Livewire::withQueryParams(['dia' => $future, 'capa' => 'guards'])->test(GuardiasOperaciones::class)
        ->assertSet('isDayModalOpen', true)
        ->assertSet('selectedDate', $future)
        ->assertSet('modalWorkspace', 'guards');

    Livewire::withQueryParams(['dia' => $future, 'capa' => 'marketing'])->test(AgendaCorporativa::class)
        ->assertSet('isActivityModalOpen', true)
        ->assertSet('modalWorkspace', 'marketing');

    Livewire::withQueryParams(['dia' => now()->subDays(3)->toDateString()])->test(AgendaCorporativa::class)
        ->assertSet('isActivityModalOpen', false);

    Livewire::withQueryParams(['dia' => '2026-02-31', 'capa' => 'guards'])->test(GuardiasOperaciones::class)
        ->assertSet('isDayModalOpen', false);
});

it('al cerrar un editor abierto desde el calendario vuelve al Calendario TDG con ese día', function (): void {
    $this->actingAs($this->superAdmin);
    $future = now()->addDays(4)->toDateString();
    $back = route('filament.business.pages.calendario-tdg', ['mes' => substr($future, 0, 7), 'dia' => $future]);

    Livewire::withQueryParams(['dia' => $future, 'capa' => 'offices'])->test(CalendariosTdg::class)
        ->call('closeDayModal')
        ->assertRedirect($back);

    Livewire::withQueryParams(['dia' => $future, 'capa' => 'guards'])->test(GuardiasOperaciones::class)
        ->call('closeDayModal')
        ->assertRedirect($back);

    Livewire::withQueryParams(['dia' => $future, 'capa' => 'activities'])->test(AgendaCorporativa::class)
        ->call('closeActivityModal')
        ->assertRedirect($back);

    Livewire::withQueryParams(['dia' => $future])->test(CalendarioTdg::class)
        ->assertSet('focusDate', $future)
        ->assertSet('cursorMonth', substr($future, 0, 7).'-01');
});

it('abierta directamente, la pantalla vieja cierra el editor sin salir de ella', function (): void {
    $this->actingAs($this->superAdmin);

    $offices = Livewire::withQueryParams([])->test(CalendariosTdg::class)
        ->call('openDayModal', now()->addDays(2)->toDateString(), 'offices')
        ->assertSet('isDayModalOpen', true)
        ->call('closeDayModal')
        ->assertSet('isDayModalOpen', false);

    $agenda = Livewire::withQueryParams([])->test(AgendaCorporativa::class)
        ->call('openDayModal', now()->addDays(2)->toDateString(), 'activities')
        ->call('closeActivityModal')
        ->assertSet('isActivityModalOpen', false);

    expect($offices->effects['redirect'] ?? null)->toBeNull()
        ->and($agenda->effects['redirect'] ?? null)->toBeNull();
});

it('los editores se abren encima del calendario, cada uno solo para su capa, y al cerrar lo refrescan', function (): void {
    $this->actingAs($this->superAdmin);
    $future = now()->addDays(3)->toDateString();

    $page = Livewire::withQueryParams([])->test(CalendarioTdg::class);
    expect(substr_count($page->html(), 'wire:id') >= 4)->toBeTrue();

    $guards = Livewire::test(GuardiasOperaciones::class, ['embedded' => true])
        ->dispatch('tdgc-open-day', layer: 'offices', date: $future)
        ->assertSet('isDayModalOpen', false)
        ->dispatch('tdgc-open-day', layer: 'guards', date: '2026-02-31')
        ->assertSet('isDayModalOpen', false)
        ->dispatch('tdgc-open-day', layer: 'guards', date: $future)
        ->assertSet('isDayModalOpen', true)
        ->assertSet('selectedDate', $future)
        ->call('closeDayModal')
        ->assertSet('isDayModalOpen', false)
        ->assertDispatched('tdgc-refresh', date: $future);

    expect($guards->html())->not->toContain('fi-header');

    Livewire::test(AgendaCorporativa::class, ['embedded' => true])
        ->dispatch('tdgc-open-day', layer: 'agenda', date: $future)
        ->assertSet('isActivityModalOpen', true)
        ->call('closeActivityModal')
        ->assertDispatched('tdgc-refresh', date: $future);

    Livewire::withQueryParams([])->test(AgendaCorporativa::class)
        ->dispatch('tdgc-open-day', layer: 'agenda', date: $future)
        ->assertSet('isActivityModalOpen', false);

    $page->dispatch('tdgc-refresh', date: $future)
        ->assertSet('refreshTick', 1)
        ->assertSet('focusDate', $future);
});

it('avisa los días desde hoy sin guardia y las invitaciones por responder, sin falsos avisos de capas caídas', function (): void {
    $layer = fn (int $count, int $pending = 0): array => ['count' => $count, 'pill' => null, 'pending' => $pending, 'items' => [], 'people' => []];
    $day = fn (string $date, int $guards, int $pending = 0, bool $inMonth = true): array => [
        'date' => $date,
        'is_current_month' => $inMonth,
        'layers' => ['agenda' => $layer(0, $pending), 'marketing' => $layer(0), 'offices' => $layer(0), 'guards' => $layer($guards)],
    ];
    $days = [
        $day('2026-11-30', 0, 0, false),
        $day('2026-12-20', 0),
        $day('2026-12-22', 0, 2),
        $day('2026-12-23', 3),
        $day('2026-12-28', 0, 1),
    ];

    $alerts = TdgUnifiedCalendar::alerts($days, ['agenda', 'guards'], '2026-12-22');
    $withoutGuards = TdgUnifiedCalendar::alerts($days, ['agenda'], '2026-12-22');

    expect($alerts['unguarded'])->toBe(['2026-12-22', '2026-12-28'])
        ->and($alerts['pending_days'])->toBe(['2026-12-22', '2026-12-28'])
        ->and($alerts['pending_total'])->toBe(3)
        ->and($withoutGuards['unguarded'])->toBe([]);
});

it('la vista trae el selector de mes, búsqueda, vista lista, avisos y atajos', function (): void {
    $this->actingAs($this->superAdmin);

    $page = Livewire::withQueryParams([])->test(CalendarioTdg::class)
        ->assertSee('Buscar persona')
        ->assertSee('PDF del mes')
        ->assertSee('Elegir mes', false)
        ->assertSee('Atajos:');

    $calendar = $page->instance()->calendar();

    expect($calendar)->toHaveKeys(['alerts', 'year', 'month_number'])
        ->and($calendar['alerts'])->toHaveKeys(['unguarded', 'pending_days', 'pending_total']);
});
