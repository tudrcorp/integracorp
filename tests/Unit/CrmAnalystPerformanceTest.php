<?php

declare(strict_types=1);

use App\Filament\Business\Pages\AuditoriaWhatsapp;
use App\Filament\Business\Pages\GestionAnalistasWhatsapp;
use App\Models\CrmHandoffEnvelope;
use App\Support\CrmInbox\Audit\CrmAlertAudit;
use App\Support\CrmInbox\Audit\CrmAnalystPerformance;
use App\Support\CrmInbox\Audit\CrmAuditTrail;
use App\Support\CrmInbox\CrmInboxPresence;
use App\Support\CrmInbox\CrmPresenceLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(Tests\TestCase::class);

/*
 * Gestión de analistas de Atención WhatsApp (23/12/2026). Escribe: todo dentro de una transacción revertida.
 */
beforeEach(function (): void {
    DB::beginTransaction();
    CrmPresenceLog::forgetSchema();
    CrmAuditTrail::forgetSchema();
});

afterEach(function (): void {
    Carbon::setTestNow();
    DB::rollBack();
});

function performanceCase(): CrmHandoffEnvelope
{
    return CrmHandoffEnvelope::query()->latest('id')->firstOrFail();
}

/**
 * Un usuario sin estados guardados: así los tramos de la prueba no se mezclan con los reales.
 */
function performanceAnalyst(): int
{
    return (int) DB::table('users')
        ->where('status', 'ACTIVO')
        ->whereNotIn('id', DB::table('crm_analyst_presence_log')->select('user_id'))
        ->whereNotIn('id', DB::table('crm_analyst_presence')->select('user_id'))
        ->orderBy('id')
        ->value('id');
}

it('mide las horas por estado y guarda los huecos sin señal como desconectado', function (): void {
    $user = performanceAnalyst();
    $signal = function (string $at) use ($user): void {
        Carbon::setTestNow(Carbon::parse($at));
        DB::table('crm_analyst_presence')->where('user_id', $user)->update(['seen_at' => now()]);
    };

    Carbon::setTestNow(Carbon::parse('2026-12-22 08:00:00'));
    CrmInboxPresence::set($user, CrmInboxPresence::AVAILABLE);

    $signal('2026-12-22 08:29:00');
    Carbon::setTestNow(Carbon::parse('2026-12-22 08:30:00'));
    CrmInboxPresence::set($user, CrmInboxPresence::AWAY);

    $signal('2026-12-22 08:39:00');
    Carbon::setTestNow(Carbon::parse('2026-12-22 08:40:00'));
    CrmInboxPresence::set($user, CrmInboxPresence::AVAILABLE);

    Carbon::setTestNow(Carbon::parse('2026-12-22 09:30:00'));
    CrmInboxPresence::touch($user);
    DB::table('crm_analyst_presence')->where('user_id', $user)->update(['seen_at' => now()]);

    Carbon::setTestNow(Carbon::parse('2026-12-22 10:00:00'));
    DB::table('crm_analyst_presence')->where('user_id', $user)->update(['seen_at' => now()]);

    $totals = CrmPresenceLog::totals(Carbon::parse('2026-12-22 00:00:00'), Carbon::parse('2026-12-22 23:59:59'), [$user])[$user];

    expect(intdiv($totals['available'], 60))->toBe(60)
        ->and(intdiv($totals['away'], 60))->toBe(10)
        ->and(intdiv($totals['offline'], 60))->toBe(50);
});

it('no repite el tramo si el analista elige el mismo estado', function (): void {
    $user = performanceAnalyst();
    $before = DB::table('crm_analyst_presence_log')->where('user_id', $user)->count();

    CrmInboxPresence::set($user, CrmInboxPresence::BUSY);
    CrmInboxPresence::set($user, CrmInboxPresence::BUSY);

    expect(DB::table('crm_analyst_presence_log')->where('user_id', $user)->count())->toBe($before + 1)
        ->and(DB::table('crm_analyst_presence_log')->where('user_id', $user)->whereNull('ended_at')->count())->toBe(1);
});

