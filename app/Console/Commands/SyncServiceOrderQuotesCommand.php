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
 * Cotizaciones vigentes que quedaron distintas a su orden de servicio (la orden se editó antes de que la
 * edición sincronizara la cotización): proveedor, nombres de los ítems e indicaciones de medicamentos.
 * Sin --apply solo lista; con --apply las alinea a la orden (sin tocar precios), regenera el PDF y deja la
 * traza. Los ítems de la orden sin línea en la cotización solo se informan. Es seguro repetirlo.
 */
class SyncServiceOrderQuotesCommand extends Command
{
    protected $signature = 'operations:sync-service-order-quotes
        {--apply : Corrige las cotizaciones (sin esto solo muestra lo que cambiaría)}
        {--order=* : Solo estas órdenes (id)}';

    protected $description = 'Alinea cada cotización con su orden de servicio: proveedor, nombres e indicaciones';

    public function handle(): int
    {
        $orderIds = array_values(array_filter(array_map('intval', (array) $this->option('order'))));
        $apply = (bool) $this->option('apply');
        $rows = [];
        $unlinked = [];
        $fixed = 0;

        OperationQuoteGenerator::query()
            ->whereNull('annulled_at')
            ->whereNotNull('operation_service_order_id')
            ->when($orderIds !== [], fn ($query) => $query->whereIn('operation_service_order_id', $orderIds))
            ->orderBy('id')
            ->chunkById(200, function ($quotes) use ($apply, &$rows, &$unlinked, &$fixed): void {
                foreach ($quotes as $quote) {
                    $order = OperationServiceOrder::query()->with('operationServiceOrderItems')->find($quote->operation_service_order_id);

                    if (! $order instanceof OperationServiceOrder || ServiceOrderQuoteSync::quoteFor($order)?->getKey() !== $quote->getKey()) {
                        continue;
                    }

                    $map = ServiceOrderQuoteSync::lineMap($order, $quote);

                    foreach ($order->operationServiceOrderItems as $item) {
                        $linked = isset($map[(int) $item->getKey()])
                            || collect(is_array($quote->items) ? $quote->items : [])->contains(fn (mixed $line): bool => is_array($line) && (int) ($line['order_item_id'] ?? 0) === (int) $item->getKey());

                        if (! $linked) {
                            $unlinked[] = [$order->order_number ?? '#'.$order->getKey(), ServiceOrderFlowTrace::quoteLabel($quote), (string) $item->item_name];
                        }
                    }

                    // Se calcula siempre dentro de una transacción: sin --apply se revierte.
                    $result = 'pendiente';
                    $changes = [];

                    try {
                        DB::beginTransaction();
                        $locked = OperationQuoteGenerator::query()->lockForUpdate()->findOrFail($quote->getKey());
                        $before = $locked->only(['supplier_id', 'supplier_external']);
                        $provider = ServiceOrderQuoteSync::syncProvider($order, $locked);
                        $changes = [...($provider !== null ? [$provider] : []), ...ServiceOrderQuoteSync::syncDescriptions($order, $locked, $map)];

                        if ($apply && $changes !== []) {
                            ServiceOrderFlowTrace::record(
                                ServiceOrderFlowTrace::QUOTE_UPDATED,
                                'Corrección del sistema: la cotización '.ServiceOrderFlowTrace::quoteLabel($locked).' toma los datos de la orden '
                                    .ServiceOrderFlowTrace::orderLabel($order).'. '.implode('; ', $changes).'.',
                                ['order' => $order, 'quote' => $locked],
                                'La orden se editó antes de que la edición actualizara también su cotización.',
                                ['cotizacion_proveedor' => ['antes' => $before, 'despues' => $locked->only(['supplier_id', 'supplier_external'])], 'cotizacion_items' => $changes],
                            );
                            DB::commit();
                            ServiceOrderQuoteSync::refreshPdf($order, $locked->fresh() ?? $locked);
                            $fixed++;
                            $result = 'corregida';
                        } else {
                            DB::rollBack();
                        }
                    } catch (Throwable $exception) {
                        DB::rollBack();
                        report($exception);
                        $changes = $changes !== [] ? $changes : ['—'];
                        $result = 'error: '.$exception->getMessage();
                    }

                    if ($changes !== []) {
                        $rows[] = [$order->order_number ?? '#'.$order->getKey(), ServiceOrderFlowTrace::quoteLabel($quote), implode("\n", $changes), $result];
                    }
                }
            });

        if ($rows === []) {
            $this->info('Todas las cotizaciones coinciden con su orden (proveedor, nombres e indicaciones).');
        } else {
            $this->table(['Orden', 'Cotización', 'Cambios', 'Resultado'], $rows);
            $apply
                ? $this->info($fixed.' cotización(es) corregidas.')
                : $this->warn('Simulación: no se cambió nada. Para corregir, repita con --apply.');
        }

        if ($unlinked !== []) {
            $this->newLine();
            $this->warn('Ítems de la orden sin línea en su cotización (revíselos a mano; no se tocan):');
            $this->table(['Orden', 'Cotización', 'Ítem'], $unlinked);
        }

        return self::SUCCESS;
    }
}
