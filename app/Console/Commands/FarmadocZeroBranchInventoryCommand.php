<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\FarmadocBranchTransfer;
use App\Models\FarmadocInventoryAdjustment;
use App\Models\FarmadocTransferOrder;
use App\Models\User;
use App\Services\Farmadoc\FarmadocBranchesClient;
use App\Services\Farmadoc\FarmadocInventoryAdjustmentsClient;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentReason;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentSubmitter;
use App\Support\Farmadoc\FarmadocVisibleBranches;
use App\Support\SecurityAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Pone en cero la existencia de una sucursal del Inventario TDG con ajustes de inventario de Farmadoc
 * (nunca tocando su base de datos): cada ajuste es todo o nada, lleva número AJ-…, existencia antes y
 * después, y queda en el kardex y en la bitácora.
 *
 * - Siempre guarda primero un respaldo CSV del inventario tal como está.
 * - Sin --apply solo simula. Con --apply exige usuario, motivo y explicación, y pide confirmación.
 * - Se detiene si hay pedidos, traslados o ajustes en curso con la sucursal, existencias con decimales o
 *   unidades reservadas: nada de eso se arregla en cero sin descuadrar algo.
 * - Disminuye de 200 en 200 con la existencia leída justo antes de cada lote; las existencias negativas
 *   se suben a cero con un ajuste de aumento. Si se corta, se vuelve a correr: solo procesa lo que siga
 *   distinto de cero.
 * - Al final vuelve a leer el inventario y confirma que todo quedó en cero.
 */
class FarmadocZeroBranchInventoryCommand extends Command
{
    protected $signature = 'farmadoc:zero-branch-inventory
        {--branch= : ID de la sucursal TDG en Farmadoc (obligatorio)}
        {--reason=error_en_carga_minus : Motivo de disminución}
        {--increase-reason=error_en_carga_plus : Motivo de aumento para llevar a cero las existencias negativas}
        {--notes= : Explicación (mínimo 5 caracteres; obligatoria con --apply)}
        {--user= : Correo del usuario responsable (obligatorio con --apply)}
        {--ignore-open-orders : Seguir aunque haya pedidos o traslados abiertos con la sucursal}
        {--apply : Enviar los ajustes a Farmadoc}';

    protected $description = 'Pone en cero la existencia de una sucursal TDG con ajustes de Farmadoc (simulación por defecto)';

    /** Vueltas máximas: lotes necesarios más margen por productos que cambien a mitad del proceso. */
    private const EXTRA_ROUNDS = 3;

