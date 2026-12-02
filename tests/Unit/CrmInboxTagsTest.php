<?php

declare(strict_types=1);

use App\Filament\Business\Pages\BibliotecaAtencion;
use App\Models\CrmHandoffEnvelope;
use App\Models\CrmTag;
use App\Models\User;
use App\Support\CrmInbox\CrmInboxQueue;
use App\Support\CrmInbox\CrmInboxTags;
use Illuminate\Support\Facades\DB;

uses(Tests\TestCase::class);

/**
 * Etiquetas de Atención WhatsApp: catálogo del SUPERADMIN, hasta 5 por caso, visibles para todo el equipo.
 * Escribe dentro de una transacción que siempre se revierte.
 */
beforeEach(function (): void {
    DB::beginTransaction();
    CrmInboxTags::forgetReady();

    $this->envelope = fn (string $handoffId, array $over = []): CrmHandoffEnvelope => CrmHandoffEnvelope::query()->create(array_merge([
        'handoff_id' => $handoffId,
        'phone' => '58412'.substr($handoffId, -7),
        'area' => 'comercial',
        'motivo' => 'prueba de etiquetas',
        'payload' => ['name' => 'Cliente Etiquetas'],
        'accepted_at' => now(),
        'last_customer_at' => now(),
    ], $over));
    $this->user = fn (array $departments): User => (new User)->forceFill(['name' => 'Prueba', 'email' => 'qa@tudrencasa.com', 'status' => 'ACTIVO', 'departament' => $departments]);
});

afterEach(function (): void {
    DB::rollBack();
});

it('solo el SUPERADMIN administra el catálogo y ve la pestaña Etiquetas', function (): void {
    $super = ($this->user)(['SUPERADMIN', 'NEGOCIOS']);
    $plain = ($this->user)(['NEGOCIOS']);

    expect(CrmInboxTags::canManage($super))->toBeTrue()
        ->and(CrmInboxTags::canManage($plain))->toBeFalse()
        ->and(CrmInboxTags::canManage(null))->toBeFalse();

    auth()->setUser($super);
    expect((new BibliotecaAtencion)->tabs())->toHaveKey('etiquetas');

    auth()->setUser($plain);
    expect((new BibliotecaAtencion)->tabs())->not->toHaveKey('etiquetas');
});

it('pone y quita una etiqueta con el mismo toque y la huella de la bandeja cambia', function (): void {
    $envelope = ($this->envelope)('990000000000101');
    $tag = CrmTag::query()->create(['name' => 'Urgente QA', 'color' => 'red']);
    $before = CrmInboxQueue::fingerprint(['comercial'], true, null);

    expect(CrmInboxTags::toggle($envelope, (int) $tag->id, 7))->toBe(['ok' => true, 'attached' => true, 'name' => 'Urgente QA']);

    $tagged = CrmInboxQueue::fingerprint(['comercial'], true, null);

    expect($tagged)->not->toBe($before)
        ->and(CrmInboxTags::toggle($envelope, (int) $tag->id, 7)['attached'])->toBeFalse()
        ->and(CrmInboxQueue::fingerprint(['comercial'], true, null))->not->toBe($tagged);
});

it('admite hasta cinco etiquetas por caso y no etiqueta casos cerrados', function (): void {
    $envelope = ($this->envelope)('990000000000102');
    $closed = ($this->envelope)('990000000000103', ['closed_at' => now()]);
    $tags = collect(['A QA', 'B QA', 'C QA', 'D QA', 'E QA', 'F QA'])->map(fn (string $name) => CrmTag::query()->create(['name' => $name, 'color' => 'blue']));

    $tags->take(5)->each(fn (CrmTag $tag) => CrmInboxTags::toggle($envelope, (int) $tag->id, 7));

    expect(CrmInboxTags::toggle($envelope, (int) $tags->last()->id, 7))->toBe(['ok' => false, 'reason' => 'limit'])
        ->and(CrmInboxTags::toggle($closed, (int) $tags->first()->id, 7))->toBe(['ok' => false, 'reason' => 'closed'])
        ->and(CrmInboxTags::toggle($envelope, 999999999, 7)['ok'])->toBeFalse();
});

it('la cola y el caso abierto traen las etiquetas con su color', function (): void {
    $envelope = ($this->envelope)('990000000000104');
    $tag = CrmTag::query()->create(['name' => 'Espera pago QA', 'color' => 'teal']);
    CrmInboxTags::toggle($envelope, (int) $tag->id, 7);

    $row = collect(CrmInboxQueue::snapshot(['comercial'], true, 200)['rows'])->firstWhere('handoff_id', '990000000000104');
    $case = CrmInboxQueue::find('990000000000104', ['comercial'], true);

    expect($row['tags'])->toBe([['id' => (int) $tag->id, 'name' => 'Espera pago QA', 'color' => 'teal', 'hex' => CrmInboxTags::COLORS['teal']['hex']]])
        ->and($case['tags'])->toBe($row['tags']);
});

it('eliminar una etiqueta la quita de todos los casos, abiertos y del historial', function (): void {
    $open = ($this->envelope)('990000000000105');
    $closed = ($this->envelope)('990000000000106', ['closed_at' => now()]);
    $tag = CrmTag::query()->create(['name' => 'Llamar QA', 'color' => 'violet']);
    CrmInboxTags::toggle($open, (int) $tag->id, 7);
    DB::table('crm_handoff_envelope_tag')->insert(['crm_handoff_envelope_id' => $closed->id, 'crm_tag_id' => $tag->id, 'created_at' => now(), 'updated_at' => now()]);

    expect(CrmInboxTags::usage((int) $tag->id))->toBe(['open' => 1, 'total' => 2]);

    $tag->delete();

    expect(DB::table('crm_handoff_envelope_tag')->where('crm_tag_id', $tag->id)->count())->toBe(0);
});

it('limpia el nombre, detecta repetidos y deja la paleta cerrada', function (): void {
    CrmTag::query()->create(['name' => 'Urgente QA', 'color' => 'red']);

    expect(CrmInboxTags::name('  Muy   urgente  '))->toBe('Muy urgente')
        ->and(mb_strlen(CrmInboxTags::name(str_repeat('x', 80))))->toBe(CrmInboxTags::NAME_MAX)
        ->and(CrmInboxTags::nameTaken('urgente qa'))->toBeTrue()
        ->and(CrmInboxTags::color('fucsia'))->toBe('gray')
        ->and(CrmInboxTags::hex('fucsia'))->toBe(CrmInboxTags::COLORS['gray']['hex']);
});
