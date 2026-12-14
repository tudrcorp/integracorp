<?php

declare(strict_types=1);

namespace App\Services\Farmadoc;

use App\Jobs\RefreshFarmadocInventorySnapshotJob;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocInventoryLogbookLoader;
use App\Support\Farmadoc\FarmadocMeneGrandeInventory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Inventario TDG: lee el inventario de una sucursal de Farmadoc (de las visibles para la clave de
 * IntegraCorp; Farmadoc lo vuelve a validar en cada consulta). Caché propia por sucursal.
 *
 * Seguridad:
 * - Token propio (`services.farmadoc.mene_grande_token`), distinto al de pedidos; Farmadoc además
 *   exige el permiso «inventario-mene-grande» en ese cliente y puede limitarlo por IP.
 * - El token solo viaja por HTTPS (salvo hosts locales `.test`/`localhost`) y nunca sigue
 *   redirecciones: no se reenvía a otro host.
 * - La respuesta se valida y se limpia campo por campo ({@see FarmadocMeneGrandeInventory::normalize()}).
 *
 * Robustez:
 * - Caché corta compartida (todos los analistas leen la misma copia) y un lock para que, al vencer,
 *   una sola petición vaya a Farmadoc.
 * - Si Farmadoc falla, se devuelve la última copia buena con el aviso correspondiente.
 */
final class FarmadocMeneGrandeInventoryClient
{
    public const CACHE_KEY = 'farmadoc.mene-grande.inventory';

    public const STALE_CACHE_KEY = 'farmadoc.mene-grande.inventory.stale';

    private const LOCK_KEY = 'farmadoc.mene-grande.inventory.fetch';

    public const CACHE_SECONDS = 120;

    /** Tras un fallo, la copia vieja vuelve a la caché corta: cada clic no reintenta la API caída. */
    private const FAILED_RETRY_SECONDS = 60;

    private const STALE_CACHE_DAYS = 7;

    private const TIMEOUT_SECONDS = 25;

    /** Marca de refresco en segundo plano ya encolado (evita encolar uno por cada pantalla abierta). */
    private const REFRESH_QUEUED_KEY = 'farmadoc.mene-grande.inventory.refresh-queued';

    /** Hasta esta antigüedad se muestra la última copia mientras se refresca en segundo plano. */
    private const BACKGROUND_REFRESH_MAX_AGE_SECONDS = 900;

    /**
     * @return array{
     *     branch_id: int|null,
     *     branch_name: string|null,
     *     generated_at: string|null,
     *     fetched_at: string|null,
     *     rows: list<array<string, mixed>>,
     *     stale: bool,
     *     error: string|null
     * }
     */
    public function snapshot(int $branchId, bool $refresh = false): array
    {
        if (! $refresh) {
            $cached = $this->cached(self::CACHE_KEY.'.'.$branchId, $branchId);

            if ($cached !== null) {
                return $cached;
            }
        }

        try {
            return Cache::lock(self::LOCK_KEY.'.'.$branchId, self::TIMEOUT_SECONDS + 10)->block(self::TIMEOUT_SECONDS + 5, function () use ($refresh, $branchId): array {
                // Otro analista pudo actualizar mientras se esperaba el lock.
                $cached = $this->cached(self::CACHE_KEY.'.'.$branchId, $branchId);

                if ($cached !== null && (! $refresh || $this->isFresherThan($cached, 5))) {
                    return $cached;
                }

                return $this->fetchAndStore($branchId);
            });
        } catch (Throwable $exception) {
            if (! $exception instanceof FarmadocException) {
                report($exception);
            }

            return $this->fallback($branchId, $exception instanceof FarmadocException
                ? $exception->getMessage()
                : 'Farmadoc está tardando en responder. Intente de nuevo en unos segundos.');
        }
    }

    public function __construct(private readonly FarmadocMeneGrandeHttp $http) {}

    /**
     * Para pantallas (formulario del médico, Gestionar servicio): responde siempre al instante con la
     * copia vigente o, si venció hace poco, con la última copia mientras un job la refresca. Solo
     * consulta a Farmadoc en línea si nunca hubo copia o la última es demasiado vieja.
     *
     * @return array{branch_id: int|null, branch_name: string|null, generated_at: string|null, fetched_at: string|null, rows: list<array<string, mixed>>, stale: bool, error: string|null}
     */
    public function snapshotForDisplay(int $branchId): array
    {
        $fresh = $this->cached(self::CACHE_KEY.'.'.$branchId, $branchId);

        if ($fresh !== null) {
            return $fresh;
        }

        $last = $this->cached(self::STALE_CACHE_KEY.'.'.$branchId, $branchId);

        if ($last !== null && $last['rows'] !== [] && $this->isFresherThan($last, self::BACKGROUND_REFRESH_MAX_AGE_SECONDS)) {
            $this->queueRefresh($branchId);

            return $last;
        }

        return $this->snapshot($branchId);
    }

