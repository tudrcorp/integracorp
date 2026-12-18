<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\FarmadocBranchTransfer;
use App\Models\User;
use App\Services\Farmadoc\FarmadocBranchesClient;
use App\Services\Farmadoc\FarmadocBranchTransfersClient;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\Farmadoc\FarmadocBranchTransferSubmitter;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentImport;
use App\Support\Farmadoc\FarmadocVisibleBranches;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Solicita traslados entre dos sucursales TDG desde un .xlsx o CSV (codigo;cantidad[;descripcion]).
 *
 * Sin --apply solo muestra la vista previa contra el inventario de origen de ahora. Con --apply pide
 * confirmación, guarda todos los traslados (de 200 productos como máximo cada uno) en una sola
 * transacción y los envía a Farmadoc con el mismo mecanismo de «Trasladar seleccionados»: quedan
 * «Por aprobar» y el inventario solo se mueve cuando Farmadoc los completa. El mismo archivo no se
 * puede usar dos veces mientras sus traslados sigan vivos.
 */
class FarmadocBranchTransferFromFileCommand extends Command
{
    protected $signature = 'farmadoc:branch-transfer-from-file
        {file : Archivo .xlsx o .csv con las columnas codigo y cantidad (descripcion opcional)}
        {--from= : ID de la sucursal TDG de origen en Farmadoc}
        {--to= : ID de la sucursal TDG destino en Farmadoc}
        {--notes= : Motivo del traslado (mínimo 5 caracteres)}
        {--user= : Correo del usuario que solicita el traslado (obligatorio con --apply)}
        {--merge-duplicates : Si dos filas son el mismo producto, sumar sus cantidades}
        {--skip-missing : Omitir los códigos que no están en origen o no tienen disponible suficiente}
        {--apply : Registrar y enviar los traslados a Farmadoc}';

    protected $description = 'Solicita traslados entre sucursales TDG desde un .xlsx o CSV (vista previa por defecto)';

