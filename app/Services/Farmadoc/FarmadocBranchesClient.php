<?php

declare(strict_types=1);

namespace App\Services\Farmadoc;

use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocVisibleBranches;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Lista de sucursales que la clave de IntegraCorp puede ver en Farmadoc. Caché corta compartida; si
 * Farmadoc no responde se usa la última lista buena (para elegir, no para autorizar: Farmadoc vuelve a
 * validar la sucursal en cada consulta y en cada pedido).
 */
final class FarmadocBranchesClient
{
    public const CACHE_KEY = 'farmadoc.visible-branches';

    public const STALE_CACHE_KEY = 'farmadoc.visible-branches.stale';

    private const CACHE_SECONDS = 120;

    private const FAILED_RETRY_SECONDS = 30;

    private const STALE_CACHE_HOURS = 24;

    public function __construct(private readonly FarmadocMeneGrandeHttp $http) {}

    /**
     * @return array{origin_name: string|null, branches: list<array{id: int, name: string, code: string|null, city: string|null, state: string|null, inventory: bool, orders: bool}>, fetched_at: string|null, stale: bool, error: string|null}
     */
    public function list(bool $refresh = false): array
    {
        if (! $refresh) {
            $cached = $this->cached(self::CACHE_KEY);

            if ($cached !== null) {
                return $cached;
            }
        }

        try {
            return Cache::lock('farmadoc.visible-branches.fetch', 20)->block(15, function () use ($refresh): array {
                $cached = $this->cached(self::CACHE_KEY);

                if ($cached !== null && ! $refresh) {
                    return $cached;
                }

                $response = $this->http->send('get', FarmadocVisibleBranches::PATH, [], 15);

                if ($response['status'] !== 200) {
                    throw new FarmadocException(FarmadocMeneGrandeHttp::failureMessage($response['status'], $response['json'], 'Farmadoc no pudo entregar la lista de sucursales.'), $response['status']);
                }

                $snapshot = [...FarmadocVisibleBranches::normalize($response['json']), 'fetched_at' => now()->toIso8601String(), 'stale' => false, 'error' => null];

                Cache::put(self::CACHE_KEY, $snapshot, now()->addSeconds(self::CACHE_SECONDS));
                Cache::put(self::STALE_CACHE_KEY, $snapshot, now()->addHours(self::STALE_CACHE_HOURS));

                return $snapshot;
            });
        } catch (Throwable $exception) {
            if (! $exception instanceof FarmadocException) {
                report($exception);
            }

            $message = $exception instanceof FarmadocException ? $exception->getMessage() : 'Farmadoc está tardando en responder. Intente de nuevo en unos segundos.';

            // Si Farmadoc dice que la clave no tiene acceso, no se sigue ofreciendo la lista vieja.
            $stale = $exception->getCode() === 403 ? null : $this->cached(self::STALE_CACHE_KEY);

            if ($stale === null) {
                Cache::forget(self::STALE_CACHE_KEY);

                $snapshot = ['origin_name' => null, 'branches' => [], 'fetched_at' => null, 'stale' => false, 'error' => $message];
            } else {
                $snapshot = [...$stale, 'stale' => true, 'error' => $message];
            }

            Cache::put(self::CACHE_KEY, $snapshot, now()->addSeconds(self::FAILED_RETRY_SECONDS));

            return $snapshot;
        }
    }

    /**
     * Para pantallas de lectura (bitácora de Inventario TDG): responde al instante con la lista vigente
     * o, si venció, con la última conocida (hasta {@see STALE_CACHE_HOURS} h) y la renueva después de
     * enviar la respuesta. Solo espera a Farmadoc si nunca hubo lista.
     *
     * @return array{origin_name: string|null, branches: list<array{id: int, name: string, code: string|null, city: string|null, state: string|null, inventory: bool, orders: bool}>, fetched_at: string|null, stale: bool, error: string|null}
     */
    public function listForDisplay(): array
    {
        $fresh = $this->cached(self::CACHE_KEY);

        if ($fresh !== null) {
            return $fresh;
        }

        $last = $this->cached(self::STALE_CACHE_KEY);

        if ($last === null || $last['branches'] === []) {
            return $this->list();
        }

        app()->terminating(function (): void {
            try {
                app(self::class)->list();
            } catch (Throwable $exception) {
                report($exception);
            }
        });

        return $last;
    }

    /**
     * @return array{id: int, name: string, code: string|null, city: string|null, state: string|null, inventory: bool, orders: bool}|null
     */
    public function find(mixed $branchId, string $purpose, bool $refresh = false): ?array
    {
        return FarmadocVisibleBranches::find($this->list($refresh)['branches'], $branchId, $purpose);
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return array{origin_name: string|null, branches: list<array{id: int, name: string, code: string|null, city: string|null, state: string|null, inventory: bool, orders: bool}>, fetched_at: string|null, stale: bool, error: string|null}|null
     */
    private function cached(string $key): ?array
    {
        try {
            $value = Cache::get($key);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        if (! is_array($value) || ! is_array($value['branches'] ?? null)) {
            return null;
        }

        return [
            'origin_name' => is_string($value['origin_name'] ?? null) ? $value['origin_name'] : null,
            'branches' => array_values(array_filter($value['branches'], 'is_array')),
            'fetched_at' => is_string($value['fetched_at'] ?? null) ? $value['fetched_at'] : null,
            'stale' => (bool) ($value['stale'] ?? false),
            'error' => is_string($value['error'] ?? null) ? $value['error'] : null,
        ];
    }
}
