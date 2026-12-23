<?php

declare(strict_types=1);

use App\Livewire\CrmWaitingAlertModal;
use App\Models\CrmAnalystPresence;
use App\Models\CrmHandoffEnvelope;
use App\Models\User;
use App\Support\CrmInbox\CrmInboxCache;
use App\Support\CrmInbox\CrmInboxPresence;
use App\Support\CrmInbox\CrmIncomingAlerts;
use App\Support\CrmInbox\CrmWaitingAlerts;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(Tests\TestCase::class);

/**
 * Modal roja «un cliente espera sin respuesta». Escribe dentro de una transacción que siempre se revierte.
 */
/**
 * Analista de Negocios con el permiso «Atención WhatsApp» (sin SUPERADMIN: las modales son para quien atiende).
 */
function crmWaitingAnalyst(User $user): User
{
    $user->setRelation('permissions', new Illuminate\Database\Eloquent\Collection([
        (new App\Models\Permission)->forceFill(['slug' => 'atencion-whatsapp', 'module' => 'NEGOCIOS']),
    ]));

    return $user;
}

beforeEach(function (): void {
    Http::fake(['*' => Http::response(['ok' => true])]);
    DB::beginTransaction();
    CrmInboxCache::reset();
    CrmIncomingAlerts::forgetMemo();
    CrmInboxPresence::forgetSchema();
    config(['crm-inbox.sla.relay_minutes' => 5]);

    $this->me = (new User)->forceFill(['name' => 'Ana Pérez', 'email' => 'qa@tudrencasa.com', 'status' => 'ACTIVO', 'departament' => ['NEGOCIOS']]);
    $this->me->id = random_int(900000000, 909999999);
    $this->me->syncOriginal();
    crmWaitingAnalyst($this->me);

    $this->envelope = fn (array $extra = []): CrmHandoffEnvelope => CrmHandoffEnvelope::query()->create([
        'handoff_id' => (string) random_int(800000000, 899999999),
        'phone' => '58414'.random_int(1000000, 9999999),
        'area' => 'comercial',
        'motivo' => 'Retiro de medicamentos',
        'payload' => ['name' => 'Carlos Medina', 'ultimo_mensaje' => '¿En qué farmacia retiro?'],
        'accepted_at' => now()->subMinutes(8),
        ...$extra,
    ]);
    $this->ids = fn (array $result): array => array_column($result['items'], 'id');
});

afterEach(function (): void {
    Auth::logout();
    DB::rollBack();
});

it('pasados 5 min sin tomar, el caso sale de la modal de llegada y sube a la roja', function (): void {
    $old = ($this->envelope)(['accepted_at' => now()->subMinutes(6)]);
    $fresh = ($this->envelope)(['accepted_at' => now()->subMinutes(2)]);

    $incoming = ($this->ids)(CrmIncomingAlerts::pendingFor($this->me));
    $waiting = CrmWaitingAlerts::pendingFor($this->me);
    $item = collect($waiting['items'])->firstWhere('id', (string) $old->handoff_id);

    expect($incoming)->toContain((string) $fresh->handoff_id)->not->toContain((string) $old->handoff_id)
        ->and(($this->ids)($waiting))->toContain((string) $old->handoff_id)->not->toContain((string) $fresh->handoff_id)
        ->and($item['kind'])->toBe(CrmWaitingAlerts::KIND_UNTAKEN)
        ->and($item['name'])->toBe('Carlos Medina');
});

it('al analista le avisa de lo suyo; el caso en atención de un compañero no le salta (eso lo ve la supervisión)', function (): void {
    $colleague = 920000011;
    CrmAnalystPresence::query()->create(['user_id' => $colleague, 'status' => 'available', 'status_at' => now(), 'seen_at' => now()]);
    $theirs = ($this->envelope)(['taken_at' => now()->subHour(), 'taken_by' => $colleague, 'last_customer_at' => now()->subMinutes(20)]);
    $mine = ($this->envelope)(['taken_at' => now()->subHour(), 'taken_by' => (int) $this->me->id, 'last_customer_at' => now()->subMinutes(6)]);

    $items = collect(CrmWaitingAlerts::pendingFor($this->me)['items'])->keyBy('id');

    expect((string) array_key_first($items->all()))->toBe((string) $mine->handoff_id)
        ->and($items[(string) $mine->handoff_id]['kind'])->toBe(CrmWaitingAlerts::KIND_MINE)
        ->and($items->has((string) $theirs->handoff_id))->toBeFalse();
});

