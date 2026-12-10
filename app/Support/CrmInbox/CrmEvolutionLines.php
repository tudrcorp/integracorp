<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Líneas de WhatsApp del bot Sol en Evolution API (v2.3): estado, vincular por QR, desvincular,
 * reparar webhook/ajustes y mensaje de prueba. Es lo que antes se hacía por terminal.
 *
 * Solo toca instancias con el prefijo configurado («sol», «sol2», «sol3»…) que no estén protegidas:
 * el mismo Evolution atiende otros sistemas (p. ej. «farmadoc», MariamIA de farmasysdoc).
 * Nunca borra una instancia: desvincular solo cierra la sesión de WhatsApp. La clave global va en
 * el encabezado «apikey» y no se escribe en el log.
 */
final class CrmEvolutionLines
{
    public const STATE_OPEN = 'open';

    public const STATE_CONNECTING = 'connecting';

    public const STATE_CLOSED = 'close';

    public const STATE_MISSING = 'missing';

    public const STATE_UNREACHABLE = 'unreachable';

    public const STATE_UNAUTHORIZED = 'unauthorized';

    public const NAME_PATTERN = '/^[a-z0-9][a-z0-9_-]{1,39}$/';

    private const SNAPSHOT_CACHE_KEY = 'crm-evolution-lines:snapshot';

    private const SNAPSHOT_SECONDS = 8;

    public static function isConfigured(): bool
    {
        return self::baseUrl() !== '' && self::key() !== '';
    }

    public static function baseUrl(): string
    {
        return rtrim(trim((string) config('crm-inbox.evolution.url', '')), '/');
    }

    public static function botWebhookUrl(): string
    {
        return trim((string) config('crm-inbox.evolution.bot_webhook_url', ''));
    }

    /**
     * @return list<string>
     */
    public static function botWebhookEvents(): array
    {
        $events = config('crm-inbox.evolution.bot_webhook_events', []);

        return is_array($events) ? array_values(array_map('strval', $events)) : [];
    }

    /**
     * Líneas que el bot conoce (EVOLUTION_INSTANCES del bot), en orden: la primera es la principal.
     *
     * @return list<string>
     */
    public static function botInstances(): array
    {
        return self::csv(config('crm-inbox.evolution.instances', ''));
    }

    public static function medicamentosInstance(): string
    {
        return mb_strtolower(trim((string) config('crm-inbox.evolution.medicamentos_instance', '')));
    }

    /**
     * Si el nombre es una línea de Sol que esta página puede tocar.
     */
    public static function isManageable(string $name): bool
    {
        $name = mb_strtolower(trim($name));
        $prefix = mb_strtolower(trim((string) config('crm-inbox.evolution.manageable_prefix', 'sol')));

        return preg_match(self::NAME_PATTERN, $name) === 1
            && $prefix !== ''
            && str_starts_with($name, $prefix)
            && ! in_array($name, self::csv(config('crm-inbox.evolution.protected_instances', '')), true);
    }

    /**
     * Para qué sirve la línea, en palabras del negocio.
     */
    public static function roleLabel(string $name): string
    {
        $bot = self::botInstances();

        return match (true) {
            ($bot[0] ?? null) === $name => 'Línea principal del bot Sol',
            self::medicamentosInstance() === $name => 'Línea de medicamentos del bot Sol',
            in_array($name, $bot, true) => 'Línea adicional del bot Sol',
            default => 'Línea nueva: el bot todavía no la atiende',
        };
    }

    /**
     * Estado de todas las líneas de Sol (las del bot y las que existan en Evolution con el prefijo),
     * con su diagnóstico. Se guarda unos segundos para no consultar Evolution en cada render.
     *
     * @return array{ok: bool, error: string|null, lines: list<array<string, mixed>>}
     */
    public static function snapshot(bool $fresh = false): array
    {
        if ($fresh) {
            self::forget();
        }

        try {
            return Cache::remember(self::SNAPSHOT_CACHE_KEY, self::SNAPSHOT_SECONDS, static fn (): array => self::buildSnapshot());
        } catch (Throwable) {
            return self::buildSnapshot();
        }
    }

    public static function forget(): void
    {
        try {
            Cache::forget(self::SNAPSHOT_CACHE_KEY);
        } catch (Throwable) {
        }
    }

