<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocShortageSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Envía una falla de inventario a «Fallas de existencia» de Farmadoc. Reintenta mientras Farmadoc no
 * responda; si la rechaza por permisos o datos (4xx) no insiste. Idempotente por referencia.
 */
class SyncTelemedicineShortageToFarmadocJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 8;

    public int $timeout = 45;

    public function __construct(public readonly int $shortageId)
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
            FarmadocShortageSync::push($this->shortageId);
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
        FarmadocShortageSync::markFailed(
            $this->shortageId,
            $exception?->getMessage() ?: 'Farmadoc no respondió después de varios intentos.',
        );
    }
}