it('«recordar en 2 min» lo saca solo de la modal roja', function (): void {
    $case = ($this->envelope)();
    $id = (string) $case->handoff_id;

    CrmWaitingAlerts::snooze((int) $this->me->id, [$id, "x'; DROP"]);
    $result = CrmWaitingAlerts::pendingFor($this->me);

    expect(($this->ids)($result))->not->toContain($id)
        ->and($result['wake_at'])->toBeLessThanOrEqual(time() + CrmWaitingAlerts::SNOOZE_SECONDS)
        ->and(CrmIncomingAlerts::snoozed((int) $this->me->id, [$id]))->toBe([]);
});

it('el componente suena, ofrece atender y se cierra con recordar; calla si el analista está ausente', function (): void {
    Auth::login($this->me);
    $case = ($this->envelope)();
    $id = (string) $case->handoff_id;

    $component = Livewire::test(CrmWaitingAlertModal::class)->call('refresh');

    expect(array_column($component->get('items'), 'id'))->toContain($id)
        ->and($component->get('announced'))->toContain($id)
        ->and($component->html())->toContain('sin respuesta')->toContain('Recordar en 2 min')->toContain('Carlos Medina');

    $component->assertDispatched(CrmWaitingAlertModal::SOUND_EVENT);
    $component->call('remind');
    expect(array_column($component->get('items'), 'id'))->not->toContain($id);

    CrmInboxPresence::set((int) $this->me->id, CrmInboxPresence::AWAY);
    ($this->envelope)();
    $component->call('refresh');

    expect($component->get('items'))->toBe([]);
});

it('no releva un caso al que ya le respondieron ni lo toma si ya lo tomó otro', function (): void {
    Auth::login($this->me);
    $answered = ($this->envelope)(['taken_at' => now()->subHour(), 'taken_by' => 920000012, 'last_customer_at' => now()->subMinutes(2)]);

    Livewire::test(CrmWaitingAlertModal::class)->call('attend', (string) $answered->handoff_id);

    expect((int) $answered->fresh()->taken_by)->toBe(920000012);
});

it('vive junto a la modal de llegada, por encima de ella, y la bandeja usa el mismo umbral', function (): void {
    $hook = file_get_contents(resource_path('views/filament/hooks/crm-incoming-alert.blade.php'));
    $view = file_get_contents(resource_path('views/livewire/crm-waiting-alert-modal.blade.php'));
    $inbox = file_get_contents(resource_path('views/filament/crm/pages/atencion-whatsapp.blade.php'));

    expect($hook)->toContain('CrmWaitingAlertModal::class')->toContain("@persist('crm-waiting-alert')")
        ->and($view)->toContain('z-index: 75;')->toContain('role="alertdialog"')
        ->and($inbox)->toContain('Sin respuesta +{{ $relayMinutes }} min')
        ->and(file_get_contents(app_path('Support/CrmInbox/CrmHandoffRelay.php')))->toContain('CrmInboxWatch::relayMinutes()');
});

it('al ver la conversación la modal se cierra, va al chat y no vuelve a saltar enseguida', function (): void {
    Auth::login($this->me);
    $case = ($this->envelope)();
    $other = ($this->envelope)(['accepted_at' => now()->subMinutes(9)]);
    $id = (string) $case->handoff_id;

    $component = Livewire::test(CrmWaitingAlertModal::class)->call('refresh')->call('open', $id);

    expect($component->get('items'))->toBe([])
        ->and($component->get('viewing'))->toBe($id)
        ->and(CrmWaitingAlerts::isQuiet((int) $this->me->id))->toBeTrue();
    $component->assertRedirect();

    $component->call('refresh', $id);
    expect($component->get('items'))->toBe([]);

    CrmInboxCache::store()->forget('crm-waiting-quiet:'.$this->me->id);
    $component->call('refresh', $id);
    $shown = array_column($component->get('items'), 'id');

    expect($shown)->toContain((string) $other->handoff_id)->not->toContain($id);
});

