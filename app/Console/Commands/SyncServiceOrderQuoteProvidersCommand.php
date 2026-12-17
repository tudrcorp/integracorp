<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\OperationQuoteGenerator;
use App\Models\OperationServiceOrder;
use App\Support\Operations\ServiceOrderFlowTrace;
use App\Support\Operations\ServiceOrderQuoteSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cotizaciones vigentes cuyo proveedor quedó distinto al de su orden de servicio (la orden se editó antes de
 * que la edición sincronizara la cotización). Sin --apply solo lista; con --apply las alinea al proveedor de
 * la orden, regenera el PDF y deja la traza. Es seguro repetirlo.
 */
class SyncServiceOrderQuoteProvidersCommand extends Command
{
    protected $signature = 'operations:sync-quote-providers
        {--apply : Corrige las cotizaciones (sin esto solo muestra lo que cambiaría)}
        {--order=* : Solo estas órdenes (id)}';

    protected $description = 'Alinea el proveedor de cada cotización con el de su orden de servicio';

    public function handle(): int
    {
        $orderIds = array_values(array_filter(array_map('intval', (array) $this->option('order'))));
        $apply = (bool) $this->option('apply');

        $quotes = OperationQuoteGenerator::query()
            ->join('operation_service_orders as o', 'o.id', '=', 'operation_quote_generators.operation_service_order_id')
            ->whereNull('operation_quote_generators.annulled_at')
            ->whereNull('o.doctor_nurse_id')
            ->where(fn ($mismatch) => $mismatch
                ->whereRaw('NOT (operation_quote_generators.supplier_id <=> o.supplier_id)')
                ->orWhere(fn ($external) => $external->whereNull('o.supplier_id')
                    ->whereRaw('NOT (operation_quote_generators.supplier_external <=> o.supplier_external)')))
            ->when($orderIds !== [], fn ($query) => $query->whereIn('o.id', $orderIds))
            ->orderBy('operation_quote_generators.id')
            ->get(['operation_quote_generators.*']);

        if ($quotes->isEmpty()) {
            $this->info('Todas las cotizaciones tienen el mismo proveedor que su orden.');

            return self::SUCCESS;
        }

        $rows = [];
        $fixed = 0;

        foreach ($quotes as $quote) {
            $order = OperationServiceOrder::query()->find($quote->operation_service_order_id);

            if (! $order instanceof OperationServiceOrder || ServiceOrderQuoteSync::quoteFor($order)?->getKey() !== $quote->getKey()) {
                continue;
            }

            $before = $quote->providerName() ?? '—';
            $after = filled($order->supplier_id)
                ? ServiceOrderFlowTrace::supplierName($order->supplier_id)
                : (filled($order->supplier_external) ? trim((string) $order->supplier_external).' (externo)' : '—');
            $result = 'pendiente';

            if ($apply) {
                try {
                    $change = DB::transaction(function () use ($order, $quote): ?string {
                        $locked = OperationQuoteGenerator::query()->lockForUpdate()->findOrFail($quote->getKey());
                        $change = ServiceOrderQuoteSync::syncProvider($order, $locked);

                        if ($change !== null) {
                            ServiceOrderFlowTrace::record(
                                ServiceOrderFlowTrace::QUOTE_UPDATED,
                                'Corrección del sistema: la cotización '.ServiceOrderFlowTrace::quoteLabel($locked).' toma el proveedor de la orden '
                                    .ServiceOrderFlowTrace::orderLabel($order).'. '.$change.'.',
                                ['order' => $order, 'quote' => $locked],
                                'La orden se editó antes de que la edición actualizara también el proveedor de la cotización.',
                                ['cotizacion_proveedor' => ['antes' => $quote->only(['supplier_id', 'supplier_external']), 'despues' => $locked->only(['supplier_id', 'supplier_external'])]],
                            );
                        }

                        return $change;
                    });

                    if ($change !== null) {
                        ServiceOrderQuoteSync::refreshPdf($order, $quote->fresh() ?? $quote);
                        $fixed++;
                    }

                    $result = $change !== null ? 'corregida' : 'ya coincidía';
                } catch (Throwable $exception) {
                    report($exception);
                    $result = 'error: '.$exception->getMessage();
                }
            }

            $rows[] = [$order->order_number ?? '#'.$order->getKey(), ServiceOrderFlowTrace::quoteLabel($quote), $before, $after, $result];
        }

        $this->table(['Orden', 'Cotización', 'Proveedor en la cotización', 'Proveedor de la orden', 'Resultado'], $rows);

        if ($apply) {
            $this->info($fixed.' cotización(es) corregidas.');
        } else {
            $this->warn('Simulación: no se cambió nada. Para corregir, repita con --apply.');
        }

        return self::SUCCESS;
    }
}