it('registra el aviso una sola vez por analista y mide la reacción al tomarlo', function (): void {
    $case = performanceCase();
    $user = performanceAnalyst();
    $item = ['id' => (string) $case->handoff_id, 'kind' => 'new'];

    Carbon::setTestNow(now());
    CrmAlertAudit::shown($user, [$item]);
    CrmAlertAudit::shown($user, [$item]);
    Carbon::setTestNow(now()->addSeconds(25));
    CrmAlertAudit::taken($user, $case);

    $shown = DB::table('crm_audit_events')->where('handoff_id', $case->handoff_id)->where('actor_id', $user)->where('event', CrmAuditTrail::ALERT_SHOWN)->count();
    $taken = DB::table('crm_audit_events')->where('handoff_id', $case->handoff_id)->where('actor_id', $user)->where('event', CrmAuditTrail::ALERT_TAKEN)->value('data');

    expect($shown)->toBe(1)
        ->and(json_decode((string) $taken, true)['reaction_seconds'])->toBe(25);
});

it('cuenta tomados, derivados por área, traspasos, avisos dejados pasar y mensajes de cada analista', function (): void {
    $case = performanceCase();
    [$ana, $beto] = DB::table('users')->where('status', 'ACTIVO')->orderBy('id')->limit(2)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    Carbon::setTestNow(Carbon::parse('2026-12-21 09:00:00'));

    CrmAlertAudit::shown($beto, [['id' => (string) $case->handoff_id, 'kind' => 'new']]);
    CrmAuditTrail::record($case, CrmAuditTrail::TAKEN, $ana, []);
    Carbon::setTestNow(now()->addMinutes(2));
    CrmAuditTrail::record($case, CrmAuditTrail::MESSAGE, $ana, ['direction' => 'out', 'kind' => 'message', 'body' => 'Hola']);
    Carbon::setTestNow(now()->addMinutes(3));
    CrmAuditTrail::record($case, CrmAuditTrail::MOVED, $ana, ['from_area' => 'comercial', 'to_area' => 'operaciones', 'to_label' => 'Operaciones']);
    CrmAuditTrail::record($case, CrmAuditTrail::RELAYED, $ana, ['from_id' => $ana, 'to_id' => $beto, 'to_name' => 'Beto']);

    $report = CrmAnalystPerformance::build(Carbon::parse('2026-12-21 00:00:00'), Carbon::parse('2026-12-21 23:59:59'));
    $a = $report['analysts'][$ana];
    $b = $report['analysts'][$beto];

    expect($a['taken'])->toBe(1)
        ->and($a['moved_out'])->toBe(1)
        ->and($a['moved_to'])->toBe(['Operaciones' => 1])
        ->and($a['relays_out'])->toBe(1)
        ->and($a['derived'])->toBe(2)
        ->and($a['messages'])->toBe(1)
        ->and($a['first_reply_median'])->toBe(120)
        ->and($a['handle_median'])->toBe(300)
        ->and($b['relays_in'])->toBe(1)
        ->and($b['alerts_shown'])->toBe(1)
        ->and($b['alerts_missed'])->toBe(0)
        ->and($b['alerts_taken_by_other'])->toBe(1)
        ->and($report['team']['attended'])->toBe(2);
});

it('la línea de tiempo trae lo que hizo el analista y los traspasos que recibió', function (): void {
    $case = performanceCase();
    [$ana, $beto] = DB::table('users')->where('status', 'ACTIVO')->orderBy('id')->limit(2)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    Carbon::setTestNow(Carbon::parse('2026-12-21 10:00:00'));

    CrmAuditTrail::record($case, CrmAuditTrail::RELAYED, $ana, ['from_id' => $ana, 'to_id' => $beto, 'to_name' => 'Beto']);

    $labels = array_column(CrmAnalystPerformance::timeline($beto, Carbon::parse('2026-12-21 00:00:00'), Carbon::parse('2026-12-21 23:59:59'))['items'], 'label');

    expect($labels)->toContain('Recibió un caso por traspaso');
});

it('quien consulta no aparece en su propio reporte', function (): void {
    $case = performanceCase();
    $user = performanceAnalyst();
    Carbon::setTestNow(Carbon::parse('2026-12-21 11:00:00'));
    CrmAuditTrail::record($case, CrmAuditTrail::TAKEN, $user, []);

    $report = CrmAnalystPerformance::build(Carbon::parse('2026-12-21 00:00:00'), Carbon::parse('2026-12-21 23:59:59'), '', $user);

    expect($report['analysts'])->not->toHaveKey($user);
});

