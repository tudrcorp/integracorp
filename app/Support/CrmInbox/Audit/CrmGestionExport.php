<?php

declare(strict_types=1);

namespace App\Support\CrmInbox\Audit;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;

/**
 * Excel del equipo y PDF de un analista para «Gestión de analistas».
 */
final class CrmGestionExport
{
    /**
     * @param  array<string, mixed>  $report
     */
    public static function xlsx(array $report, string $period, string $inbox): string
    {
        $path = tempnam(sys_get_temp_dir(), 'crm-gestion-');

        if ($path === false) {
            throw new RuntimeException('No se pudo preparar el archivo.');
        }

        $header = (new Style)->setFontBold()->setFontColor(Color::WHITE)->setBackgroundColor('052F60');
        $bold = (new Style)->setFontBold();
        $writer = new Writer(new Options);

        try {
            $writer->openToFile($path);
            $writer->getCurrentSheet()->setName('Gestión');
            $writer->addRow(Row::fromValues(['Gestión de analistas · Atención WhatsApp · '.$inbox.' · '.$period.' · generado '.Carbon::now()->timezone(CrmAuditCase::TIMEZONE)->format('d/m/Y h:i a')]));
            $writer->addRow(Row::fromValues([]));
            $writer->addRow(Row::fromValues(array_keys(self::line($report['team'] + ['id' => 0])), $header));

            foreach ($report['analysts'] as $analyst) {
                $writer->addRow(Row::fromValues(array_values(self::line($analyst))));
            }

            $writer->addRow(Row::fromValues(array_values(self::line($report['team'] + ['id' => 0])), $bold));

            $writer->addNewSheetAndMakeItCurrent()->setName('Derivaciones por área');
            $writer->addRow(Row::fromValues(['Analista', 'Área de destino', 'Casos derivados'], $header));

            foreach ($report['analysts'] as $analyst) {
                foreach ($analyst['moved_to'] as $area => $count) {
                    $writer->addRow(Row::fromValues([$analyst['name'], $area, $count]));
                }
            }

            $writer->addNewSheetAndMakeItCurrent()->setName('Resultados');
            $writer->addRow(Row::fromValues(['Analista', 'Resultado', 'Casos'], $header));

            foreach ($report['analysts'] as $analyst) {
                foreach ($analyst['outcomes'] as $label => $count) {
                    $writer->addRow(Row::fromValues([$analyst['name'], $label, $count]));
                }
            }

            $writer->close();

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * @param  array<string, mixed>  $analyst
     * @param  array<string, mixed>  $team
     * @param  array{items: list<array<string, mixed>>, more: bool}  $timeline
     */
    public static function analystPdf(array $analyst, array $team, array $timeline, string $period, string $inbox, string $viewer): string
    {
        $html = view('filament.crm.exports.gestion-analista-pdf', [
            'analyst' => $analyst,
            'team' => $team,
            'timeline' => $timeline,
            'period' => $period,
            'inbox' => $inbox,
            'viewer' => $viewer,
            'generatedAt' => Carbon::now()->timezone(CrmAuditCase::TIMEZONE)->format('d/m/Y h:i a'),
        ])->render();

        return Pdf::loadHTML($html)->setPaper('a4')->setOption('isFontSubsettingEnabled', true)->output();
    }

    /**
     * Una fila de la hoja (también la del equipo, que no tiene todos los campos).
     *
     * @param  array<string, mixed>  $row
     * @return array<string, int|float|string>
     */
    public static function line(array $row): array
    {
        $value = fn (string $key): int|float|string => $row[$key] ?? '';
        $hours = fn (string $key): float|string => isset($row[$key]) ? round(((int) $row[$key]) / 3600, 2) : '';
        $minutes = fn (string $key): float|string => isset($row[$key]) && $row[$key] !== null ? round(((int) $row[$key]) / 60, 1) : '';

        return [
            'Analista' => (string) $row['name'],
            'Atendidos' => $value('attended'),
            'Tomados' => $value('taken'),
            'Tomados desde el aviso' => $value('taken_from_alert'),
            'Recibidos por traspaso' => $value('relays_in'),
            'Asignados por supervisor' => $value('assigned_received'),
            'Derivados (total)' => $value('derived'),
            'Derivados a otra área' => $value('moved_out'),
            'Traspasados a compañeros' => $value('relays_out'),
            'Finalizados' => $value('finished'),
            'Devueltos al bot' => $value('released'),
            'Cerrados sin atender' => $value('closed'),
            'Cierres forzados' => $value('force_closed'),
            'Ganados' => $value('won'),
            'Conversión %' => $row['conversion'] ?? '',
            'Mensajes a clientes' => $value('messages'),
            'Archivos enviados' => $value('files_sent'),
            'Derivados a Farmadoc' => $value('farmadoc'),
            'Mensajes no entregados' => $value('failed'),
            'Recordatorios' => $value('follow_ups'),
            'Avisos mostrados' => $value('alerts_shown'),
            'Avisos pospuestos' => $value('alerts_snoozed'),
            'Avisos dejados pasar' => $value('alerts_missed'),
            'Avisos tomados %' => $row['alert_take_rate'] ?? '',
            'Reacción al aviso (min, mediana)' => $minutes('reaction_median'),
            '1.ª respuesta (min, mediana)' => $minutes('first_reply_median'),
            'Duración de atención (min, mediana)' => $minutes('handle_median'),
            'Horas disponible' => $hours('available_seconds'),
            'Horas ocupado' => $hours('busy_seconds'),
            'Horas ausente' => $hours('away_seconds'),
            'Horas conectado' => $hours('connected_seconds'),
            'Casos por hora conectada' => $row['per_hour'] ?? '',
        ];
    }
}
