<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Refresca en segundo plano la copia del inventario de una sucursal de Farmadoc, para que ninguna
 * pantalla espere a Farmadoc. Si falla, la próxima pantalla que lo necesite vuelve a encolarlo.
 */
class RefreshFarmadocInventorySnapshotJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $branchId)
    {
        $this->onQueue((string) config('services.farmadoc.queue', 'default'));
    }

    public function handle(FarmadocMeneGrandeInventoryClient $client): void
    {
        try {
            $client->snapshot($this->branchId, refresh: true);
        } finally {
            $client->refreshFinished($this->branchId);
        }
    }

    public function failed(): void
    {
        app(FarmadocMeneGrandeInventoryClient::class)->refreshFinished($this->branchId);
    }
}
