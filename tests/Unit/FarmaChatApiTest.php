<?php

declare(strict_types=1);

use App\Jobs\NotifyCrmHandoffJob;
use App\Models\ApiPartner;
use App\Models\CrmHandoffEnvelope;
use App\Support\ApiPartners\ApiPartnerToken;
use App\Support\CrmInbox\CrmFarmaChatUrgent;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

uses(Tests\TestCase::class);

/*
 * FarmaChat (farmasysdoc) consulta al titular por cédula y pasa urgentes nocturnos a la guardia de MediChat
 * (29/12/2026). Escribe (aliado, bitácora, caso) dentro de una transacción revertida; bot y Evolution simulados.
 */
beforeEach(function (): void {
    DB::beginTransaction();
    RateLimiter::clear('api-partners:failed:'.sha1('127.0.0.1'));
    Bus::fake([NotifyCrmHandoffJob::class]);
    config([
        'crm-inbox.takeover_url' => 'http://n8n.test/webhook/handoff/takeover',
        'crm-inbox.takeover_key' => 'local-key',
        'crm-inbox.evolution.url' => 'https://evolution.test',
        'crm-inbox.evolution.key' => 'clave-de-prueba',
        'crm-inbox.evolution.instances' => 'sol,sol2',
        'crm-inbox.evolution.medicamentos_instance' => 'sol2',
        'crm-inbox.patient_chat.line' => 'sol2',
        'farmachat-test' => ['state' => 'open', 'takeovers' => []],
    ]);
    Http::fake(function (ClientRequest $request) {
        if (str_starts_with($request->url(), 'http://n8n.test/')) {
            config(['farmachat-test.takeovers' => [...config('farmachat-test.takeovers'), $request->data()]]);

            return Http::response(['ok' => true]);
        }

        if (preg_match('#/instance/connectionState/([a-z0-9_-]+)#', $request->url(), $match) === 1) {
            return Http::response(['instance' => ['instanceName' => $match[1], 'state' => config('farmachat-test.state')]]);
        }

        return Http::response([], 404);
    });
});

afterEach(function (): void {
    DB::rollBack();
});

function farmaChatToken(array $abilities): string
{
    $generated = ApiPartnerToken::generate();

    (new ApiPartner)->forceFill([
        'name' => 'QA FARMACHAT '.uniqid(),
        'token_prefix' => $generated['prefix'],
        'token_hash' => $generated['hash'],
        'token_issued_at' => now(),
        'abilities' => $abilities,
        'rate_limit_per_minute' => 120,
        'is_active' => true,
    ])->save();

    return $generated['token'];
}

/**
 * @return array{0: int, 1: array<string, mixed>|null}
 */
function farmaChatCall(string $method, string $path, string $token, ?array $body = null): array
{
    $response = app()->handle(Request::create('https://localhost'.$path, $method, server: [
        'HTTPS' => 'on',
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], content: $body !== null ? json_encode($body) : null));

    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
}

it('identifica al titular corporativo y trata como RETAIL una cédula sin registro', function (): void {
    $token = farmaChatToken(['farmachat.titular.read']);
    $document = DB::table('affiliate_corporates')->where('nro_identificacion', 'regexp', '^[1-9][0-9]{5,8}$')->orderByDesc('id')->value('nro_identificacion');

    if ($document === null) {
        $this->markTestSkipped('No hay afiliados corporativos con cédula numérica en esta base.');
    }

    [$status, $json] = farmaChatCall('GET', '/api/crm/farmachat/titular/'.$document, $token);

    expect($status)->toBe(200)
        ->and($json['data']['encontrado'])->toBeTrue()
        ->and($json['data']['clasificacion'])->toBe('CORPORATIVO')
        ->and($json['data']['titular'])->toHaveKeys(['nombre', 'tipo_etiqueta', 'empresa', 'plan', 'vigente', 'estado'])
        ->and(json_encode($json))->not->toContain('phone')->not->toContain('email');

    [$status, $json] = farmaChatCall('GET', '/api/crm/farmachat/titular/99999001', $token);

    expect($status)->toBe(200)
        ->and($json['data']['encontrado'])->toBeFalse()
        ->and($json['data']['clasificacion'])->toBe('RETAIL');

    [, $json] = farmaChatCall('GET', '/api/crm/farmachat/titular/0000000', $token);

    expect($json['data']['encontrado'])->toBeFalse()
        ->and($json['data']['paciente_telemedicina_id'])->toBeNull();
});

