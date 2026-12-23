<?php

declare(strict_types=1);

use App\Livewire\CrmIncomingAlertModal;
use App\Livewire\CrmWaitingAlertModal;
use App\Models\User;
use App\Support\CrmInbox\CrmIncomingAlerts;
use App\Support\CrmInbox\CrmInboxPresence;
use App\Support\Filament\BusinessFilamentActionPermissionRegistry;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(Tests\TestCase::class);

/*
 * Las modales de caso nuevo y de cliente esperando son solo para los analistas que atienden (23/12/2026).
 * SUPERADMIN y supervisores siguen las conversaciones desde Atención y Supervisión WhatsApp.
 * Escribe: todo dentro de una transacción revertida.
 */
beforeEach(function (): void {
    DB::beginTransaction();
    CrmIncomingAlerts::forgetMemo();
});

afterEach(function (): void {
    CrmIncomingAlerts::forgetMemo();
    DB::rollBack();
});

/**
 * Analista que atiende la bandeja y no es SUPERADMIN ni supervisor.
 */
function audienceAnalyst(): User
{
    return User::query()->where('status', 'ACTIVO')->orderBy('id')->get()
        ->first(fn (User $user): bool => CrmIncomingAlerts::receives($user) && ! CrmIncomingAlerts::isAdministrator($user))
        ?? throw new RuntimeException('No hay un analista de prueba en la base.');
}

it('el analista que atiende ve las modales; el SUPERADMIN no', function (): void {
    $analyst = audienceAnalyst();
    $admin = User::query()->where('status', 'ACTIVO')->whereJsonContains('departament', 'SUPERADMIN')->firstOrFail();

    expect(CrmIncomingAlerts::showsModals($analyst))->toBeTrue()
        ->and(CrmIncomingAlerts::receives($admin))->toBeTrue()
        ->and(CrmIncomingAlerts::isAdministrator($admin))->toBeTrue()
        ->and(CrmIncomingAlerts::showsModals($admin))->toBeFalse()
        ->and(CrmIncomingAlerts::showsModals(null))->toBeFalse();

    $this->actingAs($admin);
    expect(view('filament.hooks.crm-incoming-alert')->render())->not->toContain('wire:');

    $this->actingAs($analyst);
    expect(view('filament.hooks.crm-incoming-alert')->render())->toContain('wire:');
});

it('quien tiene el permiso de supervisar la bandeja deja de ver las modales', function (): void {
    $analyst = audienceAnalyst();
    $permission = DB::table('permissions')->where('slug', BusinessFilamentActionPermissionRegistry::SUPERVISE_WHATSAPP_INBOX)->where('module', 'OPERACIONES')->value('id');

    DB::table('user_permissions')->insert(['user_id' => $analyst->id, 'permission_id' => $permission, 'created_at' => now(), 'updated_at' => now()]);
    CrmIncomingAlerts::forgetMemo();
    $supervisor = User::query()->findOrFail($analyst->id);

    expect(CrmIncomingAlerts::isAdministrator($supervisor))->toBeTrue()
        ->and(CrmIncomingAlerts::showsModals($supervisor))->toBeFalse();
});

it('aunque se monte la modal, a un administrador no le muestra casos ni la franja de Ausente', function (): void {
    $admin = User::query()->where('status', 'ACTIVO')->whereJsonContains('departament', 'SUPERADMIN')->firstOrFail();
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('business'));
    CrmInboxPresence::set((int) $admin->id, CrmInboxPresence::AWAY);

    $incoming = Livewire::test(CrmIncomingAlertModal::class)->call('refresh');
    $waiting = Livewire::test(CrmWaitingAlertModal::class)->call('refresh');

    expect($incoming->get('items'))->toBe([])
        ->and($incoming->get('away'))->toBeFalse()
        ->and($incoming->html())->not->toContain('Estás en «Ausente»')
        ->and($waiting->get('items'))->toBe([]);
});
