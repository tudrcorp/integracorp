<?php

declare(strict_types=1);

namespace App\Support\CrmInbox\Audit;

use App\Models\CrmAuditDocument;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Throwable;

/**
 * Documentos de Auditoría WhatsApp: expediente de un caso (PDF), reporte de un analista (PDF) y
 * reporte del periodo (Excel). Todos llevan el código de verificación del documento emitido.
 */
final class CrmAuditExport
{
    /**
     * @param  array<string, mixed>  $case
     */
    public static function casePdf(array $case, CrmAuditDocument $document): string
    {
        $html = view('filament.crm.exports.audit-case-pdf', [
            'case' => $case,
            'document' => $document,
            'generatedAt' => Carbon::now()->timezone(CrmAuditCase::TIMEZONE)->format('d/m/Y h:i a'),
        ])->render();

        return Pdf::loadHTML($html)->setPaper('a4')->setOption('isFontSubsettingEnabled', true)->output();
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>  $analyst
     * @param  list<array<string, mixed>>  $cases
     */
    public static function analystPdf(array $report, array $analyst, array $cases, CrmAuditDocument $document): string
    {
        $html = view('filament.crm.exports.audit-analyst-pdf', [
            'report' => $report,
            'analyst' => $analyst,
            'cases' => $cases,
            'rows' => self::comparison($analyst, $report['team'], $report['averages']),
            'document' => $document,
            'period' => self::period($report),
            'generatedAt' => Carbon::now()->timezone(CrmAuditCase::TIMEZONE)->format('d/m/Y h:i a'),
        ])->render();

        return Pdf::loadHTML($html)->setPaper('a4')->setOption('isFontSubsettingEnabled', true)->output();
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public static function periodXlsx(array $report, CrmAuditDocument $document, ?int $excludeUserId): string
    {
        $path = tempnam(sys_get_temp_dir(), 'crm-audit-');

        if ($path === false) {
            throw new RuntimeException('No se pudo preparar el archivo.');
        }

        $header = (new Style)->setFontBold()->setFontColor(Color::WHITE)->setBackgroundColor('052F60');
        $writer = new Writer(new Options);

        try {
            $writer->openToFile($path);
            $writer->getCurrentSheet()->setName('Analistas');
            $writer->addRow(Row::fromValues(['Auditoría WhatsApp · Negocios · '.self::period($report).' · Documento '.$document->code]));
            $writer->addRow(Row::fromValues([]));
            $writer->addRow(Row::fromValues(array_keys(self::analystLine($report['team'])), $header));

            foreach ($report['analysts'] as $analyst) {
                $writer->addRow(Row::fromValues(array_values(self::analystLine($analyst))));
            }

            $writer->addRow(Row::fromValues(array_values(self::analystLine($report['team']))));

            $writer->addNewSheetAndMakeItCurrent()->setName('Casos');
            $writer->addRow(Row::fromValues(['Analista', 'Caso', 'Cliente', 'Teléfono', 'Área', 'Cómo lo recibió', 'Desde', 'Hasta', 'Cómo terminó su tramo', 'Duración', 'Espera hasta tomarlo', 'Resultado del caso', 'Mensajes del cliente', 'Respuestas del analista', 'Quedó sin respuesta', 'Datos reconstruidos'], $header));

            foreach ($report['cases'] as $userId => $cases) {
                if ($excludeUserId !== null && (int) $userId === $excludeUserId) {
                    continue;
                }

                $name = $report['analysts'][$userId]['name'] ?? CrmAuditTrail::name((int) $userId) ?? 'Usuario #'.$userId;

                foreach ($cases as $case) {
                    $writer->addRow(Row::fromValues([
                        $name, $case['handoff_id'], $case['client'], $case['phone'], $case['area'], $case['via'],
                        $case['from_label'], $case['to_label'], $case['end'], $case['duration'], $case['waited'], $case['outcome'],
                        $case['customer_messages'], $case['human_messages'], $case['unanswered'] ? 'Sí' : 'No', $case['rebuilt'] ? 'Sí' : 'No',
                    ]));
                }
            }

            $writer->addNewSheetAndMakeItCurrent()->setName('Resultados');
            $writer->addRow(Row::fromValues(['Analista', 'Resultado', 'Casos'], $header));

            foreach ($report['analysts'] as $analyst) {
                foreach ($analyst['outcomes'] as $outcome) {
                    $writer->addRow(Row::fromValues([$analyst['name'], $outcome['label'], $outcome['total']]));
                }
            }

            $writer->addNewSheetAndMakeItCurrent()->setName('Cómo se calcula');

            foreach (self::methodology((int) $report['late_minutes']) as $line) {
                $writer->addRow(Row::fromValues($line));
            }

            $writer->close();
            $bytes = file_get_contents($path);

            if ($bytes === false || $bytes === '') {
                throw new RuntimeException('No se pudo leer el archivo generado.');
            }

            return $bytes;
        } catch (Throwable $exception) {
            try {
                $writer->close();
            } catch (Throwable) {
            }

            throw $exception;
        } finally {
            @unlink($path);
        }
    }

    /**
     * @param  array<string, mixed>  $analyst
     * @return array<string, string|int>
     */
    public static function analystLine(array $analyst): array
    {
        return [
            'Analista' => (string) $analyst['name'],
            'Casos tomados' => $analyst['taken'],
            'Traspasos recibidos' => $analyst['relays_in'],
            'Traspasos entregados' => $analyst['relays_out'],
            'Finalizados' => $analyst['finished'],
            'Devueltos al bot' => $analyst['released'],
            'Espera hasta tomar (mediana)' => CrmAuditCase::duration($analyst['wait_take_median']),
            'Primera respuesta (mediana)' => CrmAuditCase::duration($analyst['first_reply_median']),
            'Primera respuesta tardía' => $analyst['late_first'],
            'Tiempo de respuesta (mediana)' => CrmAuditCase::duration($analyst['response_median']),
            'Tiempo de respuesta (90 %)' => CrmAuditCase::duration($analyst['response_p90']),
            'Mensajes del cliente sin respuesta' => $analyst['unanswered'],
            '% de mensajes respondidos' => $analyst['answer_rate'] !== null ? $analyst['answer_rate'].' %' : '—',
            'Duración de la atención (mediana)' => CrmAuditCase::duration($analyst['handle_median']),
            'Respuestas enviadas' => $analyst['human_messages'],
            'Cotizaciones' => $analyst['quotes'],
            'Documentos' => $analyst['documents'],
            'Notas internas' => $analyst['notes'],
            'Mensajes no entregados' => $analyst['failed'],
            'Recordatorios' => $analyst['follow_ups'],
            'Ventas' => $analyst['won'],
            'Conversión' => $analyst['conversion'] !== null ? $analyst['conversion'].' %' : '—',
            'Cerrados sin resultado' => $analyst['without_outcome'],
        ];
    }

    /**
     * Fila por métrica: analista, promedio por analista y total del equipo. `better` dice hacia
     * dónde es mejor, para marcar en el documento lo que está por encima o por debajo del promedio.
     *
     * @param  array<string, mixed>  $analyst
     * @param  array<string, mixed>  $team
     * @param  array<string, float|int|null>  $averages
     * @return list<array{label: string, value: string, average: string, team: string, tone: string, help: string}>
     */
    public static function comparison(array $analyst, array $team, array $averages): array
    {
        $metrics = [
            ['taken', 'Casos tomados', 'count', 'up', 'Casos que tomó de la bandeja en el periodo.'],
            ['relays_in', 'Traspasos recibidos', 'count', 'none', 'Casos que le pasaron otros analistas o el supervisor.'],
            ['relays_out', 'Traspasos entregados', 'count', 'none', 'Casos que pasó a otra persona sin terminarlos.'],
            ['finished', 'Atenciones finalizadas', 'count', 'up', 'Casos que cerró con el botón Finalizar.'],
            ['released', 'Devueltos al bot', 'count', 'none', 'Casos que devolvió al bot Sol.'],
            ['wait_take_median', 'Espera hasta tomar (mediana)', 'time', 'down', 'Desde que el caso llega a la bandeja hasta que lo toma.'],
            ['first_reply_median', 'Primera respuesta (mediana)', 'time', 'down', 'Desde que toma el caso hasta su primer mensaje al cliente.'],
            ['late_first', 'Primeras respuestas tardías', 'count', 'down', 'Primera respuesta después del tiempo límite de la bandeja.'],
            ['response_median', 'Tiempo de respuesta (mediana)', 'time', 'down', 'Desde que el cliente escribe hasta que le responden, mientras el caso es suyo.'],
            ['unanswered', 'Mensajes del cliente sin respuesta', 'count', 'down', 'El cliente escribió y el tramo terminó (o pasó el tiempo límite) sin respuesta.'],
            ['answer_rate', '% de mensajes respondidos', 'percent', 'up', 'Mensajes del cliente respondidos sobre el total que recibió.'],
            ['handle_median', 'Duración de la atención (mediana)', 'time', 'none', 'Desde que tiene el caso hasta que lo entrega, devuelve o finaliza.'],
            ['human_messages', 'Respuestas enviadas', 'count', 'none', 'Mensajes, cotizaciones y documentos enviados al cliente.'],
            ['failed', 'Mensajes no entregados', 'count', 'down', 'Mensajes que WhatsApp no confirmó.'],
            ['conversion', 'Conversión a venta', 'percent', 'up', 'Ventas sobre los casos que cerró con resultado.'],
        ];

        $rows = [];

        foreach ($metrics as [$key, $label, $type, $better, $help]) {
            $value = $analyst[$key] ?? null;
            $average = $averages[$key] ?? null;
            $tone = 'none';

            if ($better !== 'none' && $value !== null && $average !== null && (float) $average > 0) {
                $ratio = (float) $value / (float) $average;
                $tone = match (true) {
                    $better === 'up' && $ratio >= 1.15, $better === 'down' && $ratio <= 0.85 => 'ok',
                    $better === 'up' && $ratio <= 0.85, $better === 'down' && $ratio >= 1.15 => 'bad',
                    default => 'none',
                };
            }

            $rows[] = [
                'label' => $label,
                'value' => self::format($value, $type),
                'average' => self::format($average, $type),
                'team' => self::format($team[$key] ?? null, $type),
                'tone' => $tone,
                'help' => $help,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public static function period(array $report): string
    {
        $from = Carbon::createFromTimestamp((int) $report['from'])->timezone(CrmAuditCase::TIMEZONE)->format('d/m/Y');
        $to = Carbon::createFromTimestamp((int) $report['to'])->timezone(CrmAuditCase::TIMEZONE)->format('d/m/Y');

        return $from === $to ? $from : $from.' al '.$to;
    }

    /**
     * @return list<list<string>>
     */
    public static function methodology(int $lateMinutes): array
    {
        return [
            ['Origen de los datos', 'Bitácora de auditoría de Atención WhatsApp: cada paso queda registrado en el momento, con usuario, hora e IP, y sellado con una huella encadenada.'],
            ['Toma, traspaso, finalización, devolución', 'Se atribuyen a quien hizo el paso, en la fecha en que lo hizo.'],
            ['Espera hasta tomar', 'Desde que el caso llega a la bandeja hasta que alguien lo toma. Se atribuye a quien lo tomó.'],
            ['Primera respuesta', 'Desde que toma el caso hasta su primer mensaje al cliente. Tardía si supera '.$lateMinutes.' minutos.'],
            ['Tiempo de respuesta', 'Desde el primer mensaje del cliente sin contestar hasta la siguiente respuesta. Se atribuye a quien tenía el caso.'],
            ['Mensaje sin respuesta', 'El cliente escribió y el tramo del analista terminó, o pasaron más de '.$lateMinutes.' minutos, sin respuesta.'],
            ['Duración de la atención', 'Cada tramo: desde que tiene el caso hasta que lo entrega, lo devuelve o lo finaliza.'],
            ['Promedio por analista', 'Promedio de los valores de cada analista del periodo: la referencia para comparar a una persona con sus pares.'],
            ['Datos reconstruidos', 'Casos anteriores a la auditoría: se reconstruyeron con lo que la bandeja tenía. Sus traspasos no quedaron registrados.'],
        ];
    }

    private static function format(mixed $value, string $type): string
    {
        if ($value === null) {
            return '—';
        }

        return match ($type) {
            'time' => CrmAuditCase::duration((int) round((float) $value)),
            'percent' => rtrim(rtrim(number_format((float) $value, 1, ',', '.'), '0'), ',').' %',
            default => rtrim(rtrim(number_format((float) $value, 1, ',', '.'), '0'), ','),
        };
    }
}
