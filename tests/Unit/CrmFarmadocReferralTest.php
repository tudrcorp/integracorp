<?php

declare(strict_types=1);

use App\Enums\CrmCaseOutcome;
use App\Jobs\SendCrmAttachmentsToFarmadocJob;
use App\Models\CrmHandoffAttachment;
use App\Models\CrmHandoffEnvelope;
use App\Models\CrmHandoffMessage;
use App\Models\User;
use App\Support\CrmInbox\Audit\CrmAuditTrail;
use App\Support\CrmInbox\CrmFarmadocReferral;
use App\Support\CrmInbox\CrmHandoffOutcome;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(Tests\TestCase::class);

/*
 * «Derivar a Farmadoc» desde Atención WhatsApp (23/12/2026). Escribe: todo dentro de una transacción revertida,
 * con Farmadoc, el bot y el disco simulados.
 */
beforeEach(function (): void {
    DB::beginTransaction();
    Storage::fake('local');
    Bus::fake([SendCrmAttachmentsToFarmadocJob::class]);
    config([
        'crm-inbox.takeover_url' => 'http://n8n.test/webhook/handoff/takeover',
        'crm-inbox.takeover_key' => 'local-key',
        'crm-inbox.reply_url' => '',
        'crm-inbox.finish_url' => '',
        'crm-inbox.farmadoc.handoff_url' => 'https://farmadoc.test/api/external/whatsapp-handoffs',
        'crm-inbox.farmadoc.token' => 'fd_prueba',
        'crm-inbox.farmadoc.whatsapp_number' => '0412-128-95-55',
    ]);
    $this->analyst = User::query()->where('status', 'ACTIVO')->orderBy('id')->firstOrFail();
    config(['farmadoc-test' => ['status' => 201, 'message' => '', 'calls' => 0, 'bot_ok' => true]]);
    Http::fake(function (Request $request) {
        if (str_starts_with($request->url(), 'https://farmadoc.test/')) {
            $status = (int) config('farmadoc-test.status');

            if (str_contains($request->url(), '/files')) {
                return Http::response(['ok' => $status < 300], $status);
            }

            config(['farmadoc-test.calls' => (int) config('farmadoc-test.calls') + 1]);

            return $status < 300
                ? Http::response(['data' => ['reference' => $request->data()['reference'] ?? null, 'conversation_id' => 4321]], $status)
                : Http::response(['message' => (string) config('farmadoc-test.message')], $status);
        }

        return config('farmadoc-test.bot_ok') ? Http::response(['ok' => true, 'message_id' => 'wamid.'.Str::random(6)]) : Http::response(['ok' => false], 500);
    });
});

afterEach(function (): void {
    DB::rollBack();
});

function farmadocCase(?int $takenBy, array $payload = []): CrmHandoffEnvelope
{
    return CrmHandoffEnvelope::query()->create([
        'handoff_id' => (string) random_int(700000000, 799999999),
        'phone' => '584246821009',
        'area' => 'operaciones',
        'motivo' => 'Línea de atención: Solicitar Información',
        'payload' => [
            'name' => 'Jesús Rodríguez',
            'phone_number_id' => 'sol2',
            'necesidad' => "Línea de atención · opción 3: Solicitar Información\nNombre: Jesús Rodríguez\nCédula: 9.177.223",
            ...$payload,
        ],
        'accepted_at' => now()->subMinutes(10),
        'taken_at' => $takenBy !== null ? now()->subMinutes(5) : null,
        'taken_by' => $takenBy,
    ]);
}

function farmadocAttachment(CrmHandoffEnvelope $case, string $mime, string $name, int $size = 2048): CrmHandoffAttachment
{
    $path = 'crm/attachments/'.Str::uuid().'.bin';
    Storage::disk('local')->put($path, str_repeat('a', $size));

    return CrmHandoffAttachment::query()->create([
        'message_id' => 'wamid.'.Str::random(10),
        'handoff_id' => $case->handoff_id,
        'phone' => $case->phone,
        'media_type' => str_starts_with($mime, 'image/') ? 'image' : (str_starts_with($mime, 'audio/') ? 'audio' : 'document'),
        'mime_type' => $mime,
        'original_name' => $name,
        'extension' => pathinfo($name, PATHINFO_EXTENSION),
        'size_bytes' => $size,
        'sha256' => hash('sha256', str_repeat('a', $size)),
        'disk' => 'local',
        'path' => $path,
    ]);
}

