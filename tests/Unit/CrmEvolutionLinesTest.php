<?php

declare(strict_types=1);

use App\Support\CrmInbox\CrmEvolutionLines;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(Tests\TestCase::class);

/*
 * Vincular y desvincular líneas de WhatsApp (Evolution API) de forma robusta (16/12/2026). Evolution se
 * simula con estado: instancias, sesión y ajustes. No toca la base de datos.
 */
beforeEach(function (): void {
    config([
        'crm-inbox.evolution.url' => 'https://evolution.test',
        'crm-inbox.evolution.key' => 'clave-de-prueba',
        'crm-inbox.evolution.bot_webhook_url' => 'https://n8n.test/webhook/sol',
        'crm-inbox.evolution.bot_webhook_events' => ['MESSAGES_UPSERT'],
    ]);

    // Estado simulado de Evolution.
    $this->evo = (object) [
        'instances' => [],      // nombre real => ['state' => 'open'|'close'|'connecting', 'settings' => [...]]
        'logoutWorks' => true,  // si DELETE instance/logout cierra la sesión
        'logoutStatus' => 200,
        'deleteWorks' => true,
        'qrWorks' => true,
        'calls' => [],
    ];

    $evo = $this->evo;

    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake(function (Request $request) use ($evo) {
        $path = ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/');
        $method = $request->method();
        $evo->calls[] = $method.' '.$path;
        $notFound = fn (string $name) => Http::response(['status' => 404, 'error' => 'Not Found', 'response' => ['message' => ['The "'.$name.'" instance does not exist']]], 404);
        $segments = explode('/', $path);
        $name = rawurldecode((string) end($segments));

        if ($path === 'instance/fetchInstances') {
            return Http::response(array_map(fn (string $real, array $data): array => ['name' => $real, 'connectionStatus' => $data['state']], array_keys($evo->instances), $evo->instances));
        }

        if ($path === 'instance/create' && $method === 'POST') {
            $evo->instances[$request->data()['instanceName']] = ['state' => 'close', 'settings' => []];

            return Http::response(['instance' => ['instanceName' => $request->data()['instanceName']]], 201);
        }

        if (! isset($evo->instances[$name])) {
            return $notFound($name);
        }

        return match (true) {
            str_starts_with($path, 'instance/connectionState/') => Http::response(['instance' => ['instanceName' => $name, 'state' => $evo->instances[$name]['state']]]),
            str_starts_with($path, 'instance/logout/') => (function () use ($evo, $name) {
                if ($evo->logoutStatus !== 200) {
                    return Http::response('', $evo->logoutStatus);
                }

                if ($evo->logoutWorks) {
                    $evo->instances[$name]['state'] = 'close';
                }

                return Http::response(['status' => 'SUCCESS']);
            })(),
            str_starts_with($path, 'instance/delete/') => (function () use ($evo, $name) {
                if (! $evo->deleteWorks) {
                    return Http::response('', 404);
                }

                unset($evo->instances[$name]);

                return Http::response(['status' => 'SUCCESS']);
            })(),
            str_starts_with($path, 'instance/connect/') => (function () use ($evo, $name) {
                if ($evo->instances[$name]['state'] === 'connecting' && ! $evo->qrWorks) {
                    return Http::response(['count' => 0]);
                }

                $evo->instances[$name]['state'] = 'connecting';

                return Http::response(['base64' => 'data:image/png;base64,QUJD', 'pairingCode' => 'ABCD-1234']);
            })(),
            str_starts_with($path, 'settings/find/') => Http::response($evo->instances[$name]['settings']),
            str_starts_with($path, 'settings/set/') => (function () use ($evo, $name, $request) {
                $evo->instances[$name]['settings'] = $request->data();

                return Http::response(['settings' => $request->data()]);
            })(),
            str_starts_with($path, 'webhook/') => Http::response(['enabled' => true]),
            default => Http::response(['message' => 'no simulado'], 500),
        };
    });
});