    public function handle(FarmadocBranchesClient $branches, FarmadocMeneGrandeInventoryClient $inventory, FarmadocInventoryAdjustmentsClient $adjustments): int
    {
        $apply = (bool) $this->option('apply');
        $reason = (string) $this->option('reason');
        $increaseReason = (string) $this->option('increase-reason');
        $notes = trim((string) $this->option('notes'));

        if (FarmadocInventoryAdjustmentReason::direction($reason) !== FarmadocInventoryAdjustment::DIRECTION_DECREASE) {
            return $this->stop('--reason debe ser un motivo de disminución (faltante_minus, vencido_minus, uso_interno_minus, uso_corporativo_minus, error_en_carga_minus).');
        }

        if (FarmadocInventoryAdjustmentReason::direction($increaseReason) !== FarmadocInventoryAdjustment::DIRECTION_INCREASE) {
            return $this->stop('--increase-reason debe ser un motivo de aumento (p. ej. error_en_carga_plus).');
        }

        $user = null;

        if ($apply) {
            if (mb_strlen($notes) < 5) {
                return $this->stop('Escriba la explicación con --notes (mínimo 5 caracteres). Ej.: --notes="Puesta en cero para reconteo físico de diciembre 2026".');
            }

            $user = User::query()->where('email', (string) $this->option('user'))->first();

            if (! $user instanceof User) {
                return $this->stop('Indique con --user el correo de un usuario existente: los ajustes quedan a su nombre.');
            }
        }

        if (! $adjustments->isConfigured()) {
            return $this->stop('La conexión con Farmadoc no está configurada en este servidor.');
        }

        $branch = $branches->find($this->option('branch'), FarmadocVisibleBranches::PURPOSE_ADJUSTMENTS, refresh: true);

        if ($branch === null) {
            $this->error('Indique con --branch una sucursal que Farmadoc tenga habilitada para ajustes:');

            foreach (FarmadocVisibleBranches::options($branches->list(true)['branches'], FarmadocVisibleBranches::PURPOSE_ADJUSTMENTS) as $id => $name) {
                $this->line('  '.$id.' → '.$name);
            }

            return self::FAILURE;
        }

        $this->info('Sucursal: '.$branch['name'].' (ID '.$branch['id'].') · Farmadoc: '.parse_url((string) config('services.farmadoc.base_url'), PHP_URL_HOST));

        $blocking = $this->openOperations((int) $branch['id']);

        if ($blocking['adjustments'] !== []) {
            return $this->failWith('Hay ajustes de esta sucursal que Farmadoc no confirmó. Resuélvalos primero con «Reintentar envío» en Operaciones → Ajustes de inventario:', $blocking['adjustments']);
        }

        if ($blocking['orders'] !== [] && ! $this->option('ignore-open-orders')) {
            return $this->failWith('Hay pedidos o traslados abiertos con esta sucursal: al completarse moverían existencia después de la puesta en cero. Complételos o cancélelos (o use --ignore-open-orders si sabe que no afectan):', $blocking['orders']);
        }

        if ($blocking['orders'] !== []) {
            $this->warn('Se sigue con pedidos o traslados abiertos (--ignore-open-orders): '.implode(' · ', $blocking['orders']));
        }

        $snapshot = $this->freshRows($inventory, (int) $branch['id']);

        if ($snapshot === null) {
            return $this->stop('No se pudo leer el inventario al día de '.$branch['name'].'. No se envió nada.');
        }

        $backup = $this->backup($branch, $snapshot);
        $this->info('Respaldo del inventario actual: '.$backup);

        $plan = self::plan($snapshot);

        if ($plan['issues'] !== []) {
            return $this->failWith('No se puede poner en cero sin revisar esto antes (no se envió nada):', $plan['issues']);
        }

        $decreaseUnits = array_sum(array_column($plan['decrease'], 'quantity'));
        $increaseUnits = array_sum(array_column($plan['increase'], 'quantity'));
        $batches = (int) ceil(count($plan['decrease']) / FarmadocInventoryAdjustmentSubmitter::MAX_LINES);

        $this->table(['', 'Productos', 'Unidades', 'Ajustes'], [
            ['Bajar a cero ('.FarmadocInventoryAdjustmentReason::label($reason).')', count($plan['decrease']), $decreaseUnits, $batches],
            ['Subir a cero los negativos ('.FarmadocInventoryAdjustmentReason::label($increaseReason).')', count($plan['increase']), $increaseUnits, $plan['increase'] === [] ? 0 : (int) ceil(count($plan['increase']) / FarmadocInventoryAdjustmentSubmitter::MAX_LINES)],
            ['Ya en cero', $plan['zero'], 0, 0],
        ]);

        if ($plan['decrease'] === [] && $plan['increase'] === []) {
            $this->info('Todo el inventario de '.$branch['name'].' ya está en cero. No hay nada que hacer.');

            return self::SUCCESS;
        }

        if (! $apply) {
            $this->warn('Simulación: no se envió nada. Para aplicar: --apply --user=<correo> --notes="<explicación>".');

            return self::SUCCESS;
        }

        if (! $this->confirm('¿Poner en cero '.(count($plan['decrease']) + count($plan['increase'])).' productos ('.$decreaseUnits.' unidades a bajar) de '.$branch['name'].'? Farmadoc lo aplica de inmediato.')) {
            $this->warn('Cancelado: no se envió nada.');

            return self::FAILURE;
        }

        $applied = [];
        $rounds = $batches + (int) ceil(count($plan['increase']) / FarmadocInventoryAdjustmentSubmitter::MAX_LINES) + self::EXTRA_ROUNDS;

        for ($round = 1; $round <= $rounds; $round++) {
            // Cada lote se arma con la existencia leída justo antes: Farmadoc valida contra la de ese momento.
            $rows = $round === 1 ? $snapshot : $this->freshRows($inventory, (int) $branch['id']);

            if ($rows === null) {
                return $this->finish($applied, 'No se pudo volver a leer el inventario. Repita el comando: solo procesa lo que siga distinto de cero.', $branch, $reason, $backup);
            }

            $current = self::plan($rows);

            if ($current['issues'] !== []) {
                return $this->finish($applied, 'El inventario cambió durante el proceso: '.implode(' · ', $current['issues']), $branch, $reason, $backup);
            }

            [$lines, $lineReason] = $current['decrease'] !== []
                ? [array_slice($current['decrease'], 0, FarmadocInventoryAdjustmentSubmitter::MAX_LINES), $reason]
                : [array_slice($current['increase'], 0, FarmadocInventoryAdjustmentSubmitter::MAX_LINES), $increaseReason];

            if ($lines === []) {
                break;
            }

            try {
                $adjustment = FarmadocInventoryAdjustmentSubmitter::create(
                    array_map(fn (array $line): array => ['product_id' => $line['product_id'], 'quantity' => $line['quantity']], $lines),
                    $rows,
                    $branch,
                    $lineReason,
                    $notes.' · Puesta en cero de la sucursal (lote '.$round.')',
                    $user,
                );
            } catch (FarmadocException $exception) {
                return $this->finish($applied, 'No se pudo armar el lote '.$round.': '.$exception->getMessage(), $branch, $reason, $backup);
            }

            $error = FarmadocInventoryAdjustmentSubmitter::send($adjustment, $adjustments);
            $adjustment->refresh();

            if ($adjustment->status !== FarmadocInventoryAdjustment::STATUS_APPLIED) {
                $applied[] = $adjustment->adjustment_number.' ('.FarmadocInventoryAdjustment::statusLabel($adjustment->status).')';

                return $this->finish($applied, $adjustment->status === FarmadocInventoryAdjustment::STATUS_REJECTED
                    ? 'Farmadoc rechazó el ajuste '.$adjustment->adjustment_number.' y no movió nada de ese lote: '.$error
                    : 'El ajuste '.$adjustment->adjustment_number.' quedó «Enviando» ('.$error.'). Use «Reintentar envío» en Operaciones → Ajustes de inventario y luego repita este comando.', $branch, $reason, $backup);
            }

            $applied[] = $adjustment->adjustment_number;
            $this->info('Lote '.$round.': ajuste '.$adjustment->adjustment_number.' aplicado ('.count($lines).' productos, '.array_sum(array_column($lines, 'quantity')).' unidades).');
        }

        $final = $this->freshRows($inventory, (int) $branch['id']);
        $left = $final === null ? null : array_values(array_filter($final, fn (array $row): bool => abs((float) ($row['quantity'] ?? 0)) > 0.0001));

        if ($left === null) {
            return $this->finish($applied, 'Se aplicaron los ajustes, pero no se pudo leer el inventario para verificar. Repita el comando sin --apply para comprobarlo.', $branch, $reason, $backup);
        }

        if ($left !== []) {
            return $this->finish($applied, count($left).' producto(s) siguen distintos de cero: '.implode(', ', array_map(fn (array $row): string => $row['name'].' ('.$row['quantity'].')', array_slice($left, 0, 20))).'. Repita el comando.', $branch, $reason, $backup);
        }

        $this->finish($applied, null, $branch, $reason, $backup);
        $this->info('Verificado: todo el inventario de '.$branch['name'].' está en cero.');

        return self::SUCCESS;
    }