it('la página de gestión usa el mismo permiso que la auditoría', function (): void {
    $source = file_get_contents(app_path('Filament/Business/Pages/GestionAnalistasWhatsapp.php'));

    expect($source)->toContain('return AuditoriaWhatsapp::canAccess();')
        ->and($source)->toContain('abort_unless(static::canAccess(), 403);')
        ->and(GestionAnalistasWhatsapp::getSlug())->toBe('gestion-analistas-whatsapp')
        ->and(class_exists(AuditoriaWhatsapp::class))->toBeTrue();
});

it('las modales registran posponer, abrir sin tomar y tomar desde el aviso', function (): void {
    $incoming = file_get_contents(app_path('Livewire/CrmIncomingAlertModal.php'));
    $waiting = file_get_contents(app_path('Livewire/CrmWaitingAlertModal.php'));

    expect($incoming)->toContain('CrmAlertAudit::shown(')
        ->and($incoming)->toContain('CrmAlertAudit::snoozed(')
        ->and($incoming)->toContain('CrmAlertAudit::opened(')
        ->and($incoming)->toContain('CrmAlertAudit::taken(')
        ->and($incoming)->toContain("CrmInboxPresence::AWAY, 'aviso'")
        ->and($waiting)->toContain('CrmAlertAudit::MODAL_WAITING');
});

it('cuenta como dejado pasar solo el aviso que nadie tomó, no el que sigue recién mostrado', function (): void {
    $case = 'qa-aviso-'.uniqid();
    $user = performanceAnalyst();
    Carbon::setTestNow(Carbon::parse('2026-12-20 09:00:00'));
    CrmAlertAudit::shown($user, [['id' => $case, 'kind' => 'new']]);

    $fresh = CrmAnalystPerformance::build(Carbon::parse('2026-12-20 00:00:00'), Carbon::parse('2026-12-20 23:59:59'), '', null, $user)['analysts'][$user];

    CrmAuditTrail::record($case, CrmAuditTrail::CLOSED, null, []);
    $ended = CrmAnalystPerformance::build(Carbon::parse('2026-12-20 00:00:00'), Carbon::parse('2026-12-20 23:59:59'), '', null, $user)['analysts'][$user];

    expect($fresh['alerts_missed'])->toBe(0)
        ->and($ended['alerts_missed'])->toBe(1)
        ->and($ended['alerts_taken_by_other'])->toBe(0);
});

it('«Ausente» no sigue sumando horas cuando la bandeja dejó de dar señales', function (): void {
    $user = performanceAnalyst();
    Carbon::setTestNow(Carbon::parse('2026-12-19 18:00:00'));
    CrmInboxPresence::set($user, CrmInboxPresence::AWAY);
    Carbon::setTestNow(Carbon::parse('2026-12-20 08:00:00'));

    $totals = CrmPresenceLog::totals(Carbon::parse('2026-12-19 00:00:00'), Carbon::parse('2026-12-20 23:59:59'), [$user])[$user];

    expect(intdiv($totals['away'], 60))->toBe(CrmPresenceLog::offlineMinutes());
});

it('la señal periódica de la bandeja no cambia el estado que eligió el analista', function (): void {
    $user = performanceAnalyst();
    Carbon::setTestNow(Carbon::parse('2026-12-19 10:00:00'));
    CrmInboxPresence::set($user, CrmInboxPresence::AVAILABLE);
    Carbon::setTestNow(Carbon::parse('2026-12-19 10:01:00'));
    CrmInboxPresence::set($user, CrmInboxPresence::AWAY);

    CrmPresenceLog::touched($user, CrmInboxPresence::AVAILABLE, Carbon::parse('2026-12-19 10:01:00'));

    $open = DB::table('crm_analyst_presence_log')->where('user_id', $user)->whereNull('ended_at')->get();

    expect($open)->toHaveCount(1)
        ->and($open->first()->status)->toBe(CrmInboxPresence::AWAY);
});