it('al tomar un caso libre la modal se cierra y redirige', function (): void {
    Auth::login($this->me);
    $case = ($this->envelope)();

    $component = Livewire::test(CrmWaitingAlertModal::class)->call('refresh')->call('attend', (string) $case->handoff_id);

    expect($component->get('items'))->toBe([]);
    $component->assertRedirect();
});

it('«no volver a mostrar» exige razón, la guarda en el expediente y solo lo oculta para ese analista', function (): void {
    Auth::login($this->me);
    $case = ($this->envelope)();
    $id = (string) $case->handoff_id;
    $colleague = (new User)->forceFill(['name' => 'Luis', 'email' => 'luis@tudrencasa.com', 'status' => 'ACTIVO', 'departament' => ['NEGOCIOS']]);
    $colleague->id = 909999998;
    $colleague->syncOriginal();
    crmWaitingAnalyst($colleague);

    $component = Livewire::test(CrmWaitingAlertModal::class)->call('refresh')->call('dismiss', $id, 'corta');

    expect($component->errors()->has('dismissReason'))->toBeTrue()
        ->and(DB::table('crm_waiting_alert_dismissals')->where('handoff_id', $id)->exists())->toBeFalse()
        ->and(array_column($component->get('items'), 'id'))->toContain($id);

    $component->call('dismiss', $id, '  No es de mi área, lo atiende Operaciones  ');
    $row = DB::table('crm_waiting_alert_dismissals')->where('handoff_id', $id)->first();

    expect($row->reason)->toBe('No es de mi área, lo atiende Operaciones')
        ->and($row->case_kind)->toBe(CrmWaitingAlerts::KIND_UNTAKEN)
        ->and(DB::table('crm_audit_events')->where('handoff_id', $id)->where('event', 'aviso_descartado')->exists())->toBeTrue()
        ->and(array_column($component->get('items'), 'id'))->not->toContain($id)
        ->and(($this->ids)(CrmWaitingAlerts::pendingFor($this->me)))->not->toContain($id)
        ->and(($this->ids)(CrmWaitingAlerts::pendingFor($colleague)))->toContain($id)
        ->and($case->fresh()->taken_at)->toBeNull();
});

it('no deja descartar un caso propio y, si un descartado pasa a ser suyo, vuelve a avisarle', function (): void {
    $mine = ($this->envelope)(['taken_at' => now()->subHour(), 'taken_by' => (int) $this->me->id, 'last_customer_at' => now()->subMinutes(7)]);
    $relay = ($this->envelope)(['taken_at' => now()->subHour(), 'taken_by' => 920000013, 'last_customer_at' => now()->subMinutes(7)]);

    expect(CrmWaitingAlerts::dismiss($this->me, $mine, 'No lo quiero atender hoy')['reason'])->toBe('mine')
        ->and(CrmWaitingAlerts::dismiss($this->me, $relay, 'Lo tiene Luis, que lo resuelva')['ok'])->toBeTrue()
        ->and(($this->ids)(CrmWaitingAlerts::pendingFor($this->me)))->not->toContain((string) $relay->handoff_id);

    $relay->forceFill(['taken_by' => (int) $this->me->id])->save();

    expect(($this->ids)(CrmWaitingAlerts::pendingFor($this->me)))->toContain((string) $relay->handoff_id);
});

it('no muestra el caso que el analista tiene abierto en el chat', function (): void {
    $case = ($this->envelope)();

    expect(($this->ids)(CrmWaitingAlerts::pendingFor($this->me, null, (string) $case->handoff_id)))->not->toContain((string) $case->handoff_id)
        ->and(($this->ids)(CrmWaitingAlerts::pendingFor($this->me)))->toContain((string) $case->handoff_id);
});