    public function handle(FarmadocBranchesClient $branches, FarmadocMeneGrandeInventoryClient $inventory, FarmadocBranchTransfersClient $transfers): int
    {
        $file = (string) $this->argument('file');
        $notes = trim((string) $this->option('notes'));
        $apply = (bool) $this->option('apply');
        $skipMissing = (bool) $this->option('skip-missing');

        if (mb_strlen($notes) < 5) {
            return $this->stop('Escriba el motivo del traslado con --notes (mínimo 5 caracteres).');
        }

        $user = null;

        if ($apply) {
            $user = User::query()->where('email', (string) $this->option('user'))->first();

            if ($user === null) {
                return $this->stop('Indique con --user el correo de un usuario existente: el traslado queda a su nombre.');
            }
        }

        if (! $transfers->isConfigured()) {
            return $this->stop('La conexión con Farmadoc no está configurada en este servidor.');
        }

        $parsed = FarmadocInventoryAdjustmentImport::parseFile($file);

        if ($parsed['errors'] !== []) {
            return $this->failWith('El archivo tiene errores; corríjalos y vuelva a correr el comando:', $parsed['errors']);
        }

        $origin = $branches->find($this->option('from'), FarmadocVisibleBranches::PURPOSE_TRANSFERS, refresh: true);
        $destination = $branches->find($this->option('to'), FarmadocVisibleBranches::PURPOSE_TRANSFERS);

        if ($origin === null || $destination === null) {
            $this->error(($origin === null ? 'La sucursal de origen (--from)' : 'La sucursal destino (--to)').' no existe o Farmadoc no la tiene habilitada para traslados. Sucursales disponibles:');

            foreach (FarmadocVisibleBranches::options($branches->list()['branches'], FarmadocVisibleBranches::PURPOSE_TRANSFERS) as $id => $name) {
                $this->line('  '.$id.' → '.$name);
            }

            return self::FAILURE;
        }

        if ($origin['id'] === $destination['id']) {
            return $this->stop('La sucursal destino debe ser distinta a la de origen.');
        }

        $snapshot = $inventory->snapshot($origin['id'], true);

        if (($snapshot['error'] ?? null) !== null || ($snapshot['stale'] ?? false) || ! is_array($snapshot['rows'] ?? null) || $snapshot['rows'] === []) {
            return $this->stop('No se pudo leer el inventario al día de '.$origin['name'].': '.($snapshot['error'] ?? 'sin productos o copia vencida').'. No se envió nada.');
        }

        $plan = self::plan($parsed['lines'], $snapshot['rows'], (bool) $this->option('merge-duplicates'));
        $batches = array_chunk($plan['items'], FarmadocBranchTransferSubmitter::MAX_LINES);

        $this->info('Origen: '.$origin['name'].' (ID '.$origin['id'].') → Destino: '.$destination['name'].' (ID '.$destination['id'].') · Farmadoc: '.parse_url((string) config('services.farmadoc.base_url'), PHP_URL_HOST).' · inventario de '.($snapshot['fetched_at'] ?? 'ahora'));
        $this->table(
            ['Fila(s)', 'Código', 'Producto en origen', 'Disponible', 'Traslada', 'Queda'],
            array_map(fn (array $item): array => [
                implode(', ', $item['lines']),
                $item['code'],
                mb_substr($item['name'], 0, 55),
                $this->number($item['available']),
                $item['quantity'],
                $this->number($item['available'] - $item['quantity']),
            ], $plan['items']),
        );

        if ($parsed['skipped'] !== []) {
            $this->warn('No se trasladan (cantidad en cero):');

            foreach ($parsed['skipped'] as $row) {
                $this->line('  Fila '.$row['line'].' '.$row['code'].' '.$row['description']);
            }
        }

        if ($plan['missing'] !== []) {
            $this->warn('No están en '.$origin['name'].' ('.count($plan['missing']).'):');

            foreach ($plan['missing'] as $row) {
                $this->line('  Fila '.$row['line'].' '.$row['code'].' '.$row['description'].' (cant. '.$row['quantity'].')');
            }
        }

        if ($plan['insufficient'] !== []) {
            $this->warn('Sin disponible suficiente en '.$origin['name'].' ('.count($plan['insufficient']).'):');

            foreach ($plan['insufficient'] as $message) {
                $this->line('  '.$message);
            }
        }

        $units = array_sum(array_column($plan['items'], 'quantity'));
        $this->newLine();
        $this->info('Resumen: '.count($plan['items']).' productos, '.$units.' unidades en '.count($batches).' '.(count($batches) === 1 ? 'traslado' : 'traslados').' · '
            .count($plan['missing']).' no encontrados · '.count($plan['insufficient']).' sin disponible · '.count($parsed['skipped']).' en cero.');

        $blocking = self::blockingIssues($plan, $skipMissing);

        if ($blocking !== []) {
            return $this->failWith('No se puede aplicar todavía:', $blocking);
        }

        $hash = (string) hash_file('sha256', $file);
        $previous = self::previousTransfers($hash);

        if ($previous !== []) {
            $this->error('Este mismo archivo ya se usó en '.count($previous).' '.(count($previous) === 1 ? 'traslado' : 'traslados').'. No se solicita dos veces:');

            foreach ($previous as $transfer) {
                $this->line('  '.$transfer->transfer_number.' · '.$transfer->status.' · '.$transfer->origin_branch_name.' → '.$transfer->destination_branch_name);
            }

            $this->line('Si uno quedó «Enviando», use «Reintentar envío» en Operaciones → Traslados TDG. Si de verdad debe repetirse, cancele el anterior en Farmadoc o use otro archivo.');

            return self::FAILURE;
        }

        if (! $apply) {
            $this->info('Vista previa: no se envió nada. Para solicitar el traslado, repita con --apply --user=<correo>.');

            return self::SUCCESS;
        }

        if (! $this->confirm('¿Solicitar '.count($batches).' '.(count($batches) === 1 ? 'traslado' : 'traslados').' de '.$origin['name'].' a '.$destination['name'].' con '.count($plan['items']).' productos y '.$units.' unidades?')) {
            $this->warn('Cancelado: no se envió nada.');

            return self::FAILURE;
        }

        try {
            $created = DB::transaction(function () use ($batches, $snapshot, $origin, $destination, $notes, $hash, $user): array {
                $created = [];

                foreach ($batches as $index => $batch) {
                    $created[] = FarmadocBranchTransferSubmitter::create(
                        array_map(fn (array $item): array => ['product_id' => $item['product_id'], 'quantity' => $item['quantity']], $batch),
                        $snapshot['rows'],
                        $origin,
                        $destination,
                        self::notesWithFingerprint($notes, $hash, $index + 1, count($batches)),
                        $user,
                    );
                }

                return $created;
            });
        } catch (FarmadocException $exception) {
            return $this->stop('No se puede solicitar: '.$exception->getMessage().' No se guardó ni envió nada.');
        }

        $failures = 0;

        foreach ($created as $transfer) {
            $error = FarmadocBranchTransferSubmitter::send($transfer, $transfers);
            $transfer->refresh();

            if ($error === null) {
                $this->info('Traslado '.$transfer->transfer_number.' solicitado ('.$transfer->transfer_code.'): '.$transfer->items_count.' productos, '.$transfer->units_count.' unidades. Queda por aprobar en Farmadoc.');

                continue;
            }

            $failures++;

            if ($transfer->status === FarmadocBranchTransfer::STATUS_REJECTED) {
                $this->error('Farmadoc rechazó el traslado '.$transfer->transfer_number.': '.$error);
            } else {
                $this->warn('El traslado '.$transfer->transfer_number.' quedó «Enviando» ('.$error.'). Use «Reintentar envío» en Operaciones → Traslados TDG: no se duplica.');
            }
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Cruza las líneas del archivo con el inventario de origen y separa lo que no alcanza.
     *
     * @param  list<array{line: int, code: string, quantity: int, description: string, unit_cost: string|null}>  $lines
     * @param  list<array<string, mixed>>  $originRows
     * @return array{items: list<array{product_id: int, code: string, name: string, quantity: int, available: float, lines: list<int>}>, missing: list<array{line: int, code: string, description: string, quantity: int}>, insufficient: list<string>, ambiguous: list<string>, duplicates: list<string>}
     */
    public static function plan(array $lines, array $originRows, bool $mergeDuplicates): array
    {
        $base = FarmadocInventoryAdjustmentImport::plan($lines, $originRows, $mergeDuplicates);
        $rows = [];

        foreach ($originRows as $row) {
            $productId = FarmadocVisibleBranches::positiveInt($row['product_id'] ?? null);

            if ($productId !== null) {
                $rows[$productId] = $row;
            }
        }

        $items = [];
        $insufficient = [];

        foreach ($base['items'] as $item) {
            $row = $rows[$item['product_id']] ?? [];
            $available = (float) ($row['available_quantity'] ?? 0);

            if (($row['allow_negative_stock'] ?? false) !== true && $available + 0.0001 < $item['quantity']) {
                $insufficient[] = 'Fila '.implode(', ', $item['lines']).' ('.$item['code'].') «'.$item['name'].'»: pide '.$item['quantity'].' y hay '.self::formatNumber(max(0.0, $available)).' disponible.';

                continue;
            }

            $items[] = [
                'product_id' => $item['product_id'],
                'code' => $item['code'],
                'name' => $item['name'],
                'quantity' => $item['quantity'],
                'available' => $available,
                'lines' => $item['lines'],
            ];
        }

        return [
            'items' => $items,
            'missing' => $base['missing'],
            'insufficient' => $insufficient,
            'ambiguous' => $base['ambiguous'],
            'duplicates' => $base['duplicates'],
        ];
    }

    /**
     * Lo que impide solicitar. Vacío = se puede.
     *
     * @param  array{items: list<array<string, mixed>>, missing: list<array<string, mixed>>, insufficient: list<string>, ambiguous: list<string>, duplicates: list<string>}  $plan
     * @return list<string>
     */
    public static function blockingIssues(array $plan, bool $skipMissing): array
    {
        $issues = [...$plan['ambiguous'], ...$plan['duplicates']];

        if ($plan['missing'] !== [] && ! $skipMissing) {
            $issues[] = count($plan['missing']).' '.(count($plan['missing']) === 1 ? 'código no está' : 'códigos no están').' en la sucursal de origen. Corríjalos o use --skip-missing para trasladar solo los que sí están.';
        }

        if ($plan['insufficient'] !== [] && ! $skipMissing) {
            $issues[] = count($plan['insufficient']).' '.(count($plan['insufficient']) === 1 ? 'producto no tiene' : 'productos no tienen').' disponible suficiente. Corrija las cantidades o use --skip-missing para omitirlos.';
        }

        if ($plan['items'] === []) {
            $issues[] = 'No queda ningún producto para trasladar.';
        }

        return $issues;
    }

    /**
     * Traslados vivos (no rechazados ni cancelados) hechos con este mismo archivo.
     *
     * @return list<FarmadocBranchTransfer>
     */
    public static function previousTransfers(string $fileHash): array
    {
        return FarmadocBranchTransfer::query()
            ->where('notes', 'like', '%'.self::fingerprint($fileHash).'%')
            ->whereNotIn('status', [FarmadocBranchTransfer::STATUS_REJECTED, FarmadocBranchTransfer::STATUS_CANCELLED])
            ->orderBy('id')
            ->get()
            ->all();
    }

    public static function fingerprint(string $fileHash): string
    {
        return '[archivo '.substr($fileHash, 0, 16).']';
    }

    /**
     * Motivo que se guarda y viaja a Farmadoc: el del analista, la parte (si hay varias) y la huella del archivo.
     */
    public static function notesWithFingerprint(string $notes, string $fileHash, int $part, int $parts): string
    {
        return mb_substr(trim($notes), 0, 900)
            .($parts > 1 ? ' (parte '.$part.' de '.$parts.')' : '')
            .' '.self::fingerprint($fileHash);
    }

    private static function formatNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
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

    private function number(float $value): string
    {
        return self::formatNumber($value);
    }
}
