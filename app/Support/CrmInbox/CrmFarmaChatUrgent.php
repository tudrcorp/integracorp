<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use App\Jobs\NotifyCrmHandoffJob;
use App\Models\CrmHandoffEnvelope;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Urgente nocturno que llega desde FarmaChat (farmasysdoc): el paciente escribió al número de FarmaChat fuera de
 * horario y eligió «Necesito el medicamento con urgencia». Lo atiende el analista de guardia de MediChat en la
 * bandeja de Operaciones, que le escribe por la línea de pacientes (sol2); el bot queda en silencio para ese número.
 *
 * Idempotente: el número del caso sale de la referencia de FarmaChat (empieza en 8, 16 cifras, fuera de la
 * numeración del bot y de los chats abiertos desde la ficha, que empiezan en 9). Un reintento devuelve el mismo caso.
 */
final class CrmFarmaChatUrgent
{
    public const AREA = 'operaciones';

    public const ORIGIN = 'farmachat';

    public const MOTIVO = 'URGENTE · Medicamentos desde FarmaChat (guardia nocturna)';

    /**
     * @param  array{reference: string, phone: string, name?: string|null, document_number?: string|null, summary?: string|null, conversation_id?: int|string|null}  $data
     * @return array{ok: true, handoff_id: string, existing: bool, line: string}|array{ok: false, reason: string, message: string, status: int}
     */
    public static function receive(array $data): array
    {
        $number = CrmEvolutionLines::normalizePhone((string) $data['phone']);

        if ($number === null) {
            return self::fail('phone', 'El teléfono del paciente no es válido.', 422);
        }

        $line = CrmPatientChat::line();

        if ($line === null) {
            return self::fail('line', 'IntegraCorp no tiene configurada la línea de pacientes (CRM_PATIENT_CHAT_LINE).', 503);
        }

        $handoffId = self::handoffId((string) $data['reference']);
        $lock = self::phoneLock($number);

        try {
            $same = CrmHandoffEnvelope::query()->where('handoff_id', $handoffId)->first();

            if ($same !== null) {
                return ['ok' => true, 'handoff_id' => $handoffId, 'existing' => true, 'line' => $line];
            }

            $open = CrmHandoffDuplicate::openFor($number);

            if ($open !== null) {
                Log::info('CRM FarmaChat: el paciente ya tenía un caso abierto; se usa ese', ['handoff_id' => $open->handoff_id, 'reference' => $data['reference']]);

                return ['ok' => true, 'handoff_id' => (string) $open->handoff_id, 'existing' => true, 'line' => $line];
            }

            $state = CrmEvolutionLines::connectionState($line);

            if ($state['state'] !== CrmEvolutionLines::STATE_OPEN) {
                return self::fail('line_down', 'La línea '.$line.' de MediChat no está conectada.', 503);
            }

            $silenced = CrmHandoffTakeover::silenceBot($number, self::MOTIVO, $line);

            if ($silenced['ok'] !== true) {
                return self::fail('bot_'.$silenced['reason'], 'El bot de MediChat no confirmó el silencio para este número.', 502);
            }

            try {
                self::create($data, $handoffId, $number, $line);
            } catch (Throwable $exception) {
                Log::error('CRM FarmaChat: el bot quedó en silencio pero no se pudo crear el caso urgente', [
                    'reference' => $data['reference'],
                    'error' => $exception->getMessage(),
                ]);

                return self::fail('store', 'No se pudo crear el caso en IntegraCorp.', 500);
            }
        } finally {
            $lock?->release();
        }

        CrmInboxPulse::bump();
        NotifyCrmHandoffJob::dispatch($handoffId);

        return ['ok' => true, 'handoff_id' => $handoffId, 'existing' => false, 'line' => $line];
    }

    /**
     * «8» + 15 cifras derivadas de la referencia: el mismo urgente siempre cae en el mismo caso.
     */
    public static function handoffId(string $reference): string
    {
        $number = (int) hexdec(substr(hash('sha256', 'farmachat|'.trim($reference)), 0, 13));

        return '8'.str_pad((string) ($number % 1_000_000_000_000_000), 15, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array{reference: string, name?: string|null, document_number?: string|null, summary?: string|null, conversation_id?: int|string|null}  $data
     */
    private static function create(array $data, string $handoffId, string $number, string $line): CrmHandoffEnvelope
    {
        return DB::transaction(static function () use ($data, $handoffId, $number, $line): CrmHandoffEnvelope {
            $name = trim((string) ($data['name'] ?? ''));
            $document = trim((string) ($data['document_number'] ?? ''));
            $summary = trim((string) ($data['summary'] ?? ''));

            return CrmHandoffEnvelope::query()->create([
                'handoff_id' => $handoffId,
                'phone' => $number,
                'area' => self::AREA,
                'motivo' => self::MOTIVO,
                'payload' => [
                    'handoff_id' => $handoffId,
                    'phone' => $number,
                    'phone_number_id' => $line,
                    'area' => self::AREA,
                    'motivo' => self::MOTIVO,
                    'name' => $name !== '' ? $name : null,
                    'necesidad' => trim(implode("\n", array_filter([
                        'Urgente nocturno desde FarmaChat (0424-1289555): el paciente necesita el medicamento con urgencia.',
                        'Escríbale por este chat: le sale desde la línea '.$line.' de MediChat, como se le avisó.',
                        $document !== '' ? 'Cédula del titular: '.$document : null,
                        $summary !== '' ? $summary : null,
                    ]))),
                    'prioridad' => 'urgente',
                    'origen' => self::ORIGIN,
                    'farmachat' => [
                        'reference' => (string) $data['reference'],
                        'conversation_id' => is_numeric($data['conversation_id'] ?? null) ? (int) $data['conversation_id'] : null,
                    ],
                ],
                'accepted_at' => now(),
            ]);
        });
    }

    /**
     * El mismo candado que la llegada de derivaciones del bot y que «Chatear»: no quedan dos casos del mismo número.
     */
    private static function phoneLock(string $phone): ?Lock
    {
        try {
            $lock = Cache::store(CrmHandoffIngress::resolveCacheStore(
                config('crm-inbox.cache_store'),
                app()->runningUnitTests() || app()->environment('local'),
            ))->lock('crm-envelope-phone:'.$phone, 15);

            return $lock->block(10) ? $lock : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{ok: false, reason: string, message: string, status: int}
     */
    private static function fail(string $reason, string $message, int $status): array
    {
        return ['ok' => false, 'reason' => $reason, 'message' => $message, 'status' => $status];
    }
}
