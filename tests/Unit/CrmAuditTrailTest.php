<?php

declare(strict_types=1);

use App\Enums\CrmCaseOutcome;
use App\Models\CrmAuditEvent;
use App\Models\CrmHandoffEnvelope;
use App\Models\CrmHandoffMessage;
use App\Support\CrmInbox\Audit\CrmAuditCase;
use App\Support\CrmInbox\Audit\CrmAuditDocuments;
use App\Support\CrmInbox\Audit\CrmAuditReconciler;
use App\Support\CrmInbox\Audit\CrmAuditSealer;
use App\Support\CrmInbox\Audit\CrmAuditStats;
use App\Support\CrmInbox\Audit\CrmAuditTrail;
use App\Support\CrmInbox\CrmHandoffClose;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(Tests\TestCase::class);

beforeEach(function (): void {
    DB::beginTransaction();
    CrmAuditTrail::forgetSchema();

    if (! CrmAuditTrail::ready()) {
        $this->markTestSkipped('La migración de auditoría no está aplicada en esta base.');
    }
});

afterEach(fn () => DB::rollBack());

function auditEnvelope(string $handoffId, string $area = 'comercial'): CrmHandoffEnvelope
{
    return CrmHandoffEnvelope::query()->create([
        'handoff_id' => $handoffId,
        'phone' => '58412'.random_int(1000000, 9999999),
        'area' => $area,
        'motivo' => 'Prueba de auditoría',
        'payload' => ['name' => 'Cliente Prueba', 'mensajes' => [['direction' => 'in', 'text' => 'hola', 'hora' => '10:00']]],
        'accepted_at' => now()->subMinutes(5),
    ]);
}

it('registra la llegada del caso y cada mensaje con copia completa del texto', function (): void {
    $envelope = auditEnvelope('T-AUD-ARR');

    $message = CrmHandoffMessage::query()->create([
        'message_id' => 'aud-test-in-1',
        'handoff_id' => 'T-AUD-ARR',
        'phone' => $envelope->phone,
        'body' => 'Quiero cotizar un plan',
        'received_at' => now(),
        'direction' => 'in',
    ]);

    $events = CrmAuditEvent::query()->where('handoff_id', 'T-AUD-ARR')->orderBy('id')->get();

    expect($events->pluck('event')->all())->toBe([CrmAuditTrail::ARRIVED, CrmAuditTrail::MESSAGE])
        ->and($events[1]->payload()['body'])->toBe('Quiero cotizar un plan')
        ->and($events[1]->payload()['body_sha256'])->toBe(hash('sha256', 'Quiero cotizar un plan'))
        ->and((int) $events[1]->message_id)->toBe((int) $message->id);
});

it('conserva el texto original aunque el mensaje se altere o se borre en la bandeja', function (): void {
    $envelope = auditEnvelope('T-AUD-EDIT');
    $message = CrmHandoffMessage::query()->create([
        'message_id' => 'aud-test-in-2', 'handoff_id' => 'T-AUD-EDIT', 'phone' => $envelope->phone,
        'body' => 'texto original', 'received_at' => now(), 'direction' => 'in',
    ]);

    $message->forceFill(['body' => 'texto cambiado'])->save();

    $case = CrmAuditCase::build('T-AUD-EDIT');

    expect($case['conversation'][0]['body'])->toBe('texto original')
        ->and($case['conversation'][0]['changed'])->toBeTrue()
        ->and(CrmAuditEvent::query()->where('handoff_id', 'T-AUD-EDIT')->where('event', CrmAuditTrail::MESSAGE_CHANGED)->exists())->toBeTrue();

    $message->delete();

    expect(CrmAuditEvent::query()->where('handoff_id', 'T-AUD-EDIT')->where('event', CrmAuditTrail::MESSAGE_DELETED)->exists())->toBeTrue()
        ->and(CrmAuditCase::build('T-AUD-EDIT')['conversation'][0]['missing'])->toBeTrue();
});

it('registra el cierre en la misma transacción, con quién y el resultado', function (): void {
    $envelope = auditEnvelope('T-AUD-CLOSE');

    $result = app(CrmHandoffClose::class)->close($envelope->fresh(), 2, CrmCaseOutcome::Spam, null);

    $event = CrmAuditEvent::query()->where('handoff_id', 'T-AUD-CLOSE')->where('event', CrmAuditTrail::CLOSED)->first();

    expect($result['ok'])->toBeTrue()
        ->and($event)->not->toBeNull()
        ->and((int) $event->actor_id)->toBe(2)
        ->and($event->payload()['outcome'])->toBe('spam')
        ->and($event->dedupe_key)->toBe(CrmAuditTrail::envelopeKey((int) $envelope->id, CrmAuditTrail::CLOSED));
});

it('no duplica al reconstruir varias veces', function (): void {
    auditEnvelope('T-AUD-REB');

    CrmAuditReconciler::run(Carbon::now()->subHour());
    $before = CrmAuditEvent::query()->where('handoff_id', 'T-AUD-REB')->count();
    CrmAuditReconciler::run(Carbon::now()->subHour());

    expect(CrmAuditEvent::query()->where('handoff_id', 'T-AUD-REB')->count())->toBe($before);
});

