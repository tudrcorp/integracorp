<?php

declare(strict_types=1);

use App\Filament\Shared\AffiliationLog\AffiliationLogRelationManager;
use App\Models\Affiliation;
use App\Models\AffiliationLogEntry;
use App\Models\AffiliationObservation;
use App\Support\AffiliationLog\AffiliationLogFromAudit;
use App\Support\AffiliationLog\AffiliationLogger;
use Illuminate\Support\Facades\DB;

uses(Tests\TestCase::class);

/*
 * Bitácora de afiliaciones (22/12/2026). Escribe: todo dentro de una transacción revertida.
 */
beforeEach(function (): void {
    DB::beginTransaction();
    AffiliationLogger::flushMemory();
    AffiliationLogger::writeImmediately();
});

afterEach(function (): void {
    AffiliationLogger::writeImmediately(false);
    DB::rollBack();
});

function affiliationLogLatest(int $affiliationId, string $type = AffiliationLogEntry::TYPE_INDIVIDUAL): ?AffiliationLogEntry
{
    return AffiliationLogEntry::query()->forAffiliation($type, $affiliationId)->latest('id')->first();
}

it('registra en la bitácora los cambios del afiliado, su voucher ILS y el estatus de la afiliación', function (): void {
    $affiliation = Affiliation::query()->whereHas('affiliates')->latest('id')->firstOrFail();
    $affiliate = $affiliation->affiliates()->firstOrFail();

    $affiliate->update(['phone' => '0414-9990001']);
    $phone = affiliationLogLatest($affiliation->id);

    $affiliate->update(['vaucherIls' => 'QA-ILS-77', 'document_ils' => 'vouchers/qa.pdf']);
    $voucher = affiliationLogLatest($affiliation->id);

    expect($phone->category)->toBe('afiliados')
        ->and($phone->title)->toContain('Teléfono')
        ->and($phone->affiliate_id)->toBe($affiliate->id)
        ->and($phone->details['changes'][0]['new'])->toBe('0414-9990001')
        ->and($voucher->category)->toBe('vouchers')
        ->and($voucher->title)->toContain('QA-ILS-77');
});

it('registra observaciones con su autor y no deja editar ni borrar la bitácora', function (): void {
    $affiliation = Affiliation::query()->latest('id')->firstOrFail();

    AffiliationObservation::query()->create(['affiliation_id' => $affiliation->id, 'description' => 'NOTA QA', 'created_by' => 'Analista QA']);
    $entry = affiliationLogLatest($affiliation->id);

    expect($entry->category)->toBe('observaciones')
        ->and($entry->title)->toBe('Observación: NOTA QA')
        ->and($entry->user_name)->toBe('Analista QA')
        ->and(fn () => $entry->update(['title' => 'otro']))->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class);
});

it('no ensucia la bitácora con cambios solo de campos técnicos y no repite un evento con la misma llave', function (): void {
    $affiliation = Affiliation::query()->whereHas('affiliates')->latest('id')->firstOrFail();
    $affiliate = $affiliation->affiliates()->firstOrFail();
    $before = AffiliationLogEntry::query()->count();

    $technical = AffiliationLogFromAudit::project('affiliate', $affiliate->id, null, 'updated', ['identity_name_key' => ['old' => 'a', 'new' => 'b']]);
    $first = AffiliationLogger::record(AffiliationLogEntry::TYPE_INDIVIDUAL, $affiliation->id, 'datos', 'qa', 'Evento QA', dedupeKey: 'qa:llave-unica');
    $again = AffiliationLogger::record(AffiliationLogEntry::TYPE_INDIVIDUAL, $affiliation->id, 'datos', 'qa', 'Evento QA', dedupeKey: 'qa:llave-unica');

    expect($technical)->toBeFalse()
        ->and($first)->toBeTrue()
        ->and($again)->toBeFalse()
        ->and(AffiliationLogEntry::query()->count())->toBe($before + 1);
});

it('muestra la pestaña «Bitácora» en las afiliaciones de Negocios, Administración y el panel de administrador', function (string $resource): void {
    expect($resource::getRelations())->toContain(AffiliationLogRelationManager::class);
})->with([
    App\Filament\Business\Resources\Affiliations\AffiliationResource::class,
    App\Filament\Business\Resources\AffiliationCorporates\AffiliationCorporateResource::class,
    App\Filament\Administration\Resources\Affiliations\AffiliationResource::class,
    App\Filament\Administration\Resources\AffiliationCorporates\AffiliationCorporateResource::class,
    App\Filament\Resources\Affiliations\AffiliationResource::class,
    App\Filament\Resources\AffiliationCorporates\AffiliationCorporateResource::class,
]);