it('exige token válido y el permiso de cada ruta', function (): void {
    $other = farmaChatToken(['quotes.tariffs.read']);

    expect(farmaChatCall('GET', '/api/crm/farmachat/titular/12345678', $other)[0])->toBe(403)
        ->and(farmaChatCall('GET', '/api/crm/farmachat/titular/12345678', 'no-es-un-token')[0])->toBe(401)
        ->and(farmaChatCall('POST', '/api/crm/farmachat/urgente', $other, ['reference' => 'FC-1-1', 'phone' => '04145557788'])[0])->toBe(403);
});

it('el urgente abre un caso en Operaciones sin tomar, por sol2, con el bot en silencio y avisa a la guardia', function (): void {
    $token = farmaChatToken(['farmachat.urgent.create']);
    $body = ['reference' => 'FC-123-1', 'phone' => '0414-555.7788', 'name' => 'Paciente Urgente', 'document_number' => '12345678', 'summary' => 'Necesita amoxicilina', 'conversation_id' => 123];

    [$status, $json] = farmaChatCall('POST', '/api/crm/farmachat/urgente', $token, $body);
    $handoffId = $json['data']['handoff_id'];
    $envelope = CrmHandoffEnvelope::query()->where('handoff_id', $handoffId)->firstOrFail();

    expect($status)->toBe(201)
        ->and($handoffId)->toMatch('/^8\d{15}$/')
        ->and($handoffId)->toBe(CrmFarmaChatUrgent::handoffId('FC-123-1'))
        ->and($envelope->area)->toBe('operaciones')
        ->and($envelope->phone)->toBe('584145557788')
        ->and($envelope->taken_at)->toBeNull()
        ->and($envelope->payload['phone_number_id'])->toBe('sol2')
        ->and($envelope->payload['prioridad'])->toBe('urgente')
        ->and($envelope->payload['origen'])->toBe('farmachat')
        ->and($envelope->motivo)->toStartWith('URGENTE')
        ->and(config('farmachat-test.takeovers'))->toBe([['phone' => '584145557788', 'motivo' => CrmFarmaChatUrgent::MOTIVO, 'line' => 'sol2']]);

    Bus::assertDispatched(NotifyCrmHandoffJob::class, fn (NotifyCrmHandoffJob $job): bool => $job->handoffId === $handoffId);

    [$status, $json] = farmaChatCall('POST', '/api/crm/farmachat/urgente', $token, $body);

    expect($status)->toBe(200)
        ->and($json['data']['existing'])->toBeTrue()
        ->and($json['data']['handoff_id'])->toBe($handoffId)
        ->and(config('farmachat-test.takeovers'))->toHaveCount(1)
        ->and(CrmHandoffEnvelope::query()->where('phone', '584145557788')->count())->toBe(1);
});

it('no abre el urgente si la línea de MediChat está caída ni si los datos no son válidos', function (): void {
    $token = farmaChatToken(['farmachat.urgent.create']);
    config(['farmachat-test.state' => 'close']);

    [$status, $json] = farmaChatCall('POST', '/api/crm/farmachat/urgente', $token, ['reference' => 'FC-200-1', 'phone' => '04145550000']);

    expect($status)->toBe(503)
        ->and($json['error'])->toBe('line_down')
        ->and(CrmHandoffEnvelope::query()->where('phone', '584145550000')->exists())->toBeFalse()
        ->and(config('farmachat-test.takeovers'))->toBe([]);

    [$status, $json] = farmaChatCall('POST', '/api/crm/farmachat/urgente', $token, ['reference' => 'X-1', 'phone' => '1']);

    expect($status)->toBe(422)->and($json['error'])->toBe('datos_invalidos');
});
