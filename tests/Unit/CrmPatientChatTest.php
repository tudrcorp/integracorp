<?php

declare(strict_types=1);

use App\Models\CrmHandoffEnvelope;
use App\Models\TelemedicinePatient;
use App\Models\User;
use App\Support\CrmInbox\CrmHandoffDuplicate;
use App\Support\CrmInbox\CrmPatientChat;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(Tests\TestCase::class);

/*
 * «Chatear» desde la ficha del paciente (27/12/2026): el analista de Operaciones abre la conversación por
 * WhatsApp en Atención WhatsApp. Escribe: todo dentro de una transacción revertida, con el bot y Evolution simulados.
 */
beforeEach(function (): void {
    DB::beginTransaction();
    config([
        'crm-inbox.takeover_url' => 'http://n8n.test/webhook/handoff/takeover',
        'crm-inbox.takeover_key' => 'local-key',
        'crm-inbox.evolution.url' => 'https://evolution.test',
        'crm-inbox.evolution.key' => 'clave-de-prueba',
        'crm-inbox.evolution.instances' => 'sol,sol2',
        'crm-inbox.evolution.medicamentos_instance' => 'sol2',
        'crm-inbox.patient_chat.line' => 'sol2',
        'crm-inbox.max_active_per_analyst' => 0,
        'chat-test' => ['states' => ['sol' => 'open', 'sol2' => 'open'], 'bot_ok' => true, 'takeovers' => []],
    ]);
    Http::fake(function (Request $request) {
        if (str_starts_with($request->url(), 'http://n8n.test/')) {
            config(['chat-test.takeovers' => [...config('chat-test.takeovers'), $request->data()]]);

            return config('chat-test.bot_ok') ? Http::response(['ok' => true]) : Http::response(['ok' => false], 500);
        }

        if (preg_match('#/instance/connectionState/([a-z0-9_-]+)#', $request->url(), $match) === 1) {
            return Http::response(['instance' => ['instanceName' => $match[1], 'state' => config('chat-test.states.'.$match[1], 'close')]]);
        }

        return Http::response([], 404);
    });
    $this->analyst = User::query()->where('status', 'ACTIVO')->orderBy('id')->firstOrFail();
    $this->patient = TelemedicinePatient::query()->create([
        'full_name' => 'Paciente Chat Prueba',
        'nro_identificacion' => 'V-PRUEBA-'.random_int(100000, 999999),
        'phone' => '0414-555.12.34',
        'phone_contact' => '+58 412 555 9876',
        'age' => '40',
        'sex' => 'F',
    ]);
});

afterEach(function (): void {
    DB::rollBack();
});

function chatCase(string $phone, array $attributes = []): CrmHandoffEnvelope
{
    return CrmHandoffEnvelope::query()->create([
        'handoff_id' => (string) random_int(700000000, 799999999),
        'phone' => $phone,
        'area' => 'operaciones',
        'motivo' => 'Prueba',
        'payload' => [],
        'accepted_at' => now()->subHour(),
        ...$attributes,
    ]);
}

it('lee los teléfonos de la ficha en formato internacional y sin repetir', function (): void {
    expect(CrmPatientChat::phonesFor($this->patient))->toBe(['584145551234', '584125559876']);

    $this->patient->phone_contact = '04145551234';
    expect(CrmPatientChat::phonesFor($this->patient))->toBe(['584145551234']);

    $this->patient->phone = 'sin número';
    $this->patient->phone_contact = null;
    expect(CrmPatientChat::phonesFor($this->patient))->toBe([]);
});

it('abre el caso en Operaciones tomado por el analista, silencia al bot con la línea elegida y queda en la bitácora', function (): void {
    $result = CrmPatientChat::start($this->patient, $this->analyst, '0414-555-1234');

    expect($result['ok'])->toBeTrue()
        ->and($result['existing'])->toBeFalse()
        ->and($result['visible'])->toBeTrue()
        ->and($result['handoff_id'])->toMatch('/^9\d{15}$/');

    $envelope = CrmHandoffEnvelope::query()->where('handoff_id', $result['handoff_id'])->firstOrFail();

    expect($envelope->phone)->toBe('584145551234')
        ->and($envelope->area)->toBe('operaciones')
        ->and((int) $envelope->taken_by)->toBe((int) $this->analyst->getKey())
        ->and($envelope->taken_at)->not->toBeNull()
        ->and($envelope->released_at)->toBeNull()
        ->and($envelope->payload['phone_number_id'])->toBe('sol2')
        ->and($envelope->payload['origen'])->toBe('ficha_paciente')
        ->and($envelope->payload['name'])->toBe('Paciente Chat Prueba')
        ->and($envelope->payload['paciente']['id'])->toBe((int) $this->patient->getKey())
        ->and(config('chat-test.takeovers'))->toBe([[
            'phone' => '584145551234',
            'motivo' => CrmPatientChat::MOTIVO,
            'line' => 'sol2',
        ]]);

    $events = DB::table('crm_audit_events')->where('handoff_id', $result['handoff_id'])->pluck('event')->all();

    expect($events)->toContain('llegada')->toContain('tomado');
});

it('si el paciente ya tiene un caso abierto lleva a ese caso sin abrir otro ni tocar al bot', function (): void {
    $open = chatCase('584125559876', ['taken_at' => now(), 'taken_by' => $this->analyst->getKey()]);
    chatCase('584145551234', ['closed_at' => now()->subMinutes(5)]);

    expect(CrmPatientChat::openCaseFor($this->patient)?->is($open))->toBeTrue();

    $result = CrmPatientChat::start($this->patient, $this->analyst, '04125559876');

    expect($result['ok'])->toBeTrue()
        ->and($result['existing'])->toBeTrue()
        ->and($result['handoff_id'])->toBe((string) $open->handoff_id)
        ->and($result['taken_by'])->toBe($this->analyst->name)
        ->and(config('chat-test.takeovers'))->toBe([])
        ->and(CrmHandoffEnvelope::query()->where('phone', '584125559876')->count())->toBe(1);
});