    /**
     * Qué hay que hacer con cada producto y qué impide hacerlo.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{decrease: list<array{product_id: int, quantity: int}>, increase: list<array{product_id: int, quantity: int}>, zero: int, issues: list<string>}
     */
    public static function plan(array $rows): array
    {
        $decrease = [];
        $increase = [];
        $issues = [];
        $zero = 0;
        $seen = [];

        foreach ($rows as $row) {
            $productId = FarmadocVisibleBranches::positiveInt($row['product_id'] ?? null);
            $name = (string) ($row['name'] ?? 'Producto sin nombre').(filled($row['code'] ?? null) ? ' ['.$row['code'].']' : '');

            if ($productId === null) {
                $issues[] = $name.': Farmadoc no envió el producto.';

                continue;
            }

            if (isset($seen[$productId])) {
                $issues[] = $name.': aparece dos veces en el inventario.';

                continue;
            }

            $seen[$productId] = true;
            $quantity = (float) ($row['quantity'] ?? 0);

            if (abs($quantity) < 0.0001) {
                $zero++;

                continue;
            }

            if (abs($quantity - round($quantity)) > 0.0001) {
                $issues[] = $name.': existencia con decimales ('.$quantity.'); los ajustes solo mueven unidades enteras. Corríjala en Farmadoc.';

                continue;
            }

            if ((float) ($row['reserved_quantity'] ?? 0) > 0.0001) {
                $issues[] = $name.': tiene '.$row['reserved_quantity'].' unidad(es) reservadas (pedido o traslado en curso).';

                continue;
            }

            $units = (int) round(abs($quantity));

            if ($units > FarmadocInventoryAdjustmentSubmitter::MAX_QUANTITY) {
                $issues[] = $name.': '.$units.' unidades superan el máximo por ajuste.';

                continue;
            }

            if ($quantity < 0 && FarmadocInventoryAdjustmentSubmitter::needsCost($row)) {
                $issues[] = $name.': existencia negativa y sin costo en Farmadoc; cárguele el costo para poder subirla a cero.';

                continue;
            }

            if ($quantity > 0) {
                $decrease[] = ['product_id' => $productId, 'quantity' => $units];
            } else {
                $increase[] = ['product_id' => $productId, 'quantity' => $units];
            }
        }

        return ['decrease' => $decrease, 'increase' => $increase, 'zero' => $zero, 'issues' => $issues];
    }