it('propone la nota con lo que se sabe, la cédula y solo los archivos que Farmadoc acepta', function (): void {
    $case = farmadocCase((int) $this->analyst->id);
    $recipe = farmadocAttachment($case, 'image/jpeg', 'recipe.jpg');
    farmadocAttachment($case, 'audio/ogg', 'nota.ogg');
    farmadocAttachment($case, 'application/pdf', 'enorme.pdf', 11 * 1024 * 1024);

    $draft = CrmFarmadocReferral::draft($case);

    expect($draft['note'])->toContain('Solicitar Información')
        ->and($draft['document'])->toBe('9177223')
        ->and($draft['name'])->toBe('Jesús Rodríguez')
        ->and(array_column($draft['files'], 'id'))->toBe([(int) $recipe->id])
        ->and(array_column($draft['skipped'], 'name'))->toBe(['nota.ogg', 'enorme.pdf'])
        ->and($draft['message'])->toContain('0412-128-95-55')->toContain('Jesús');
});

it('deriva: Farmadoc lo recibe, el cliente recibe su número, el caso se cierra y los archivos van en segundo plano', function (): void {
    $case = farmadocCase((int) $this->analyst->id);
    $recipe = farmadocAttachment($case, 'image/jpeg', 'recipe.jpg');

    $result = app(CrmFarmadocReferral::class)->refer($case, $this->analyst, 'medicamentos', '', 'Necesita losartán', [(int) $recipe->id, 999999999]);

    expect($result)->toMatchArray(['ok' => true, 'conversation_id' => 4321, 'files' => 1])
        ->and($case->refresh()->finished_at)->not->toBeNull()
        ->and($case->outcome)->toBe(CrmCaseOutcome::FarmadocReferred->value)
        ->and(CrmHandoffMessage::query()->where('handoff_id', $case->handoff_id)->where('kind', 'finish')->value('body'))->toContain('Farmadoc')->toContain('0412-128-95-55')
        ->and(DB::table('crm_audit_events')->where('handoff_id', $case->handoff_id)->where('event', CrmAuditTrail::FARMADOC_REFERRED)->count())->toBe(1);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://farmadoc.test/api/external/whatsapp-handoffs'
        && $request->hasHeader('Authorization', 'Bearer fd_prueba')
        && ($request->data()['reference'] ?? null) === 'SOL2-IC-'.$case->handoff_id
        && $request['origin'] === 'integracorp'
        && $request['line'] === 'sol2'
        && $request['document_number'] === '9177223'
        && str_contains((string) $request['reason'], 'Medicamentos')
        && $request['summary'] === 'Necesita losartán');
    Bus::assertDispatched(SendCrmAttachmentsToFarmadocJob::class, fn ($job): bool => $job->attachmentIds === [(int) $recipe->id] && $job->reference === 'SOL2-IC-'.$case->handoff_id);
});

it('si Farmadoc rechaza el caso no cambia nada aquí ni se le escribe al cliente', function (): void {
    config(['farmadoc-test.status' => 422, 'farmadoc-test.message' => 'El teléfono del cliente no es válido.']);
    $case = farmadocCase((int) $this->analyst->id);

    $result = app(CrmFarmadocReferral::class)->refer($case, $this->analyst, 'pedido', '', '', []);

    expect($result)->toMatchArray(['ok' => false, 'reason' => 'farmadoc_rejected', 'detail' => 'El teléfono del cliente no es válido.'])
        ->and($case->refresh()->finished_at)->toBeNull()
        ->and(CrmHandoffMessage::query()->where('handoff_id', $case->handoff_id)->count())->toBe(0);
    Bus::assertNotDispatched(SendCrmAttachmentsToFarmadocJob::class);
});

