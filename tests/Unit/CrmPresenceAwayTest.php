<?php

declare(strict_types=1);

use App\Livewire\CrmIncomingAlertModal;
use App\Models\CrmAnalystPresence;
use App\Models\User;
use App\Support\CrmInbox\CrmInboxPresence;
use App\Support\CrmInbox\CrmIncomingAlerts;
use App\Support\CrmInbox\CrmPresenceOnLogin;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(Tests\TestCase::class);

/*
 * «Ausente» olvidado (23/12/2026): franja para volver a Disponible y vuelta automática al iniciar sesión otro día.
 * Escribe: todo dentro de una transacción revertida.
 */
beforeEach(function (): void {
    DB::beginTransaction();
    CrmIncomingAlerts::forgetMemo();
    $this->user = User::query()->where('status', 'ACTIVO')->orderBy('id')->get()
        ->first(fn (User $user): bool => CrmIncomingAlerts::showsModals($user))
        ?? throw new RuntimeException('No hay un analista de prueba en la base.');
    $this->id = (int) $this->user->getKey();
});

afterEach(function (): void {
    DB::rollBack();
});

it('en Ausente muestra la franja y el botón vuelve a Disponible', function (): void {
    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('business'));
    CrmInboxPresence::set($this->id, CrmInboxPresence::AWAY);

    $modal = Livewire::test(CrmIncomingAlertModal::class)->call('refresh');

    expect($modal->html())->toContain('Estás en «Ausente»');

    $modal->call('backToAvailable');

    expect(CrmInboxPresence::chosen($this->id))->toBe(CrmInboxPresence::AVAILABLE)
        ->and($modal->html())->not->toContain('Estás en «Ausente»')
        ->and(DB::table('crm_analyst_presence_log')->where('user_id', $this->id)->whereNull('ended_at')->value('source'))->toBe('franja');
});

it('un Ausente de otro día vuelve a Disponible al iniciar sesión; el de hoy y Ocupado se respetan', function (): void {
    CrmInboxPresence::set($this->id, CrmInboxPresence::AWAY);
    CrmAnalystPresence::query()->where('user_id', $this->id)->update(['status_at' => now()->subDay()]);
    event(new Login('web', $this->user, false));

    expect(CrmInboxPresence::chosen($this->id))->toBe(CrmInboxPresence::AVAILABLE);

    CrmInboxPresence::set($this->id, CrmInboxPresence::AWAY);
    event(new Login('web', $this->user, false));

    expect(CrmInboxPresence::chosen($this->id))->toBe(CrmInboxPresence::AWAY);

    CrmInboxPresence::set($this->id, CrmInboxPresence::BUSY);
    CrmAnalystPresence::query()->where('user_id', $this->id)->update(['status_at' => now()->subDays(3)]);

    expect(CrmPresenceOnLogin::reset($this->id))->toBeFalse()
        ->and(CrmInboxPresence::chosen($this->id))->toBe(CrmInboxPresence::BUSY)
        ->and(CrmPresenceOnLogin::reset(999999999))->toBeFalse();
});
