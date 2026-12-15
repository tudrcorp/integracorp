<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\FarmadocInventoryAdjustment;
use App\Models\User;
use App\Services\Farmadoc\FarmadocBranchesClient;
use App\Services\Farmadoc\FarmadocInventoryAdjustmentsClient;
use App\Services\Farmadoc\FarmadocMeneGrandeInventoryClient;
use App\Support\Farmadoc\FarmadocException;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentImport;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentReason;
use App\Support\Farmadoc\FarmadocInventoryAdjustmentSubmitter;
use App\Support\Farmadoc\FarmadocVisibleBranches;
use Illuminate\Console\Command;

/**
 * Suma existencia al Inventario TDG desde un .xlsx o CSV (codigo;cantidad[;descripcion][;costo_unitario]) con
 * un solo ajuste de aumento. Sin --apply solo muestra la vista previa contra el inventario de ahora.
 * Con --apply pide confirmación, se niega si el mismo archivo ya se aplicó y envía con el mismo
 * mecanismo de la pantalla «Ajustes de inventario» (todo o nada en Farmadoc, número AJ-…, bitácora).
 */
class FarmadocAdjustmentFromCsvCommand extends Command
{
    protected $signature = 'farmadoc:adjustment-from-csv
        {file : Archivo .xlsx o .csv con las columnas codigo y cantidad (descripcion y costo_unitario opcionales)}
        {--branch= : ID de la sucursal TDG en Farmadoc}
        {--reason=cargo_inventario_plus : Motivo de aumento}
        {--notes= : Explicación del ajuste (mínimo 5 caracteres)}
        {--user= : Correo del usuario que registra el ajuste (obligatorio con --apply)}
        {--merge-duplicates : Si dos filas son el mismo producto, sumar sus cantidades}
        {--skip-missing : Seguir aunque haya códigos que no están en la sucursal}
        {--apply : Registrar y enviar el ajuste a Farmadoc}';

    protected $description = 'Suma existencia al Inventario TDG desde un .xlsx o CSV con un solo ajuste (vista previa por defecto)';

