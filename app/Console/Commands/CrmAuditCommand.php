<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\CrmInbox\Audit\CrmAuditReconciler;
use App\Support\CrmInbox\Audit\CrmAuditSealer;
use App\Support\SecurityAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Auditoría de Atención WhatsApp.
 *
 * - Sin opciones: completa la bitácora con lo de las últimas 48 horas que falte y sella lo pendiente
 *   (lo corre el programador cada cinco minutos).
 * - `--todo`: reconstruye todos los casos (instalación inicial).
 * - `--verificar`: revisa la cadena completa y avisa si hay registros alterados o borrados.
 */
class CrmAuditCommand extends Command
{
    protected $signature = 'crm-inbox:audit {--todo : Reconstruye todos los casos, no solo las últimas 48 horas} {--verificar : Verifica la cadena completa de huellas}';

    protected $description = 'Completa, sella y verifica la bitácora de auditoría de Atención WhatsApp';

    public function handle(): int
    {
        if ($this->option('verificar')) {
            CrmAuditSealer::seal();
            $result = CrmAuditSealer::verify();

            SecurityAudit::log('AUDIT_CRM_CHAIN_VERIFIED', 'console.crm-inbox-audit', ['ok' => $result['ok'], 'checked' => $result['checked'], 'problems' => count($result['problems'])]);

            if ($result['ok']) {
                $this->info('Bitácora íntegra: '.$result['checked'].' registros verificados.');

                return self::SUCCESS;
            }

            $this->error('La bitácora tiene registros alterados o borrados:');

            foreach ($result['problems'] as $problem) {
                $this->line(' - '.$problem['reason']);
            }

            return self::FAILURE;
        }

        $added = CrmAuditReconciler::run($this->option('todo') ? null : Carbon::now()->subHours(48));
        $sealed = CrmAuditSealer::seal(100000);

        $this->info('Eventos agregados: '.$added['envelopes'].' de casos y '.$added['messages'].' de mensajes. Sellados: '.$sealed.'.');

        return self::SUCCESS;
    }
}
