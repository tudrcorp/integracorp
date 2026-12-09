<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocServiceOrderDispatch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Envía a Farmadoc el descuento de lo entregado en una orden de servicio. Reintenta mientras
 * Farmadoc no responda; si lo rechaza por permisos o datos (4xx) no insiste. Es idempotente:
 * Farmadoc no descuenta dos veces la misma referencia.
 */
class ApplyFarmadocBranchDispatchJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 8;

    public int $timeout = 60;

    public function __construct(public readonly int $dispatchId)
    {
        $this->onQueue((string) config('services.farmadoc.queue', 'default'));
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 900, 1800, 3600, 7200, 14400];
    }

    public function handle(): void
    {
        try {
            FarmadocServiceOrderDispatch::apply($this->dispatchId);
        } catch (FarmadocException $exception) {
            $status = (int) $exception->getCode();

            if ($status >= 400 && $status < 500 && ! in_array($status, [408, 429], true)) {
                $this->fail($exception);

                return;
            }

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        FarmadocServiceOrderDispatch::markFailed(
            $this->dispatchId,
            $exception?->getMessage() ?: 'Farmadoc no respondió después de varios intentos.',
        );
    }
}