    /**
     * Para decidir una entrega al guardar: la copia si tiene menos de $maxAgeSeconds; si no, una sola
     * consulta corta a Farmadoc (sin esperar a otra en curso). Si Farmadoc no responde a tiempo, la
     * última copia. Nunca deja una petición esperando más de $timeoutSeconds.
     *
     * @return array{branch_id: int|null, branch_name: string|null, generated_at: string|null, fetched_at: string|null, rows: list<array<string, mixed>>, stale: bool, error: string|null}
     */
    public function recent(int $branchId, int $maxAgeSeconds = 60, int $timeoutSeconds = 5): array
    {
        $cached = $this->cached(self::CACHE_KEY.'.'.$branchId, $branchId);

        if ($cached !== null && $cached['rows'] !== [] && $this->isFresherThan($cached, $maxAgeSeconds)) {
            return $cached;
        }

        try {
            $lock = Cache::lock(self::LOCK_KEY.'.'.$branchId, $timeoutSeconds + 5);

            if ($lock->get()) {
                try {
                    return $this->fetchAndStore($branchId, $timeoutSeconds);
                } finally {
                    $lock->release();
                }
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        // Otro proceso está consultando o Farmadoc falló: la última copia conocida.
        return $this->peek($branchId) ?? $this->fallback($branchId, 'Farmadoc está tardando en responder.');
    }

    /**
     * Refresca la copia de la sucursal en cola (un solo job por sucursal a la vez).
     */
    public function queueRefresh(int $branchId): void
    {
        try {
            if (Cache::add(self::REFRESH_QUEUED_KEY.'.'.$branchId, true, 120)) {
                RefreshFarmadocInventorySnapshotJob::dispatch($branchId);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Un movimiento ya confirmado por Farmadoc (descuento, ajuste, traslado o pedido recibido) cambió
     * las existencias de estas sucursales: se descarta su copia vigente para que la próxima vista de
     * Inventario TDG traiga la existencia de ahora, y se pide una copia nueva en segundo plano. La copia
     * de respaldo se conserva: si Farmadoc no responde, la pantalla sigue mostrando la última conocida.
     *
     * También cambia la versión de la sucursal, que deja sin efecto las bitácoras y kardex guardados
     * de sus productos ({@see FarmadocInventoryLogbookLoader::version()}).
     */
    public function invalidate(?int ...$branchIds): void
    {
        foreach (array_unique(array_filter($branchIds, fn (?int $id): bool => $id !== null && $id > 0)) as $branchId) {
            try {
                Cache::forget(self::CACHE_KEY.'.'.$branchId);
                Cache::forget(self::REFRESH_QUEUED_KEY.'.'.$branchId);
                FarmadocInventoryLogbookLoader::bumpVersion($branchId);
            } catch (Throwable $exception) {
                report($exception);
            }

            $this->queueRefresh($branchId);
        }
    }

    /**
     * Lo llama el job al terminar: permite encolar el siguiente refresco.
     */
    public function refreshFinished(int $branchId): void
    {
        Cache::forget(self::REFRESH_QUEUED_KEY.'.'.$branchId);
    }

    /**
     * Última copia guardada (vigente o de respaldo) sin llamar a Farmadoc. Para leer existencias
     * dentro de una transacción sin quedar esperando la red; null si nunca se consultó.
     *
     * @return array{branch_id: int|null, branch_name: string|null, generated_at: string|null, fetched_at: string|null, rows: list<array<string, mixed>>, stale: bool, error: string|null}|null
     */
    public function peek(int $branchId): ?array
    {
        $fresh = $this->cached(self::CACHE_KEY.'.'.$branchId, $branchId);

        if ($fresh !== null && $fresh['rows'] !== []) {
            return $fresh;
        }

        return $this->cached(self::STALE_CACHE_KEY.'.'.$branchId, $branchId) ?? $fresh;
    }

    /**
     * Si la copia vigente de la sucursal sigue guardada (no venció ni la descartó un movimiento).
     */
    public function hasFreshCopy(int $branchId): bool
    {
        return $this->cached(self::CACHE_KEY.'.'.$branchId, $branchId) !== null;
    }

    public function isConfigured(): bool
    {
        return $this->http->isConfigured();
    }

    /**
     * @return array{branch_id: int|null, branch_name: string|null, generated_at: string|null, fetched_at: string|null, rows: list<array<string, mixed>>, stale: bool, error: string|null}
     */
    private function fetchAndStore(int $branchId, int $timeoutSeconds = self::TIMEOUT_SECONDS): array
    {
        try {
            $normalized = FarmadocMeneGrandeInventory::normalize($this->request($branchId, $timeoutSeconds));

            if ($normalized['branch_id'] !== $branchId) {
                throw new FarmadocException('Farmadoc respondió con el inventario de otra sucursal. Intente de nuevo.');
            }
        } catch (FarmadocException $exception) {
            return $this->fallback($branchId, $exception->getMessage(), $exception->getCode() === 403);
        }

        $snapshot = [
            ...$normalized,
            'fetched_at' => now()->toIso8601String(),
            'stale' => false,
            'error' => null,
        ];

        Cache::put(self::CACHE_KEY.'.'.$branchId, $snapshot, now()->addSeconds(self::CACHE_SECONDS));
        Cache::put(self::STALE_CACHE_KEY.'.'.$branchId, $snapshot, now()->addDays(self::STALE_CACHE_DAYS));

        return $snapshot;
    }

    /**
     * @throws FarmadocException
     */
    private function request(int $branchId, int $timeoutSeconds = self::TIMEOUT_SECONDS): mixed
    {
        $response = $this->http->send('get', FarmadocMeneGrandeInventory::PATH, ['branch_id' => $branchId], $timeoutSeconds);

        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw new FarmadocException(FarmadocMeneGrandeHttp::failureMessage($response['status'], $response['json'], 'Farmadoc no pudo entregar el inventario. Intente de nuevo en unos minutos.'), $response['status']);
        }

        return $response['json'];
    }

    /**
     * @return array{branch_id: int|null, branch_name: string|null, generated_at: string|null, fetched_at: string|null, rows: list<array<string, mixed>>, stale: bool, error: string|null}
     */
    private function fallback(int $branchId, string $message, bool $forbidden = false): array
    {
        // Sin acceso a la sucursal no se sigue mostrando el inventario viejo.
        $stale = $forbidden ? null : $this->cached(self::STALE_CACHE_KEY.'.'.$branchId, $branchId);

        if ($stale === null) {
            if ($forbidden) {
                Cache::forget(self::STALE_CACHE_KEY.'.'.$branchId);
            }

            return ['branch_id' => $branchId, 'branch_name' => null, 'generated_at' => null, 'fetched_at' => null, 'rows' => [], 'stale' => false, 'error' => $message];
        }

        $snapshot = [...$stale, 'stale' => true, 'error' => $message];
        Cache::put(self::CACHE_KEY.'.'.$branchId, $snapshot, now()->addSeconds(self::FAILED_RETRY_SECONDS));

        return $snapshot;
    }

    /**
     * @return array{branch_id: int|null, branch_name: string|null, generated_at: string|null, fetched_at: string|null, rows: list<array<string, mixed>>, stale: bool, error: string|null}|null
     */
    private function cached(string $key, int $branchId): ?array
    {
        try {
            $value = Cache::get($key);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        if (! is_array($value) || ! is_array($value['rows'] ?? null) || ($value['branch_id'] ?? null) !== $branchId) {
            return null;
        }

        return [
            'branch_id' => $branchId,
            'branch_name' => is_string($value['branch_name'] ?? null) ? $value['branch_name'] : null,
            'generated_at' => is_string($value['generated_at'] ?? null) ? $value['generated_at'] : null,
            'fetched_at' => is_string($value['fetched_at'] ?? null) ? $value['fetched_at'] : null,
            'rows' => $value['rows'],
            'stale' => (bool) ($value['stale'] ?? false),
            'error' => is_string($value['error'] ?? null) ? $value['error'] : null,
        ];
    }

    /**
     * @param  array{fetched_at: string|null, stale: bool}  $snapshot
     */
    private function isFresherThan(array $snapshot, int $seconds): bool
    {
        if ($snapshot['stale'] || $snapshot['fetched_at'] === null) {
            return false;
        }

        try {
            return now()->diffInSeconds(Carbon::parse($snapshot['fetched_at']), true) < $seconds;
        } catch (Throwable) {
            return false;
        }
    }
}