it('un caso abierto en otra área se informa pero no se ve desde la bandeja de Operaciones', function (): void {
    $open = chatCase('584145551234', ['area' => 'comercial']);

    $result = CrmPatientChat::existing($open);

    expect($result['visible'])->toBeFalse()
        ->and(CrmPatientChat::visibleInOperations(chatCase('584140000001', ['area' => 'emergencias'])))->toBeTrue()
        ->and(CrmPatientChat::visibleInOperations(chatCase('584140000002', ['area' => 'general'])))->toBeTrue();
});

it('no abre nada si el número no es válido o la línea de pacientes no es del bot', function (string $phone, string $line, string $reason): void {
    config(['crm-inbox.patient_chat.line' => $line]);
    $before = CrmHandoffEnvelope::query()->count();

    $result = CrmPatientChat::start($this->patient, $this->analyst, $phone);

    expect($result['ok'])->toBeFalse()
        ->and($result['reason'])->toBe($reason)
        ->and($result['message'])->not->toBe('')
        ->and(CrmHandoffEnvelope::query()->count())->toBe($before)
        ->and(config('chat-test.takeovers'))->toBe([]);
})->with([
    'número corto' => ['12345', 'sol2', 'phone'],
    'línea ajena al bot' => ['04145551234', 'vigia', 'line'],
    'línea sin configurar' => ['04145551234', '', 'line'],
]);

it('no abre el chat si la línea está desconectada ni si el bot no confirma', function (): void {
    config(['chat-test.states.sol2' => 'close']);
    $before = CrmHandoffEnvelope::query()->count();

    $down = CrmPatientChat::start($this->patient, $this->analyst, '04145551234');

    expect($down['ok'])->toBeFalse()
        ->and($down['reason'])->toBe('line_down')
        ->and($down['message'])->toContain('sol2')
        ->and(config('chat-test.takeovers'))->toBe([]);

    config(['chat-test.states.sol2' => 'open', 'chat-test.bot_ok' => false]);

    $rejected = CrmPatientChat::start($this->patient, $this->analyst, '04145551234');

    expect($rejected['ok'])->toBeFalse()
        ->and($rejected['reason'])->toBe('rejected')
        ->and(CrmHandoffEnvelope::query()->count())->toBe($before);
});

it('respeta el tope de casos en atención del analista', function (): void {
    chatCase('584140000003', ['taken_at' => now(), 'taken_by' => $this->analyst->getKey()]);
    config(['crm-inbox.max_active_per_analyst' => App\Support\CrmInbox\CrmHandoffTakeover::activeCount((int) $this->analyst->getKey())]);

    $result = CrmPatientChat::start($this->patient, $this->analyst, '04145551234');

    expect($result['ok'])->toBeFalse()
        ->and($result['reason'])->toBe('cap')
        ->and(config('chat-test.takeovers'))->toBe([]);
});

it('siempre le escribe por la línea de pacientes (sol2), aunque otra línea esté conectada', function (): void {
    config(['chat-test.states.sol2' => 'close', 'chat-test.states.sol' => 'open']);

    expect(CrmPatientChat::line())->toBe('sol2');

    $down = CrmPatientChat::start($this->patient, $this->analyst, '04145551234');

    expect($down['ok'])->toBeFalse()
        ->and($down['reason'])->toBe('line_down')
        ->and(config('chat-test.takeovers'))->toBe([]);

    config(['crm-inbox.patient_chat.line' => ' SOL2 ']);
    expect(CrmPatientChat::line())->toBe('sol2');
});

it('lo que responde el paciente va al caso abierto aunque el bot mande el número de una derivación vieja', function (): void {
    $old = chatCase('584145551234', ['handoff_id' => '812345678', 'closed_at' => now()->subDay()]);

    expect(CrmHandoffDuplicate::forIncoming('812345678', '584145551234')?->is($old))->toBeTrue();

    $new = chatCase('584145551234', ['taken_at' => now(), 'taken_by' => $this->analyst->getKey()]);

    expect(CrmHandoffDuplicate::forIncoming('812345678', '584145551234')?->is($new))->toBeTrue()
        ->and(CrmHandoffDuplicate::forIncoming((string) $new->handoff_id, '584145551234')?->is($new))->toBeTrue()
        ->and(CrmHandoffDuplicate::forIncoming(null, '584145551234')?->is($new))->toBeTrue()
        ->and(CrmHandoffDuplicate::forIncoming('', '584149999999'))->toBeNull();
});

it('la ficha del paciente de Operaciones ofrece «Chatear» solo a quien entra a Atención WhatsApp', function (): void {
    $page = file_get_contents(app_path('Filament/Operations/Resources/TelemedicinePatients/Pages/ViewTelemedicinePatient.php'));
    $action = file_get_contents(app_path('Filament/Operations/Resources/TelemedicinePatients/Actions/ChatWithPatientAction.php'));

    expect($page)->toContain('ChatWithPatientAction::make()')
        ->and($action)->toContain("->visible(fn (): bool => AtencionWhatsapp::canAccess())")
        ->and($action)->toContain('use App\Filament\Operations\Pages\AtencionWhatsapp;')
        ->and($action)->toContain("AtencionWhatsapp::getUrl(['caso' => \$result['handoff_id']], panel: 'operations')");
});
