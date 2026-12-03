<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\FarmadocTransferOrder;
use App\Services\Farmadoc\FarmadocMeneGrandeOrdersClient;
use App\Support\Farmadoc\FarmadocTransferOrderSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Consulta en Farmadoc el estado de los pedidos abiertos de MENE GRANDE (traslado creado, en
 * proceso, cancelado…) y trae sus notas de entrega y de recibido. Los finalizados y rechazados ya no
 * se consultan, salvo un finalizado que todavía no tenga sus notas.
 */
class RefreshFarmadocTransferOrderStatuses implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const MAX_ORDERS_PER_RUN = 100;

    public const LOOKBACK_DAYS = 90;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 600;

    public function handle(FarmadocMeneGrandeOrdersClient $client): void
    {
        if (! $client->isConfigured()) {
            return;
        }

        $orders = FarmadocTransferOrder::query()
            ->where(fn ($query) => $query
                ->open()
                // Finalizados antes de existir las notas: una consulta más para traerlas.
                ->orWhere(fn ($query) => $query->where('status', FarmadocTransferOrder::STATUS_COMPLETED)->whereNull('documents')))
            ->whereNotIn('status', [FarmadocTransferOrder::STATUS_SENDING])
            ->where('created_at', '>=', now()->subDays(self::LOOKBACK_DAYS))
            ->orderByRaw('status_checked_at IS NOT NULL')
            ->orderBy('status_checked_at')
            ->limit(self::MAX_ORDERS_PER_RUN)
            ->get();

        foreach ($orders as $order) {
            FarmadocTransferOrderSync::refresh($order, $client);
        }
    }
}