    public function handle(FarmadocBranchesClient $branches, FarmadocMeneGrandeInventoryClient $inventory, FarmadocInventoryAdjustmentsClient $adjustments): int
    {
        $file = (string) $this->argument('file');
        $reason = (string) $this->option('reason');
        $notes = trim((string) $this->option('notes'));
        $apply = (bool) $this->option('apply');

        if (! in_array($reason, FarmadocInventoryAdjustmentImport::increaseReasons(), true)) {
            return $this->stop('El motivo debe ser de aumento: '.implode(', ', FarmadocInventoryAdjustmentImport::increaseReasons()).'.');
        }

        if (mb_strlen($notes) < 5) {
            return $this->stop('Escriba la explicación del ajuste con --notes (mínimo 5 caracteres).');
        }

        $user = null;

        if ($apply) {
            $user = User::query()->where('email', (string) $this->option('user'))->first();

            if ($user === null) {
                return $this->stop('Indique con --user el correo de un usuario existente: el ajuste queda a su nombre.');
            }
        }

        if (! $adjustments->isConfigured()) {
            return $this->stop('La conexión con Farmadoc no está configurada en este servidor.');
        }

        $parsed = FarmadocInventoryAdjustmentImport::parseFile($file);

        if ($parsed['errors'] !== []) {
            return $this->failWith('El archivo tiene errores; corríjalos y vuelva a correr el comando:', $parsed['errors']);
        }

        $branch = $branches->find($this->option('branch'), FarmadocVisibleBranches::PURPOSE_ADJUSTMENTS, refresh: true);

        if ($branch === null) {
            $this->error('Esa sucursal no existe o Farmadoc no la tiene habilitada para ajustes. Sucursales disponibles:');

            foreach (FarmadocVisibleBranches::options($branches->list(true)['branches'], FarmadocVisibleBranches::PURPOSE_ADJUSTMENTS) as $id => $name) {
                $this->line('  '.$id.' → '.$name);
            }

            return self::FAILURE;
        }

        $snapshot = $inventory->snapshot($branch['id'], true);

        if (($snapshot['error'] ?? null) !== null || ($snapshot['stale'] ?? false) || ! is_array($snapshot['rows'] ?? null) || $snapshot['rows'] === []) {
            return $this->stop('No se pudo leer el inventario al día de '.$branch['name'].': '.($snapshot['error'] ?? 'sin productos o copia vencida').'. No se envió nada.');
        }

        $plan = FarmadocInventoryAdjustmentImport::plan($parsed['lines'], $snapshot['rows'], (bool) $this->option('merge-duplicates'));

        $this->info('Sucursal: '.$branch['name'].' (ID '.$branch['id'].') · Farmadoc: '.parse_url((string) config('services.farmadoc.base_url'), PHP_URL_HOST).' · inventario de '.($snapshot['fetched_at'] ?? 'ahora'));
        $this->table(
            ['Fila(s)', 'Código', 'Producto en Inventario TDG', 'Existencia', 'Suma', 'Queda'],
            array_map(fn (array $item): array => [
                implode(', ', $item['lines']),
                $item['code'],
                mb_substr($item['name'], 0, 55),
                $this->number($item['stock_before']),
                '+'.$item['quantity'],
                $this->number($item['stock_after']),
            ], $plan['items']),
        );

        if ($parsed['skipped'] !== []) {
            $this->warn('No se suman (cantidad en cero):');

            foreach ($parsed['skipped'] as $row) {
                $this->line('  Fila '.$row['line'].' '.$row['code'].' '.$row['description']);
            }
        }

        if ($plan['missing'] !== []) {
            $this->warn('No están en '.$branch['name'].' ('.count($plan['missing']).'):');

            foreach ($plan['missing'] as $row) {
                $this->line('  Fila '.$row['line'].' '.$row['code'].' '.$row['description'].' (cant. '.$row['quantity'].')');
            }
        }

        $units = array_sum(array_column($plan['items'], 'quantity'));
        $this->newLine();
        $this->info('Resumen: '.count($plan['items']).' productos, '.$units.' unidades a sumar · '.count($plan['missing']).' no encontrados · '.count($parsed['skipped']).' en cero.');

        $blocking = FarmadocInventoryAdjustmentImport::blockingIssues($parsed, $plan, (bool) $this->option('skip-missing'), 'use --skip-missing para sumar solo los que sí están');

        if ($blocking !== []) {
            return $this->failWith('No se puede aplicar todavía:', $blocking);
        }

        $hash = (string) hash_file('sha256', $file);
        $previous = FarmadocInventoryAdjustmentImport::previousAdjustment($hash);

        if ($previous !== null) {
            return $this->stop('Este mismo archivo ya se usó en el ajuste '.$previous->adjustment_number.' ('.FarmadocInventoryAdjustment::statusLabel($previous->status).'). No se suma dos veces. Si quedó «Enviando», reintente desde Operaciones → Ajustes de inventario.');
        }

        if (! $apply) {
            $this->info('Vista previa: no se envió nada. Para aplicar, repita con --apply --user=<correo>.');

            return self::SUCCESS;
        }

        if (! $this->confirm('¿Sumar '.$units.' unidades en '.count($plan['items']).' productos de '.$branch['name'].' con motivo «'.FarmadocInventoryAdjustmentReason::label($reason).'»?')) {
            $this->warn('Cancelado: no se envió nada.');

            return self::FAILURE;
        }

        try {
            $adjustment = FarmadocInventoryAdjustmentSubmitter::create(
                FarmadocInventoryAdjustmentImport::submitterLines($plan['items']),
                $snapshot['rows'],
                $branch,
                $reason,
                FarmadocInventoryAdjustmentImport::notesWithFingerprint($notes, $hash),
                $user,
            );
        } catch (FarmadocException $exception) {
            return $this->stop('Farmadoc no lo acepta: '.$exception->getMessage().' No se envió nada.');
        }

        $error = FarmadocInventoryAdjustmentSubmitter::send($adjustment, $adjustments);
        $adjustment->refresh();

        if ($adjustment->status === FarmadocInventoryAdjustment::STATUS_APPLIED) {
            $this->info('Ajuste '.$adjustment->adjustment_number.' aplicado: Farmadoc sumó '.$units.' unidades en '.count($plan['items']).' productos.');

            return self::SUCCESS;
        }

        if ($adjustment->status === FarmadocInventoryAdjustment::STATUS_REJECTED) {
            return $this->stop('Farmadoc rechazó el ajuste '.$adjustment->adjustment_number.' y no movió nada: '.$error);
        }

        return $this->stop('El ajuste '.$adjustment->adjustment_number.' quedó «Enviando» ('.$error.'). No lo repita con este comando: use «Reintentar envío» en Operaciones → Ajustes de inventario; Farmadoc no lo aplica dos veces.');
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
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
    }
}