    /**
     * @return array{state: string, detail: string}
     */
    public static function connectionState(string $name): array
    {
        if (! self::isConfigured()) {
            return ['state' => self::STATE_UNREACHABLE, 'detail' => 'Falta CRM_EVOLUTION_API_KEY en el .env de IntegraCorp.'];
        }

        $result = self::request('get', 'instance/connectionState/'.rawurlencode($name), [], 8);

        if ($result['status'] === 0) {
            return ['state' => self::STATE_UNREACHABLE, 'detail' => 'Evolution API no responde.'];
        }

        if (in_array($result['status'], [401, 403], true)) {
            return ['state' => self::STATE_UNAUTHORIZED, 'detail' => 'La clave de Evolution no coincide.'];
        }

        if ($result['status'] === 404) {
            return ['state' => self::STATE_MISSING, 'detail' => 'La línea «'.$name.'» todavía no existe en Evolution.'];
        }

        $state = mb_strtolower((string) ($result['body']['instance']['state'] ?? $result['body']['state'] ?? ''));

        return match ($state) {
            self::STATE_OPEN => ['state' => self::STATE_OPEN, 'detail' => 'Vinculada y recibiendo mensajes.'],
            self::STATE_CONNECTING => ['state' => self::STATE_CONNECTING, 'detail' => 'Esperando que escaneen el código QR.'],
            self::STATE_CLOSED => ['state' => self::STATE_CLOSED, 'detail' => 'Sin teléfono vinculado.'],
            default => ['state' => self::STATE_UNREACHABLE, 'detail' => 'Evolution respondió sin estado (código '.$result['status'].').'],
        };
    }

    /**
     * Deja la línea lista para vincular: la crea si no existe y le aplica webhook y ajustes del bot.
     *
     * @return array{ok: bool, error: string|null, created: bool}
     */
    public static function prepare(string $name): array
    {
        $state = self::connectionState($name);
        $created = false;

        if (in_array($state['state'], [self::STATE_UNREACHABLE, self::STATE_UNAUTHORIZED], true)) {
            return ['ok' => false, 'error' => $state['detail'], 'created' => false];
        }

        if ($state['state'] === self::STATE_MISSING) {
            $result = self::request('post', 'instance/create', [
                'instanceName' => $name,
                'integration' => 'WHATSAPP-BAILEYS',
                'qrcode' => true,
                'groupsIgnore' => true,
                'rejectCall' => false,
                'readMessages' => false,
                'readStatus' => false,
                'alwaysOnline' => false,
                'syncFullHistory' => false,
                'webhook' => self::webhookPayload(),
            ], 30);

            if (! $result['ok']) {
                return ['ok' => false, 'error' => 'No se pudo crear la línea: '.$result['error'], 'created' => false];
            }

            $created = true;
        }

        $repair = self::repair($name);

        return ['ok' => $repair['ok'], 'error' => $repair['error'], 'created' => $created];
    }

    /**
     * Apunta el webhook al bot y deja «ignorar grupos» encendido. Respeta los demás ajustes que ya
     * tenga la línea (rechazo de llamadas, mensaje de llamada, etc.).
     *
     * @return array{ok: bool, error: string|null}
     */
    public static function repair(string $name): array
    {
        $webhook = self::request('post', 'webhook/set/'.rawurlencode($name), ['webhook' => self::webhookPayload()], 15);

        if (! $webhook['ok']) {
            return ['ok' => false, 'error' => 'No se pudo configurar el webhook: '.$webhook['error']];
        }

        $current = self::request('get', 'settings/find/'.rawurlencode($name), [], 8);
        $settings = $current['ok'] ? $current['body'] : [];

        $result = self::request('post', 'settings/set/'.rawurlencode($name), [
            'rejectCall' => (bool) ($settings['rejectCall'] ?? false),
            'msgCall' => (string) ($settings['msgCall'] ?? ''),
            'groupsIgnore' => true,
            'alwaysOnline' => (bool) ($settings['alwaysOnline'] ?? false),
            'readMessages' => (bool) ($settings['readMessages'] ?? false),
            'readStatus' => (bool) ($settings['readStatus'] ?? false),
            'syncFullHistory' => (bool) ($settings['syncFullHistory'] ?? false),
        ], 15);

        self::forget();

        return ['ok' => $result['ok'], 'error' => $result['ok'] ? null : 'No se pudieron guardar los ajustes: '.$result['error']];
    }

    /**
     * Código QR (PNG en data URI) y código de emparejamiento. Null si ya está vinculada o no se pudo generar.
     *
     * @return array{qr: string|null, pairing_code: string|null, error: string|null}
     */
    public static function qrCode(string $name): array
    {
        $result = self::request('get', 'instance/connect/'.rawurlencode($name), [], 30);

        if (! $result['ok']) {
            return ['qr' => null, 'pairing_code' => null, 'error' => 'No se pudo generar el código QR: '.$result['error']];
        }

        $qr = (string) ($result['body']['base64'] ?? '');

        if ($qr !== '' && ! str_starts_with($qr, 'data:image/')) {
            $qr = 'data:image/png;base64,'.$qr;
        }

        $pairing = $result['body']['pairingCode'] ?? null;

        return [
            'qr' => str_starts_with($qr, 'data:image/png;base64,') ? $qr : null,
            'pairing_code' => is_string($pairing) && $pairing !== '' ? $pairing : null,
            'error' => null,
        ];
    }

