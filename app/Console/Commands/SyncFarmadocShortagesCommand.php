<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\SyncTelemedicineShortageToFarmadocJob;
use App\Models\TelemedicineInventoryShortage;
use App\Support\Farmadoc\FarmadocShortageSync;
use Illuminate\Console\Command;

/**
 * Envía a Farmadoc las fallas de inventario pendientes o fallidas. Con --backfill clasifica primero las
 * fallas registradas antes de la sincronización. Es seguro repetirlo: Farmadoc no duplica.
 */
class SyncFarmadocShortagesCommand extends Command
{
    protected $signature = 'farmadoc:sync-shortages
        {--id=* : Solo estas fallas}
        {--backfill : Clasifica y envía las fallas registradas antes de la sincronización}
        {--older-than=10 : Minutos desde la última actualización (pendientes y fallidas)}';

    protected $description = 'Envía las fallas de inventario a «Fallas de existencia» de Farmadoc';

    public function handle(): int
    {
        if (! FarmadocShortageSync::isAvailable()) {
            $this->error('Falta la migración de la sincronización de fallas.');

            return self::FAILURE;
        }

        $ids = array_values(array_filter(array_map('intval', (array) $this->option('id'))));

        if ($this->option('backfill')) {
            $classified = 0;

            TelemedicineInventoryShortage::query()
                ->whereNull('farmadoc_sync_status')
                ->orderBy('id')
                ->chunkById(200, function ($shortages) use (&$classified): void {
                    foreach ($shortages as $shortage) {
                        FarmadocShortageSync::queue($shortage);
                        $classified++;
                    }
                });

            $this->info($classified.' falla(s) anteriores clasificadas.');
        }

        $shortages = TelemedicineInventoryShortage::query()
            // Con --backfill las recién clasificadas ya quedaron en cola: aquí solo las fallidas.
            ->whereIn('farmadoc_sync_status', $this->option('backfill') && $ids === []
                ? [TelemedicineInventoryShortage::SYNC_FAILED]
                : [TelemedicineInventoryShortage::SYNC_PENDING, TelemedicineInventoryShortage::SYNC_FAILED])
            ->when($ids !== [], fn ($query) => $query->whereKey($ids))
            ->when($ids === [] && ! $this->option('backfill'), fn ($query) => $query->where('updated_at', '<=', now()->subMinutes(max(0, (int) $this->option('older-than')))))
            ->orderBy('id')
            ->limit(1000)
            ->get(['id', 'medicine', 'farmadoc_sync_status']);

        foreach ($shortages as $shortage) {
            if ($shortage->farmadoc_sync_status === TelemedicineInventoryShortage::SYNC_FAILED) {
                TelemedicineInventoryShortage::query()->whereKey($shortage->getKey())->update(['farmadoc_sync_status' => TelemedicineInventoryShortage::SYNC_PENDING]);
            }

            SyncTelemedicineShortageToFarmadocJob::dispatch((int) $shortage->getKey());
            $this->line(FarmadocShortageSync::reference((int) $shortage->getKey()).' '.$shortage->medicine.' → en cola');
        }

        $this->info($shortages->count() === 0 ? 'No hay fallas por enviar.' : $shortages->count().' falla(s) enviadas a la cola.');

        return self::SUCCESS;
    }
}