it('arma los tramos de quién tuvo el caso a partir de la toma y los traspasos', function (): void {
    auditEnvelope('T-AUD-SEG');
    $t0 = now()->subMinutes(30);

    CrmAuditTrail::record('T-AUD-SEG', CrmAuditTrail::TAKEN, 2, [], $t0);
    CrmAuditTrail::record('T-AUD-SEG', CrmAuditTrail::RELAYED, 2, ['from_id' => 2, 'to_id' => 46, 'to_name' => 'Otro'], $t0->copy()->addMinutes(10));
    CrmAuditTrail::record('T-AUD-SEG', CrmAuditTrail::FINISHED, 46, ['outcome' => 'vendido'], $t0->copy()->addMinutes(20));

    $events = CrmAuditEvent::query()->where('handoff_id', 'T-AUD-SEG')->orderBy('occurred_at')->orderBy('id')->get();
    $segments = CrmAuditCase::segments($events);

    expect($segments)->toHaveCount(2)
        ->and($segments[0]['user_id'])->toBe(2)
        ->and($segments[0]['to'] - $segments[0]['from'])->toBe(600)
        ->and($segments[1]['user_id'])->toBe(46)
        ->and($segments[1]['end'])->toBe(CrmAuditTrail::LABELS[CrmAuditTrail::FINISHED]);
});

it('detecta un registro alterado o borrado después de sellar', function (): void {
    auditEnvelope('T-AUD-SEAL');
    CrmAuditSealer::seal();

    expect(CrmAuditSealer::verify()['ok'])->toBeTrue();

    $target = CrmAuditEvent::query()->where('handoff_id', 'T-AUD-SEAL')->first();
    DB::table('crm_audit_events')->where('id', $target->id)->update(['data' => '{"alterado":true}']);

    $result = CrmAuditSealer::verify();

    expect($result['ok'])->toBeFalse()
        ->and(collect($result['problems'])->pluck('reason')->implode(' '))->toContain('alterado');
});

it('no permite editar ni borrar la bitácora desde el modelo', function (): void {
    auditEnvelope('T-AUD-RO');
    $event = CrmAuditEvent::query()->where('handoff_id', 'T-AUD-RO')->firstOrFail();

    expect(fn () => $event->update(['event' => 'otro']))->toThrow(LogicException::class)
        ->and(fn () => $event->delete())->toThrow(LogicException::class);
});

it('verifica el documento emitido contra la bitácora', function (): void {
    auditEnvelope('T-AUD-DOC');
    CrmAuditSealer::seal();
    $seq = (int) CrmAuditEvent::query()->max('seal_seq');
    $user = App\Models\User::factory()->make(['id' => 2, 'name' => 'Auditor']);

    $document = CrmAuditDocuments::issue('expediente', 'pdf', 'Prueba', ['handoff_id' => 'T-AUD-DOC', 'seq_to' => $seq], CrmAuditDocuments::caseContentHash('T-AUD-DOC', $seq), $user);
    $recompute = fn (array $scope): string => CrmAuditDocuments::caseContentHash($scope['handoff_id'], $scope['seq_to']);

    expect(CrmAuditDocuments::verify($document->code, $recompute)['matches'])->toBeTrue()
        ->and(CrmAuditDocuments::verify('AW-XXXX-XXXX', $recompute)['found'])->toBeFalse();
});

it('atribuye el tiempo de respuesta a quien tenía el caso', function (): void {
    $envelope = auditEnvelope('T-AUD-STAT');
    $start = now()->subHour();

    CrmAuditTrail::record('T-AUD-STAT', CrmAuditTrail::TAKEN, 2, [], $start);

    foreach ([['in', null, 5], ['out', 2, 7]] as [$direction, $user, $minute]) {
        CrmHandoffMessage::query()->create([
            'message_id' => 'aud-stat-'.$minute, 'handoff_id' => 'T-AUD-STAT', 'phone' => $envelope->phone,
            'body' => 'm'.$minute, 'received_at' => $start->copy()->addMinutes($minute), 'direction' => $direction,
            'kind' => 'message', 'status' => $direction === 'out' ? 'sent' : 'received', 'user_id' => $user,
        ]);
    }

    $stats = CrmAuditStats::build(now()->subDay(), now());

    expect($stats['analysts'][2]['taken'])->toBeGreaterThanOrEqual(1)
        ->and($stats['cases'][2])->toHaveKey('T-AUD-STAT');
});

it('protege el acceso y excluye a quien audita de su propia auditoría', function (): void {
    $page = file_get_contents(app_path('Filament/Business/Pages/AuditoriaWhatsapp.php'));

    expect($page)->toContain('AUDIT_WHATSAPP_INBOX')
        ->toContain('abort_unless(static::canAccess(), 403)')
        ->toContain('participatedIds')
        ->toContain("unset(\$report['analysts'][\$viewer]")
        ->toContain('AUDIT_CRM_CASE_VIEWED');
});

it('engancha la bitácora en todas las acciones que cambian un caso', function (string $class, string $event): void {
    expect(file_get_contents(app_path('Support/CrmInbox/'.$class.'.php')))
        ->toContain('CrmAuditTrail::'.$event)
        ->toContain('DB::transaction');
})->with([
    ['CrmHandoffTakeover', 'TAKEN'],
    ['CrmHandoffAssign', 'ASSIGNED'],
    ['CrmHandoffMove', 'MOVED'],
    ['CrmHandoffRelay', 'RELAYED'],
    ['CrmHandoffRelease', 'RELEASED'],
    ['CrmHandoffFinish', 'FINISHED'],
    ['CrmHandoffClose', 'CLOSED'],
    ['CrmHandoffFollowUp', 'FOLLOW_UP_SET'],
]);