    /**
     * Cierra la sesión de WhatsApp de la línea. La instancia, su webhook y sus ajustes se conservan.
     *
     * @return array{ok: bool, error: string|null}
     */
    public static function logout(string $name): array
    {
        $result = self::request('delete', 'instance/logout/'.rawurlencode($name), [], 20);

        self::forget();

        if ($result['ok']) {
            return ['ok' => true, 'error' => null];
        }

        return self::connectionState($name)['state'] === self::STATE_CLOSED
            ? ['ok' => true, 'error' => null]
            : ['ok' => false, 'error' => 'No se pudo desvincular: '.$result['error']];
    }

    /**
     * @return array{ok: bool, error: string|null}
     */
    public static function sendTest(string $name, string $phone, string $text): array
    {
        $number = self::normalizePhone($phone);

        if ($number === null) {
            return ['ok' => false, 'error' => 'Escribe un teléfono válido, por ejemplo 04121234567 o 584121234567.'];
        }

        $result = self::request('post', 'message/sendText/'.rawurlencode($name), [
            'number' => $number,
            'text' => mb_substr($text, 0, 1000),
            'linkPreview' => false,
        ], 20);

        return ['ok' => $result['ok'], 'error' => $result['ok'] ? null : $result['error']];
    }

    /**
     * 0412-123.45.67 → 584121234567. Acepta números internacionales de 10 a 15 dígitos.
     */
    public static function normalizePhone(string $phone): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = '58'.substr($digits, 1);
        }

        return strlen($digits) >= 10 && strlen($digits) <= 15 ? $digits : null;
    }

    /**
     * @return array{ok: bool, error: string|null, lines: list<array<string, mixed>>}
     */
    private static function buildSnapshot(): array
    {
        if (! self::isConfigured()) {
            return ['ok' => false, 'error' => 'Falta CRM_EVOLUTION_API_KEY en el .env de IntegraCorp.', 'lines' => []];
        }

        $fetched = self::request('get', 'instance/fetchInstances', [], 10);

        if (! $fetched['ok']) {
            $error = match (true) {
                $fetched['status'] === 0 => 'Evolution API no responde en '.self::baseUrl().'.',
                in_array($fetched['status'], [401, 403], true) => 'La clave de Evolution (CRM_EVOLUTION_API_KEY) no coincide.',
                default => (string) $fetched['error'],
            };

            return ['ok' => false, 'error' => $error, 'lines' => []];
        }

        /** @var array<string, array<string, mixed>> $instances */
        $instances = [];

        foreach ($fetched['body'] as $row) {
            $name = is_array($row) ? mb_strtolower(trim((string) ($row['name'] ?? $row['instance']['instanceName'] ?? ''))) : '';

            if ($name !== '' && self::isManageable($name)) {
                $instances[$name] = $row;
            }
        }

        $names = array_values(array_unique([
            ...array_filter(self::botInstances(), static fn (string $name): bool => self::isManageable($name)),
            ...array_keys($instances),
        ]));

        return [
            'ok' => true,
            'error' => null,
            'lines' => array_map(static fn (string $name): array => self::describe($name, $instances[$name] ?? null), $names),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $row
     * @return array<string, mixed>
     */
    private static function describe(string $name, ?array $row): array
    {
        $exists = $row !== null;
        $state = $exists ? mb_strtolower((string) ($row['connectionStatus'] ?? $row['instance']['status'] ?? '')) : self::STATE_MISSING;
        $state = in_array($state, [self::STATE_OPEN, self::STATE_CONNECTING, self::STATE_CLOSED, self::STATE_MISSING], true) ? $state : self::STATE_CLOSED;
        $owner = (string) ($row['ownerJid'] ?? $row['instance']['owner'] ?? '');
        $phone = $state === self::STATE_OPEN && $owner !== '' ? (string) preg_replace('/\D+/', '', explode('@', explode(':', $owner)[0])[0]) : null;

        $webhook = $exists ? self::request('get', 'webhook/find/'.rawurlencode($name), [], 6) : null;
        $settings = $exists ? self::request('get', 'settings/find/'.rawurlencode($name), [], 6) : null;
        $hook = is_array($webhook['body'] ?? null) ? $webhook['body'] : [];
        $set = is_array($settings['body'] ?? null) ? $settings['body'] : [];
        $events = is_array($hook['events'] ?? null) ? array_map('strval', $hook['events']) : [];
        $knownByBot = in_array($name, self::botInstances(), true);

        $checks = [
            'exists' => ['label' => 'Existe en Evolution', 'ok' => $exists, 'fix' => 'Pulsa «Vincular número»: la crea y muestra el QR.'],
            'connected' => ['label' => 'Teléfono vinculado', 'ok' => $state === self::STATE_OPEN, 'fix' => 'Pulsa «Vincular número» y escanea el QR.'],
            'webhook' => [
                'label' => 'Webhook apunta al bot Sol',
                'ok' => $exists && ($hook['url'] ?? null) === self::botWebhookUrl() && filter_var($hook['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'fix' => 'Pulsa «Reparar configuración».',
            ],
            'events' => [
                'label' => 'Recibe mensajes y entregado/leído',
                'ok' => $exists && array_diff(self::botWebhookEvents(), $events) === [],
                'fix' => 'Pulsa «Reparar configuración».',
            ],
            'groups' => [
                'label' => 'Ignora los grupos',
                'ok' => $exists && filter_var($set['groupsIgnore'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'fix' => 'Pulsa «Reparar configuración».',
            ],
            'bot' => [
                'label' => 'El bot atiende esta línea',
                'ok' => $knownByBot,
                'fix' => 'Agrega la línea a EVOLUTION_INSTANCES del bot y reinícialo (ver «Línea nueva»).',
            ],
        ];

        return [
            'name' => $name,
            'role' => self::roleLabel($name),
            'exists' => $exists,
            'state' => $state,
            'phone' => $phone,
            'profile_name' => $state === self::STATE_OPEN && is_string($row['profileName'] ?? null) ? $row['profileName'] : null,
            'known_by_bot' => $knownByBot,
            'webhook_url' => $hook['url'] ?? null,
            'events' => $events,
            'reject_call' => filter_var($set['rejectCall'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'checks' => $checks,
            'healthy' => array_filter($checks, static fn (array $check): bool => ! $check['ok']) === [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function webhookPayload(): array
    {
        return [
            'enabled' => true,
            'url' => self::botWebhookUrl(),
            'byEvents' => false,
            'base64' => false,
            'events' => self::botWebhookEvents(),
        ];
    }

    private static function key(): string
    {
        return trim((string) config('crm-inbox.evolution.key', ''));
    }

    /**
     * @return list<string>
     */
    private static function csv(mixed $value): array
    {
        $items = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_unique(array_filter(array_map(static fn (mixed $item): string => mb_strtolower(trim((string) $item)), $items))));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{ok: bool, status: int, body: array<int|string, mixed>, error: string|null}
     */
    private static function request(string $method, string $path, array $body, int $timeout): array
    {
        if (! self::isConfigured()) {
            return ['ok' => false, 'status' => 0, 'body' => [], 'error' => 'Evolution API no está configurada en IntegraCorp.'];
        }

        try {
            $pending = Http::withHeaders(['apikey' => self::key()])->acceptJson()->connectTimeout(4)->timeout($timeout);
            $url = self::baseUrl().'/'.$path;

            /** @var Response $response */
            $response = match ($method) {
                'get' => $pending->get($url),
                'delete' => $pending->delete($url),
                default => $pending->asJson()->post($url, $body),
            };
        } catch (Throwable $exception) {
            Log::warning('Números WhatsApp: error de conexión con Evolution', ['path' => mb_substr($path, 0, 120), 'error' => $exception->getMessage()]);

            return ['ok' => false, 'status' => 0, 'body' => [], 'error' => 'No se pudo conectar con Evolution API.'];
        }

        $json = $response->json();
        $json = is_array($json) ? $json : [];

        if ($response->successful()) {
            return ['ok' => true, 'status' => $response->status(), 'body' => $json, 'error' => null];
        }

        $error = self::errorText($json) ?? 'Evolution respondió con el código '.$response->status().'.';

        if ($response->status() !== 404) {
            Log::warning('Números WhatsApp: Evolution respondió con error', ['path' => mb_substr($path, 0, 120), 'status' => $response->status(), 'error' => mb_substr($error, 0, 300)]);
        }

        return ['ok' => false, 'status' => $response->status(), 'body' => $json, 'error' => mb_substr($error, 0, 255)];
    }

    /**
     * @param  array<int|string, mixed>  $json
     */
    private static function errorText(array $json): ?string
    {
        $message = $json['response']['message'] ?? $json['message'] ?? $json['error'] ?? null;

        if (is_array($message)) {
            $first = $message[0] ?? null;

            if (is_array($first) && array_key_exists('exists', $first) && ! filter_var($first['exists'], FILTER_VALIDATE_BOOLEAN)) {
                return 'El número '.($first['number'] ?? '').' no tiene WhatsApp.';
            }

            $parts = array_map(static fn (mixed $part): string => is_string($part) ? $part : (string) json_encode($part), $message);

            return trim(implode(' · ', $parts)) ?: null;
        }

        return is_string($message) && trim($message) !== '' ? trim($message) : null;
    }
}
