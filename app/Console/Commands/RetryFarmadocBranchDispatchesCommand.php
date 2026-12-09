<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\ApplyFarmadocBranchDispatchJob;
use App\Models\FarmadocBranchDispatch;
use Illuminate\Console\Command;

/**
 * Vuelve a enviar a la cola los descuentos en el Inventario TDG que quedaron pendientes o fallidos.
 * Es seguro repetirlo: Farmadoc no descuenta dos veces la misma referencia.
 */
class RetryFarmadocBranchDispatchesCommand extends Command
{
    protected $signature = 'farmadoc:retry-dispatches {--id=* : Solo estos descuentos} {--older-than=10 : Minutos desde la última actualización}';

    protected $description = 'Reintenta los descuentos en el Inventario TDG (Farmadoc) pendientes o fallidos';

    public function handle(): int
    {
        $ids = array_values(array_filter(array_map('intval', (array) $this->option('id'))));

        $dispatches = FarmadocBranchDispatch::query()
            ->whereIn('status', [FarmadocBranchDispatch::STATUS_PENDING, FarmadocBranchDispatch::STATUS_FAILED])
            ->when($ids !== [], fn ($query) => $query->whereKey($ids))
            ->when($ids === [], fn ($query) => $query->where('updated_at', '<=', now()->subMinutes(max(0, (int) $this->option('older-than')))))
            ->orderBy('id')
            ->limit(500)
            ->get(['id', 'reference', 'status']);

        foreach ($dispatches as $dispatch) {
            if ($dispatch->status === FarmadocBranchDispatch::STATUS_FAILED) {
                $dispatch->forceFill(['status' => FarmadocBranchDispatch::STATUS_PENDING])->save();
            }

            ApplyFarmadocBranchDispatchJob::dispatch((int) $dispatch->getKey());
            $this->line($dispatch->reference.' → en cola');
        }

        $this->info($dispatches->count() === 0 ? 'No hay descuentos pendientes.' : $dispatches->count().' descuento(s) enviados a la cola.');

        return self::SUCCESS;
    }
}
