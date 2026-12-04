<?php

declare(strict_types=1);

namespace App\Services\Farmadoc;

use App\Support\Farmadoc\FarmadocException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Conexión con el API de Farmadoc para MENE GRANDE (inventario y pedidos), con el token propio
 * `services.farmadoc.mene_grande_token`.
 *
 * - El token solo viaja por HTTPS (salvo hosts locales `.test`/`localhost`).
 * - Nunca sigue redirecciones: el token no se reenvía a otro host.
 * - Respuestas acotadas en tamaño y en profundidad de JSON.
 */
final class FarmadocMeneGrandeHttp
{
    public const DEFAULT_TIMEOUT = 25;

    private const MAX_BYTES = 25 * 1024 * 1024;

    public function isConfigured(): bool
    {
        return $this->token() !== null && $this->baseUrl() !== '';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: int, json: mixed}
     *
     * @throws FarmadocException si no hay configuración, la URL no es segura, no hay conexión o la respuesta no es JSON
     */
    public function send(string $method, string $path, array $payload = [], int $timeout = self::DEFAULT_TIMEOUT): array
    {
        $token = $this->token();
        $baseUrl = $this->baseUrl();

        if ($token === null || $baseUrl === '') {
            throw new FarmadocException('La conexión con el inventario de Farmadoc no está configurada. Avísale a soporte.');
        }

        if (! self::isSafeBaseUrl($baseUrl)) {
            Log::error('Farmadoc MENE GRANDE: la URL no es HTTPS; no se envía el token', ['host' => parse_url($baseUrl, PHP_URL_HOST)]);

            throw new FarmadocException('La conexión con Farmadoc no es segura (falta HTTPS). Avísale a soporte.');
        }

        $request = Http::acceptJson()
            ->withToken($token)
            ->withoutRedirecting()
            ->timeout($timeout)
            ->connectTimeout(5);

        try {
            $response = $method === 'post'
                ? $request->asJson()->post($baseUrl.$path, $payload)
                : $request->get($baseUrl.$path, $payload);
        } catch (ConnectionException $exception) {
            Log::warning('Farmadoc MENE GRANDE: no respondió', ['path' => $path, 'message' => $exception->getMessage()]);

            throw new FarmadocException('No se pudo contactar a Farmadoc. Verifique la conexión e intente de nuevo.');
        }

        if (strlen($response->body()) > self::MAX_BYTES) {
            throw new FarmadocException('Farmadoc devolvió una respuesta demasiado grande.');
        }

        try {
            $json = $response->body() === '' ? null : json_decode($response->body(), true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            if ($response->successful()) {
                throw new FarmadocException('Farmadoc respondió con un formato inesperado.');
            }

            $json = null;
        }

        if (! $response->successful()) {
            Log::warning('Farmadoc MENE GRANDE: rechazó la solicitud', [
                'path' => $path,
                'status' => $response->status(),
                'message' => is_array($json) ? mb_substr((string) ($json['message'] ?? ''), 0, 200) : null,
            ]);
        }

        return ['status' => $response->status(), 'json' => $json];
    }

    /**
     * Mensaje para el analista según la respuesta de Farmadoc.
     */
    public static function failureMessage(int $status, mixed $json, string $default = 'Farmadoc no pudo completar la operación. Intente de nuevo en unos minutos.'): string
    {
        $remote = is_array($json) ? self::remoteMessage($json) : null;

        return match ($status) {
            401 => 'Farmadoc rechazó la credencial de IntegraCorp. Avísale a soporte.',
            403 => $remote !== null && str_contains(mb_strtolower($remote), 'sucursal')
                ? $remote
                : 'Farmadoc no autorizó esta conexión (permiso o IP). Avísale a soporte.',
            404, 409, 422 => $remote ?? $default,
            429 => 'Se hicieron demasiadas consultas seguidas. Espere un minuto y vuelva a intentarlo.',
            default => $default,
        };
    }

    public static function isSafeBaseUrl(string $baseUrl): bool
    {
        $scheme = strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));

        if ($host === '') {
            return false;
        }

        return $scheme === 'https'
            || ($scheme === 'http' && ($host === 'localhost' || $host === '127.0.0.1' || str_ends_with($host, '.test')));
    }

    /**
     * @param  array<mixed>  $json
     */
    private static function remoteMessage(array $json): ?string
    {
        $errors = $json['errors'] ?? null;

        if (is_array($errors)) {
            foreach ($errors as $messages) {
                $first = is_array($messages) ? ($messages[0] ?? null) : $messages;

                if (is_string($first) && trim($first) !== '') {
                    return mb_substr(trim($first), 0, 300);
                }
            }
        }

        $message = $json['message'] ?? null;

        return is_string($message) && trim($message) !== '' ? mb_substr(trim($message), 0, 300) : null;
    }

    private function baseUrl(): string
    {
        return rtrim(trim((string) config('services.farmadoc.base_url')), '/');
    }

    private function token(): ?string
    {
        $token = config('services.farmadoc.mene_grande_token');

        return is_string($token) && trim($token) !== '' ? trim($token) : null;
    }
}
