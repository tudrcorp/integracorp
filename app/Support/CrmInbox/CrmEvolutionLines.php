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

    /** Veces que se verifica el estado tras desvincular (con pausa entre una y otra). */
    private const VERIFY_ATTEMPTS = 4;

    private const VERIFY_PAUSE_MICROSECONDS = 700_000;

    /**
     * Nombre real de cada instancia en Evolution (distingue mayúsculas), por su nombre en minúsculas.
     * Se llena una vez por petición, solo cuando Evolution responde 404 con el nombre en minúsculas.
     *
     * @var array<string, string>|null
     */
    private static ?array $realNames = null;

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
        // Igual que el bot: las líneas de medicamentos se atienden aunque no estén en la lista general.
        return self::csv([...self::csv(config('crm-inbox.evolution.instances', '')), ...self::medicamentosInstances()]);
    }

    /**
     * Líneas de Coordinación de Medicamentos (varios números con el mismo guion).
     *
     * @return list<string>
     */
    public static function medicamentosInstances(): array
    {
        return self::csv(config('crm-inbox.evolution.medicamentos_instance', ''));
    }

    /** La primera línea de medicamentos (compatibilidad con lo que esperaba una sola). */
    public static function medicamentosInstance(): string
    {
        return self::medicamentosInstances()[0] ?? '';
    }

    /**
     * Etiqueta corta de la línea por la que escribió el cliente, para la bandeja. Null para la línea
     * principal o un valor desconocido (no hace falta distinguirla).
     */
    public static function caseLineLabel(mixed $instance): ?string
    {
        $name = mb_strtolower(trim(is_scalar($instance) ? (string) $instance : ''));
        $medicamentos = self::medicamentosInstances();

        if ($name === '' || ! in_array($name, self::botInstances(), true) || $name === (self::botInstances()[0] ?? null)) {
            return null;
        }

        if (in_array($name, $medicamentos, true)) {
            return count($medicamentos) > 1 ? 'Medicamentos · línea '.(array_search($name, $medicamentos, true) + 1) : 'Línea de medicamentos';
        }

        return 'Línea '.$name;
    }

    public static function webhookSecret(): string
    {
        return trim((string) config('crm-inbox.evolution.webhook_secret', ''));
    }

    /**
     * Líneas que el bot dice atender (las lee de su propia configuración al responder sus métricas).
     * Null si el bot no responde o es una versión que todavía no las informa.
     *
     * @return array{atendidas: list<string>, medicamentos: list<string>}|null
     */
    public static function botReportedLines(): ?array
    {
        $read = static function (): ?array {
            $metrics = CrmBotMetrics::fetch(now()->subMinutes(5));

            return is_array($metrics['lineas'] ?? null) ? $metrics['lineas'] : null;
        };

        try {
            $cached = Cache::remember('crm-evolution-lines:bot-report', 60, static fn (): array => ['value' => $read()]);

            return $cached['value'] ?? null;
        } catch (Throwable) {
            return $read();
        }
    }

    /**
     * Diferencias entre lo que IntegraCorp tiene configurado y lo que el bot cargó. Vacío = todo cuadra
     * (o el bot no informa sus líneas).
     *
     * @return list<string>
     */
    public static function configurationDrift(): array
    {
        $report = self::botReportedLines();

        if ($report === null) {
            return [];
        }

        $drift = [];
        $missingInBot = array_diff(self::botInstances(), $report['atendidas']);
        $missingHere = array_diff(array_filter($report['atendidas'], static fn (string $name): bool => self::isManageable($name)), self::botInstances());
        $medBot = $report['medicamentos'];
        $medHere = self::medicamentosInstances();

        if ($missingInBot !== []) {
            $drift[] = 'El bot no atiende '.implode(', ', $missingInBot).': agrégalas a su EVOLUTION_INSTANCE_MEDICAMENTOS o EVOLUTION_INSTANCES y reinícialo.';
        }

        if ($missingHere !== []) {
            $drift[] = 'El bot atiende '.implode(', ', $missingHere).' y aquí no están: agrégalas a CRM_EVOLUTION_INSTANCES o CRM_EVOLUTION_INSTANCE_MEDICAMENTOS.';
        }

        sort($medBot);
        sort($medHere);

        if ($medBot !== $medHere) {
            $drift[] = 'Las líneas de medicamentos no coinciden: el bot tiene «'.(implode(',', $medBot) ?: 'ninguna').'» y aquí «'.(implode(',', $medHere) ?: 'ninguna').'».';
        }

        return $drift;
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
            in_array($name, self::medicamentosInstances(), true) => count(self::medicamentosInstances()) > 1
                ? 'Línea de medicamentos '.(array_search($name, self::medicamentosInstances(), true) + 1).' del bot Sol'
                : 'Línea de medicamentos del bot Sol',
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
            Cache::forget('crm-evolution-lines:bot-report');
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

        $result = self::instanceRequest('get', 'instance/connectionState/', $name, [], 8, logNotFound: false);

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
        if (self::webhookSecret() === '') {
            return ['ok' => false, 'error' => self::missingSecretMessage(), 'created' => false];
        }

        $name = self::realName($name) ?? $name;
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
        // Sin el secreto, «reparar» dejaría la línea sin responder: el bot rechaza el webhook sin él.
        if (self::webhookSecret() === '') {
            return ['ok' => false, 'error' => self::missingSecretMessage()];
        }

        $webhook = self::instanceRequest('post', 'webhook/set/', $name, ['webhook' => self::webhookPayload()], 15);

        if (! $webhook['ok']) {
            return ['ok' => false, 'error' => 'No se pudo configurar el webhook: '.$webhook['error']];
        }

        $current = self::instanceRequest('get', 'settings/find/', $name, [], 8);
        $settings = $current['ok'] ? $current['body'] : [];

        $result = self::instanceRequest('post', 'settings/set/', $name, [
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
    public static function qrCode(string $name, bool $retried = false): array
    {
        $result = self::instanceRequest('get', 'instance/connect/', $name, [], 30);

        // Sesión trabada («conectando» sin QR): se cierra una vez y se vuelve a pedir el código.
        if (! $retried && ($result['ok'] ? ! is_string($result['body']['base64'] ?? null) || $result['body']['base64'] === '' : true)
            && self::connectionState($name)['state'] === self::STATE_CONNECTING) {
            self::instanceRequest('delete', 'instance/logout/', $name, [], 20);

            return self::qrCode($name, retried: true);
        }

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
     * Robusto: si la línea no existe o ya estaba desconectada no hay nada que hacer (éxito). Si no,
     * cierra la sesión y verifica que quedó cerrada. Si Evolution no la cierra (proxy que bloquea la
     * ruta, versión distinta, sesión trabada), plan B: guarda los ajustes, elimina la instancia y la
     * vuelve a crear con webhook y ajustes, y verifica de nuevo.
     *
     * @return array{ok: bool, error: string|null, note: string|null, recreated: bool}
     */
    public static function logout(string $name): array
    {
        try {
            if (! self::isConfigured()) {
                return ['ok' => false, 'error' => 'Evolution API no está configurada en IntegraCorp.', 'note' => null, 'recreated' => false];
            }

            $real = self::realName($name, fresh: true);

            if ($real === null && self::$realNames === null) {
                return ['ok' => false, 'error' => 'No se pudo consultar Evolution API ('.self::baseUrl().'). Intenta de nuevo en unos segundos.', 'note' => null, 'recreated' => false];
            }

            if ($real === null) {
                return ['ok' => true, 'error' => null, 'note' => 'La línea «'.$name.'» no existe en Evolution: no había ningún teléfono que desvincular.', 'recreated' => false];
            }

            $state = self::connectionState($real)['state'];

            if (in_array($state, [self::STATE_CLOSED, self::STATE_MISSING], true)) {
                return ['ok' => true, 'error' => null, 'note' => 'La línea ya estaba desvinculada.', 'recreated' => false];
            }

            $result = self::instanceRequest('delete', 'instance/logout/', $real, [], 20);

            if (self::waitUntilUnlinked($real)) {
                return ['ok' => true, 'error' => null, 'note' => null, 'recreated' => false];
            }

            Log::warning('Números WhatsApp: el cierre de sesión no surtió efecto; se recrea la línea', [
                'line' => $real,
                'logout_status' => $result['status'],
                'logout_error' => $result['error'],
            ]);

            $recreated = self::recreate($real);

            if ($recreated['ok'] && self::waitUntilUnlinked($real)) {
                return ['ok' => true, 'error' => null, 'note' => 'Evolution no cerró la sesión por la vía normal: se reinició la línea conservando su webhook y sus ajustes.', 'recreated' => true];
            }

            return [
                'ok' => false,
                'error' => 'No se pudo desvincular. Cierre de sesión: '.($result['error'] ?? 'sin respuesta').' Reinicio de la línea: '.($recreated['error'] ?? 'la sesión sigue abierta').'. Revisa que CRM_EVOLUTION_URL apunte a Evolution y que el proxy permita el método DELETE.',
                'note' => null,
                'recreated' => $recreated['ok'],
            ];
        } finally {
            self::forget();
        }
    }

    /**
     * Nombre real de la instancia en Evolution para un nombre sin importar mayúsculas, o null si no
     * existe (o si Evolution no respondió: en ese caso $realNames queda en null).
     */
    public static function realName(string $name, bool $fresh = false): ?string
    {
        $key = mb_strtolower(trim($name));

        if ($fresh || self::$realNames === null || ! array_key_exists($key, self::$realNames)) {
            $fetched = self::request('get', 'instance/fetchInstances', [], 10);

            if (! $fetched['ok']) {
                self::$realNames = null;

                return null;
            }

            self::$realNames = [];

            foreach ($fetched['body'] as $row) {
                $real = is_array($row) ? trim((string) ($row['name'] ?? $row['instance']['instanceName'] ?? '')) : '';

                if ($real !== '') {
                    self::$realNames[mb_strtolower($real)] = $real;
                }
            }
        }

        return self::$realNames[$key] ?? null;
    }

    /**
     * Espera unos segundos a que Evolution reporte la línea sin sesión.
     */
    private static function waitUntilUnlinked(string $name): bool
    {
        for ($attempt = 1; $attempt <= self::VERIFY_ATTEMPTS; $attempt++) {
            if (in_array(self::connectionState($name)['state'], [self::STATE_CLOSED, self::STATE_MISSING], true)) {
                return true;
            }

            if ($attempt < self::VERIFY_ATTEMPTS) {
                usleep(self::VERIFY_PAUSE_MICROSECONDS);
            }
        }

        return false;
    }

    /**
     * Plan B del desvincular: elimina la instancia y la crea de nuevo (sin sesión), con el webhook
     * del bot y los mismos ajustes que tenía.
     *
     * @return array{ok: bool, error: string|null}
     */
    private static function recreate(string $name): array
    {
        $current = self::instanceRequest('get', 'settings/find/', $name, [], 8);
        $settings = $current['ok'] && is_array($current['body']) ? $current['body'] : [];

        $deleted = self::instanceRequest('delete', 'instance/delete/', $name, [], 20);

        if (! $deleted['ok'] && $deleted['status'] !== 404) {
            return ['ok' => false, 'error' => 'no se pudo eliminar la sesión ('.$deleted['error'].')'];
        }

        self::$realNames = null;
        $prepared = self::prepare($name);

        if (! $prepared['ok']) {
            return ['ok' => false, 'error' => (string) $prepared['error']];
        }

        if ($settings !== []) {
            self::instanceRequest('post', 'settings/set/', $name, [
                'rejectCall' => (bool) ($settings['rejectCall'] ?? false),
                'msgCall' => (string) ($settings['msgCall'] ?? ''),
                'groupsIgnore' => true,
                'alwaysOnline' => (bool) ($settings['alwaysOnline'] ?? false),
                'readMessages' => (bool) ($settings['readMessages'] ?? false),
                'readStatus' => (bool) ($settings['readStatus'] ?? false),
                'syncFullHistory' => (bool) ($settings['syncFullHistory'] ?? false),
            ], 15);
        }

        return ['ok' => true, 'error' => null];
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

        $result = self::instanceRequest('post', 'message/sendText/', $name, [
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

        // Evolution distingue mayúsculas: se consulta con el nombre real de la instancia.
        $real = $exists ? trim((string) ($row['name'] ?? $row['instance']['instanceName'] ?? $name)) : $name;
        $webhook = $exists ? self::request('get', 'webhook/find/'.rawurlencode($real), [], 6) : null;
        $settings = $exists ? self::request('get', 'settings/find/'.rawurlencode($real), [], 6) : null;
        $hook = is_array($webhook['body'] ?? null) ? $webhook['body'] : [];
        $set = is_array($settings['body'] ?? null) ? $settings['body'] : [];
        $events = is_array($hook['events'] ?? null) ? array_map('strval', $hook['events']) : [];
        $report = self::botReportedLines();
        $knownByBot = $report !== null ? in_array($name, array_map('mb_strtolower', $report['atendidas']), true) : in_array($name, self::botInstances(), true);

        $checks = [
            'exists' => ['label' => 'Existe en Evolution', 'ok' => $exists, 'fix' => 'Pulsa «Vincular número»: la crea y muestra el QR.'],
            'connected' => ['label' => 'Teléfono vinculado', 'ok' => $state === self::STATE_OPEN, 'fix' => 'Pulsa «Vincular número» y escanea el QR.'],
            'webhook' => [
                'label' => 'Webhook apunta al bot Sol',
                'ok' => $exists && ($hook['url'] ?? null) === self::botWebhookUrl() && filter_var($hook['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'fix' => 'Pulsa «Reparar configuración».',
            ],
            'secret' => [
                'label' => 'El webhook lleva el secreto del bot',
                'ok' => $exists && self::webhookHasSecret($hook),
                'fix' => self::webhookSecret() === '' ? self::missingSecretMessage() : 'Pulsa «Reparar configuración».',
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
                'label' => $report !== null ? 'El bot atiende esta línea (confirmado por el bot)' : 'El bot atiende esta línea (según la configuración de IntegraCorp)',
                'ok' => $knownByBot,
                'fix' => 'Agrega la línea a EVOLUTION_INSTANCES (o a EVOLUTION_INSTANCE_MEDICAMENTOS) del bot y reinícialo (ver «Línea nueva»).',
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
            'headers' => ['X-Webhook-Secret' => self::webhookSecret()],
            'byEvents' => false,
            'base64' => false,
            'events' => self::botWebhookEvents(),
        ];
    }

    private static function missingSecretMessage(): string
    {
        return 'Falta CRM_EVOLUTION_WEBHOOK_SECRET en el .env de IntegraCorp (el mismo EVOLUTION_WEBHOOK_SECRET del bot). Sin él no se configura la línea, porque el bot rechazaría sus mensajes.';
    }

    /**
     * @param  array<string, mixed>  $hook
     */
    private static function webhookHasSecret(array $hook): bool
    {
        $secret = self::webhookSecret();
        $headers = is_array($hook['headers'] ?? null) ? array_change_key_case($hook['headers'], CASE_LOWER) : [];
        $sent = (string) ($headers['x-webhook-secret'] ?? '');

        return $secret !== '' && $sent !== '' && hash_equals($secret, $sent);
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
     * Petición sobre una instancia. Si Evolution responde 404 con ese nombre, busca el nombre real
     * (Evolution distingue mayúsculas: «Sol» ≠ «sol») y reintenta con él.
     *
     * @param  array<string, mixed>  $body
     * @return array{ok: bool, status: int, body: array<int|string, mixed>, error: string|null}
     */
    private static function instanceRequest(string $method, string $prefix, string $name, array $body, int $timeout, bool $logNotFound = true): array
    {
        $result = self::request($method, $prefix.rawurlencode($name), $body, $timeout, logNotFound: false);

        if ($result['status'] !== 404) {
            return $result;
        }

        $real = self::realName($name);

        if ($real !== null && $real !== $name) {
            $result = self::request($method, $prefix.rawurlencode($real), $body, $timeout, logNotFound: $logNotFound);
        } elseif ($logNotFound) {
            Log::warning('Números WhatsApp: Evolution respondió 404', ['path' => mb_substr($prefix.$name, 0, 120), 'error' => $result['error'], 'instance_exists' => $real !== null]);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{ok: bool, status: int, body: array<int|string, mixed>, error: string|null}
     */
    private static function request(string $method, string $path, array $body, int $timeout, bool $logNotFound = true): array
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
                // Sin cuerpo: algunos proxies rechazan un DELETE con cuerpo JSON.
                'delete' => $pending->send('DELETE', $url),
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

        $error = self::errorText($json)
            ?? 'Evolution respondió con el código '.$response->status().($json === [] ? ' sin detalle (posible proxy o ruta distinta de Evolution)' : '').'.';

        if ($response->status() !== 404 || $logNotFound) {
            Log::warning('Números WhatsApp: Evolution respondió con error', [
                'method' => mb_strtoupper($method),
                'path' => mb_substr($path, 0, 120),
                'status' => $response->status(),
                'error' => mb_substr($error, 0, 300),
                'body' => mb_substr((string) $response->body(), 0, 300),
            ]);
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