    /**
     * Ajustes sin confirmar y pedidos o traslados abiertos con la sucursal.
     *
     * @return array{adjustments: list<string>, orders: list<string>}
     */
    private function openOperations(int $branchId): array
    {
        $adjustments = FarmadocInventoryAdjustment::query()
            ->where('branch_id', $branchId)
            ->where('status', FarmadocInventoryAdjustment::STATUS_SENDING)
            ->pluck('adjustment_number')
            ->map(fn (mixed $number): string => (string) $number)
            ->all();

        $openOrder = [FarmadocTransferOrder::STATUS_SENDING, FarmadocTransferOrder::STATUS_PENDING, FarmadocTransferOrder::STATUS_IN_PROGRESS, FarmadocTransferOrder::STATUS_DIFFERENCE];
        $orders = FarmadocTransferOrder::query()
            ->where('destination_branch_id', $branchId)
            ->whereIn('status', $openOrder)
            ->get()
            ->map(fn (FarmadocTransferOrder $order): string => 'Pedido '.($order->order_number ?? $order->reference ?? '#'.$order->getKey()).' ('.$order->status.')')
            ->all();

        $openTransfer = [FarmadocBranchTransfer::STATUS_SENDING, FarmadocBranchTransfer::STATUS_PENDING, FarmadocBranchTransfer::STATUS_IN_PROGRESS];
        $transfers = FarmadocBranchTransfer::query()
            ->where(fn ($query) => $query->where('origin_branch_id', $branchId)->orWhere('destination_branch_id', $branchId))
            ->whereIn('status', $openTransfer)
            ->get()
            ->map(fn (FarmadocBranchTransfer $transfer): string => 'Traslado '.$transfer->transfer_number.' ('.$transfer->status.')')
            ->all();

        return ['adjustments' => $adjustments, 'orders' => [...$orders, ...$transfers]];
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function freshRows(FarmadocMeneGrandeInventoryClient $inventory, int $branchId): ?array
    {
        $snapshot = $inventory->snapshot($branchId, true);

        if (($snapshot['error'] ?? null) !== null || ($snapshot['stale'] ?? false) || ! is_array($snapshot['rows'] ?? null)) {
            return null;
        }

        return array_values(array_filter($snapshot['rows'], fn (mixed $row): bool => is_array($row)));
    }

    /**
     * Respaldo CSV del inventario antes de tocarlo (sirve para revisar y para volver a cargarlo).
     *
     * @param  array{id: int, name: string}  $branch
     * @param  list<array<string, mixed>>  $rows
     */
    private function backup(array $branch, array $rows): string
    {
        $path = 'farmadoc/respaldos-inventario/sucursal-'.$branch['id'].'-'.now()->format('Ymd-His').'.csv';
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, ['codigo', 'cantidad', 'descripcion', 'costo_unitario', 'product_id', 'disponible', 'reservada'], ';');

        foreach ($rows as $row) {
            fputcsv($handle, [
                (string) ($row['code'] ?? ''),
                (string) ($row['quantity'] ?? 0),
                (string) ($row['name'] ?? ''),
                (string) ($row['cost_price'] ?? ''),
                (string) ($row['product_id'] ?? ''),
                (string) ($row['available_quantity'] ?? ''),
                (string) ($row['reserved_quantity'] ?? ''),
            ], ';');
        }

        rewind($handle);
        Storage::disk('local')->put($path, (string) stream_get_contents($handle));
        fclose($handle);

        return Storage::disk('local')->path($path);
    }

    /**
     * Cierra con el resumen de lo aplicado y lo deja en la auditoría.
     *
     * @param  list<string>  $applied
     * @param  array{id: int, name: string}  $branch
     */
    private function finish(array $applied, ?string $error, array $branch, string $reason, string $backup): int
    {
        if ($applied !== []) {
            $this->line('Ajustes de esta corrida: '.implode(', ', $applied));
        }

        SecurityAudit::log('AUDIT_FARMADOC_BRANCH_INVENTORY_ZEROED', 'farmadoc.zero-branch-inventory', [
            'branch_id' => $branch['id'],
            'branch_name' => $branch['name'],
            'reason' => $reason,
            'adjustments' => $applied,
            'backup' => $backup,
            'completed' => $error === null,
            'error' => $error,
        ], User::query()->where('email', (string) $this->option('user'))->first());

        if ($error !== null) {
            $this->error($error);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $messages
     */
    private function failWith(string $title, array $messages): int
    {
        $this->error($title);

        foreach ($messages as $message) {
            $this->line('  • '.$message);
        }

        return self::FAILURE;
    }

    private function stop(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