it('los portales de agentes y agencias no tienen la bitácora', function (): void {
    foreach (['Agents', 'General', 'Master'] as $panel) {
        $source = file_get_contents(app_path("Filament/{$panel}/Resources/Affiliations/AffiliationResource.php"));

        expect($source)->not->toContain('AffiliationLogRelationManager');
    }
});

it('la ficha de Negocios y Administración trae la pestaña «Bitácora» dentro de sus pestañas', function (): void {
    foreach ([
        'Filament/Business/Resources/Affiliations/Schemas/AffiliationInfolist.php',
        'Filament/Business/Resources/AffiliationCorporates/Schemas/AffiliationCorporateInfolist.php',
    ] as $file) {
        expect(file_get_contents(app_path($file)))->toContain('AffiliationLogTab::KEY => AffiliationLogTab::make()');
    }

    $tab = App\Filament\Shared\AffiliationLog\AffiliationLogTab::make();

    expect($tab->getLabel())->toBe('Bitácora');
});

it('la bitácora se puede cargar por nombre (la pestaña la pide diferida al abrirla)', function (): void {
    $registry = app(Livewire\Mechanisms\ComponentRegistry::class);

    expect($registry->getClass('app.filament.shared.affiliation-log.affiliation-log-relation-manager'))->toBe(AffiliationLogRelationManager::class);
});

it('no registra lo que se recalcula solo: días del voucher, edad, llaves técnicas o seguimiento de cobranza', function (): void {
    $affiliation = Affiliation::query()->whereHas('affiliates')->latest('id')->firstOrFail();
    $affiliate = $affiliation->affiliates()->firstOrFail();
    $before = AffiliationLogEntry::query()->count();

    $noise = [
        AffiliationLogFromAudit::project('affiliate', $affiliate->id, null, 'updated', ['numberDays' => ['old' => 10, 'new' => 9]]),
        AffiliationLogFromAudit::project('affiliate', $affiliate->id, null, 'updated', ['age' => ['old' => 30, 'new' => 31], 'identity_name_key' => ['old' => 'a', 'new' => 'b']]),
        AffiliationLogFromAudit::project('affiliation', $affiliation->id, null, 'updated', ['follow_up_status' => ['old' => 'A', 'new' => 'B']]),
    ];

    expect($noise)->toBe([false, false, false])
        ->and(AffiliationLogEntry::query()->count())->toBe($before);
});

it('una carga masiva de afiliados queda como una sola entrada con la lista de personas', function (): void {
    $row = fn (int $i): array => [
        '_group' => 'inclusion', 'affiliation_type' => 'corporate', 'affiliation_id' => 5, 'affiliate_id' => $i, 'affiliate_name' => 'Persona '.$i,
        'category' => 'afiliados', 'event' => 'affiliate_corporate.created', 'title' => 'Afiliado incluido: Persona '.$i, 'details' => null,
        'user_id' => 1, 'user_name' => 'Analista', 'panel' => 'business', 'source' => 'web', 'dedupe_key' => null,
        'occurred_at' => '2026-12-22 10:00:00.000', 'created_at' => '2026-12-22 10:00:00.000',
    ];
    $collapse = new ReflectionMethod(AffiliationLogger::class, 'collapse');

    $many = $collapse->invoke(null, array_map($row, range(1, 40)));
    $few = $collapse->invoke(null, array_map($row, range(1, 3)));
    $repeated = $collapse->invoke(null, [$row(1), $row(1)]);

    expect($many)->toHaveCount(1)
        ->and($many[0]['title'])->toBe('Se incluyeron 40 afiliados en la misma operación')
        ->and(json_decode($many[0]['details'], true)['people'])->toHaveCount(40)
        ->and($few)->toHaveCount(3)
        ->and($repeated)->toHaveCount(1);
});

it('lo que se revierte en una transacción no queda en la bitácora', function (): void {
    AffiliationLogger::writeImmediately(false);
    $affiliation = Affiliation::query()->latest('id')->firstOrFail();
    $before = AffiliationLogEntry::query()->count();

    DB::beginTransaction();
    AffiliationObservation::query()->create(['affiliation_id' => $affiliation->id, 'description' => 'SE REVIERTE', 'created_by' => 'QA']);
    DB::rollBack();
    AffiliationLogger::flush();

    expect(AffiliationLogEntry::query()->count())->toBe($before);
});
