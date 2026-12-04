<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Renovations\StaleRenovations;
use App\Support\SecurityAudit;
use Illuminate\Console\Command;

/**
 * Anula las propuestas de renovación que ya no valen (afiliación excluida, dada de baja, borrada o
 * con otra fecha de renovación). Sin `--aplicar` solo muestra la lista. Nunca borra.
 * La corrida diaria de renovaciones hace lo mismo cada mañana.
 */
class AnnulStaleRenovationsCommand extends Command
{
    protected $signature = 'renovations:annul-stale {--aplicar : Anula las propuestas listadas (sin esto solo muestra)}';

    protected $description = 'Anula las propuestas de renovación de afiliaciones que ya no están ACTIVA o cuya fecha cambió';

    public function handle(): int
    {
        $rows = StaleRenovations::find();

        if ($rows === []) {
            $this->info('No hay propuestas de renovación por anular.');

            return self::SUCCESS;
        }

        $this->table(
            ['Tipo', 'Afiliación', 'Fecha renovación', 'Estatus propuesta', 'Estatus afiliación', 'Motivo'],
            array_map(fn (array $row): array => [$row['type'], $row['code'], $row['date_renewal'], $row['status'], $row['affiliation_status'], $row['reason']], $rows),
        );

        if (! $this->option('aplicar')) {
            $this->warn(count($rows).' propuesta(s) por anular. Vuelva a correr con --aplicar para anularlas (no se borran).');

            return self::SUCCESS;
        }

        $result = StaleRenovations::annul(null, 'SISTEMA (corrección de renovaciones)');

        SecurityAudit::log('AUDIT_RENOVATIONS_STALE_ANNULLED', 'console.renovations-annul-stale', [
            'individual' => $result[StaleRenovations::INDIVIDUAL],
            'corporate' => $result[StaleRenovations::CORPORATE],
            'ids' => array_map(fn (array $row): string => $row['type'].':'.$row['id'], $result['rows']),
        ]);

        $this->info('Anuladas: '.$result[StaleRenovations::INDIVIDUAL].' individuales y '.$result[StaleRenovations::CORPORATE].' corporativas.');

        return self::SUCCESS;
    }
}
