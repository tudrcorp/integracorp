<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\FarmadocBranchTransfer;
use App\Services\Farmadoc\FarmadocBranchTransfersClient;
use App\Support\Farmadoc\FarmadocBranchTransferSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Consulta en Farmadoc el estado de los traslados entre sucursales abiertos (por aprobar, en
 * proceso). Los completados, cancelados y rechazados ya no se consultan.
 */
class RefreshFarmadocBranchTransferStatuses implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const MAX_PER_RUN = 100;

    public const LOOKBACK_DAYS = 90;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 600;

    public function handle(FarmadocBranchTransfersClient $client): void
    {
        if (! $client->isConfigured()) {
            return;
        }

        $transfers = FarmadocBranchTransfer::query()
            ->whereIn('status', [FarmadocBranchTransfer::STATUS_PENDING, FarmadocBranchTransfer::STATUS_IN_PROGRESS])
            ->where('created_at', '>=', now()->subDays(self::LOOKBACK_DAYS))
            ->orderByRaw('status_checked_at IS NOT NULL')
            ->orderBy('status_checked_at')
            ->limit(self::MAX_PER_RUN)
            ->get();

        foreach ($transfers as $transfer) {
            FarmadocBranchTransferSync::refresh($transfer, $client);
        }
    }
}