it('desvincular una línea que no existe en Evolution no es un error: no había nada que desvincular', function (): void {
    $result = CrmEvolutionLines::logout('sol2');

    expect($result['ok'])->toBeTrue()
        ->and($result['note'])->toContain('no existe en Evolution')
        ->and(collect($this->evo->calls)->filter(fn (string $call): bool => str_starts_with($call, 'DELETE')))->toBeEmpty();
});

it('una línea ya desconectada se informa como desvinculada sin tocarla', function (): void {
    $this->evo->instances['sol'] = ['state' => 'close', 'settings' => []];

    $result = CrmEvolutionLines::logout('sol');

    expect($result['ok'])->toBeTrue()
        ->and($result['note'])->toContain('ya estaba desvinculada')
        ->and(collect($this->evo->calls)->filter(fn (string $call): bool => str_starts_with($call, 'DELETE')))->toBeEmpty();
});

it('usa el nombre real aunque en Evolution tenga otras mayúsculas («Sol» y no «sol»)', function (): void {
    $this->evo->instances['Sol'] = ['state' => 'open', 'settings' => []];

    $result = CrmEvolutionLines::logout('sol');

    expect($result['ok'])->toBeTrue()
        ->and($result['recreated'])->toBeFalse()
        ->and($this->evo->calls)->toContain('DELETE instance/logout/Sol')
        ->and($this->evo->instances['Sol']['state'])->toBe('close');
});

it('si Evolution responde 404 sin detalle al cerrar sesión, recrea la línea conservando sus ajustes', function (): void {
    $this->evo->instances['sol'] = ['state' => 'open', 'settings' => ['rejectCall' => true, 'msgCall' => 'No atendemos llamadas', 'groupsIgnore' => true]];
    $this->evo->logoutStatus = 404;

    $result = CrmEvolutionLines::logout('sol');

    expect($result['ok'])->toBeTrue()
        ->and($result['recreated'])->toBeTrue()
        ->and($result['note'])->toContain('se reinició la línea')
        ->and($this->evo->calls)->toContain('DELETE instance/delete/sol', 'POST instance/create')
        ->and($this->evo->instances['sol']['state'])->toBe('close')
        ->and($this->evo->instances['sol']['settings']['rejectCall'])->toBeTrue()
        ->and($this->evo->instances['sol']['settings']['msgCall'])->toBe('No atendemos llamadas');
});

it('si nada funciona lo dice claro, con qué revisar', function (): void {
    $this->evo->instances['sol'] = ['state' => 'open', 'settings' => []];
    $this->evo->logoutStatus = 404;
    $this->evo->deleteWorks = false;

    $result = CrmEvolutionLines::logout('sol');

    expect($result['ok'])->toBeFalse()
        ->and($result['error'])->toContain('sin detalle (posible proxy', 'CRM_EVOLUTION_URL', 'DELETE')
        ->and($this->evo->instances['sol']['state'])->toBe('open');
});

it('si Evolution no responde no dice que desvinculó', function (): void {
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake(['*' => Http::response('', 502)]);

    $result = CrmEvolutionLines::logout('sol');

    expect($result['ok'])->toBeFalse()
        ->and($result['error'])->toContain('No se pudo consultar Evolution');
});

it('vincular: crea la línea si falta y, con la sesión trabada, la reinicia y entrega el QR', function (): void {
    $prepared = CrmEvolutionLines::prepare('sol3');

    expect($prepared['ok'])->toBeTrue()
        ->and($prepared['created'])->toBeTrue()
        ->and($this->evo->instances)->toHaveKey('sol3');

    // Sesión trabada en «conectando» que no entrega QR: se cierra y se vuelve a pedir.
    $this->evo->instances['sol3']['state'] = 'connecting';
    $this->evo->qrWorks = false;
    $this->evo->logoutWorks = true;

    $first = CrmEvolutionLines::qrCode('sol3');

    expect($this->evo->calls)->toContain('DELETE instance/logout/sol3')
        ->and($first['qr'])->toBe('data:image/png;base64,QUJD')
        ->and($first['pairing_code'])->toBe('ABCD-1234');
});