it('si el cierre falla, reintentar no duplica en Farmadoc y termina de cerrar', function (): void {
    $case = farmadocCase((int) $this->analyst->id);
    config(['farmadoc-test.bot_ok' => false]);

    expect(app(CrmFarmadocReferral::class)->refer($case, $this->analyst, 'medicamentos', '', '', []))->toMatchArray(['ok' => false, 'reason' => 'finish_failed'])
        ->and($case->refresh()->finished_at)->toBeNull();

    config(['farmadoc-test.bot_ok' => true]);

    expect(app(CrmFarmadocReferral::class)->refer($case, $this->analyst, 'medicamentos', '', '', []))->toMatchArray(['ok' => true])
        ->and($case->refresh()->outcome)->toBe(CrmCaseOutcome::FarmadocReferred->value)
        ->and(DB::table('crm_audit_events')->where('handoff_id', $case->handoff_id)->where('event', CrmAuditTrail::FARMADOC_REFERRED)->count())->toBe(1);

    $sent = Http::recorded(fn (Request $request): bool => $request->url() === 'https://farmadoc.test/api/external/whatsapp-handoffs');

    expect($sent)->toHaveCount(2)
        ->and(collect($sent)->map(fn (array $pair): ?string => $pair[0]->data()['reference'] ?? null)->unique()->values()->all())->toBe(['SOL2-IC-'.$case->handoff_id]);
});

it('solo deriva quien tomó el caso, con motivo y con la conexión configurada', function (): void {
    $referral = app(CrmFarmadocReferral::class);

    expect($referral->refer(farmadocCase(null), $this->analyst, 'medicamentos', '', '', []))->toMatchArray(['reason' => 'not_mine'])
        ->and($referral->refer(farmadocCase((int) $this->analyst->id + 100000), $this->analyst, 'medicamentos', '', '', []))->toMatchArray(['reason' => 'not_mine'])
        ->and($referral->refer(farmadocCase((int) $this->analyst->id), $this->analyst, 'otro', 'x', '', []))->toMatchArray(['reason' => 'reason'])
        ->and($referral->refer(farmadocCase((int) $this->analyst->id), $this->analyst, 'inventado', '', '', []))->toMatchArray(['reason' => 'reason']);

    config(['crm-inbox.farmadoc.token' => '']);

    expect(CrmFarmadocReferral::configured())->toBeFalse()
        ->and($referral->refer(farmadocCase((int) $this->analyst->id), $this->analyst, 'medicamentos', '', '', []))->toMatchArray(['reason' => 'unconfigured']);

    expect(Http::recorded(fn (Request $request): bool => str_starts_with($request->url(), 'https://farmadoc.test/')))->toHaveCount(0);
});

it('«Derivado a Farmadoc» no se puede elegir a mano al cerrar un caso', function (): void {
    expect(CrmCaseOutcome::options())->not->toHaveKey(CrmCaseOutcome::FarmadocReferred->value)
        ->and(CrmHandoffOutcome::parse(CrmCaseOutcome::FarmadocReferred->value, ''))->toBe(['ok' => false, 'reason' => 'outcome'])
        ->and(CrmCaseOutcome::FarmadocReferred->label())->toBe('Derivado a Farmadoc');
});

it('el job lleva cada archivo al expediente con id fijo y reintenta si Farmadoc cae', function (): void {
    $case = farmadocCase((int) $this->analyst->id);
    $recipe = farmadocAttachment($case, 'image/jpeg', 'recipe.jpg');
    $reference = 'SOL2-IC-'.$case->handoff_id;

    (new SendCrmAttachmentsToFarmadocJob($reference, (string) $case->handoff_id, [(int) $recipe->id]))->handle();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://farmadoc.test/api/external/whatsapp-handoffs/'.$reference.'/files'
        && $request['message_id'] === 'ic-att-'.$recipe->id
        && $request['mime_type'] === 'image/jpeg'
        && base64_decode((string) $request['content_base64']) === str_repeat('a', 2048));

    config(['farmadoc-test.status' => 503]);

    expect(fn () => (new SendCrmAttachmentsToFarmadocJob($reference, (string) $case->handoff_id, [(int) $recipe->id]))->handle())
        ->toThrow(RuntimeException::class);
});
