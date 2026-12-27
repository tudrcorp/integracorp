<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use App\Models\CrmHandoffEnvelope;
use App\Models\TelemedicinePatient;
use App\Models\User;
use App\Support\CrmInbox\Audit\CrmAuditTrail;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * «Chatear» desde la ficha del paciente: el analista de Operaciones abre la conversación por WhatsApp.
 *
 * No hay derivación del bot: el caso nace en la bandeja de Operaciones ya tomado por quien lo abre, el
 * bot queda en silencio para ese número y sabe por qué línea salen las respuestas. Si la persona ya
 * tiene un caso abierto no se crea otro: se lleva al analista a ese caso.
 *
 * El número del caso empieza en 9 y tiene 16 cifras: queda fuera de la numeración del bot (que cuenta
 * desde 1) y cumple el formato que la bandeja acepta (solo dígitos, hasta 18).
 */
final class CrmPatientChat
{
    public const AREA = 'operaciones';

    public const ORIGIN = 'ficha_paciente';

    public const MOTIVO = 'Chat iniciado desde la ficha del paciente';

    /**
     * Línea por la que se le escribe al paciente (y a la que él responde): siempre la configurada
     * (CRM_PATIENT_CHAT_LINE, sol2). Null si no es una línea del bot.
     */
    public static function line(): ?string
    {
        $line = mb_strtolower(trim((string) config('crm-inbox.patient_chat.line', 'sol2')));

        return $line !== '' && in_array($line, CrmEvolutionLines::botInstances(), true) ? $line : null;
    }

    /**
     * Teléfonos del paciente en formato internacional (58…), sin repetir: primero el suyo, luego el de contacto.
     *
     * @return list<string>
     */
    public static function phonesFor(TelemedicinePatient $patient): array
    {
        $phones = [];

        foreach ([$patient->phone, $patient->phone_contact] as $raw) {
            $number = is_scalar($raw) ? CrmEvolutionLines::normalizePhone((string) $raw) : null;

            if ($number !== null && ! in_array($number, $phones, true)) {
                $phones[] = $number;
            }
        }

        return $phones;
    }

    /**
     * Caso abierto (sin devolver al bot ni cerrar) de cualquiera de los teléfonos del paciente.
     */
    public static function openCaseFor(TelemedicinePatient $patient): ?CrmHandoffEnvelope
    {
        $phones = self::phonesFor($patient);

        return $phones === [] ? null : self::openCase($phones);
    }

    public static function visibleInOperations(CrmHandoffEnvelope $envelope): bool
    {
        return in_array((string) $envelope->area, CrmInboxAreas::forPanel('operations'), true);
    }

    /**
     * @return array{ok: true, handoff_id: string, existing: bool, visible: bool, area: string, taken_by: ?string}|array{ok: false, reason: string, message: string}
     */
    public static function start(TelemedicinePatient $patient, User $user, string $phone): array
    {
        $number = CrmEvolutionLines::normalizePhone($phone);

        if ($number === null) {
            return self::fail('phone', 'El número no es válido. Escríbelo como 04121234567 o 584121234567.');
        }

        $line = self::line();

        if ($line === null) {
            return self::fail('line', 'No está configurada la línea para escribirles a los pacientes (CRM_PATIENT_CHAT_LINE). Avisa a sistemas.');
        }

        $lock = self::phoneLock($number);

        try {
            $open = self::openCase([$number]);

            if ($open !== null) {
                return self::existing($open);
            }

            $userId = (int) $user->getKey();

            if (CrmHandoffTakeover::atCapacity($userId)) {
                return self::fail('cap', 'Ya tienes '.CrmHandoffTakeover::capacity().' casos en atención. Cierra o devuelve uno antes de abrir otro chat.');
            }

            $state = CrmEvolutionLines::connectionState($line);

            if ($state['state'] !== CrmEvolutionLines::STATE_OPEN) {
                return self::fail('line_down', 'La línea '.$line.' no está conectada: '.mb_strtolower(mb_substr($state['detail'], 0, 1)).mb_substr($state['detail'], 1).' No se puede escribirle al paciente hasta que vuelva a conectarse: avisa a quien administra los números de WhatsApp.');
            }

            $silenced = CrmHandoffTakeover::silenceBot($number, self::MOTIVO, $line);

            if ($silenced['ok'] !== true) {
                return self::fail($silenced['reason'], match ($silenced['reason']) {
                    'unconfigured' => 'La conexión con el bot no está configurada en IntegraCorp. Avisa a sistemas.',
                    default => 'El bot no confirmó. No se abrió el chat para no contestarle dos veces al paciente. Intenta de nuevo en un momento.',
                });
            }

            try {
                $envelope = self::create($patient, $user, $number, $line);
            } catch (Throwable $exception) {
                Log::error('CRM chat con paciente: el bot quedó en silencio pero no se pudo crear el caso', [
                    'patient_id' => $patient->getKey(),
                    'error' => $exception->getMessage(),
                ]);

                return self::fail('store', 'No se pudo abrir el chat. Intenta de nuevo; si se repite, avisa a sistemas.');
            }
        } finally {
            $lock?->release();
        }

        CrmInboxPulse::bump();

        return [
            'ok' => true,
            'handoff_id' => (string) $envelope->handoff_id,
            'existing' => false,
            'visible' => true,
            'area' => self::AREA,
            'taken_by' => (string) $user->name,
        ];
    }

    private static function create(TelemedicinePatient $patient, User $user, string $number, string $line): CrmHandoffEnvelope
    {
        return DB::transaction(static function () use ($patient, $user, $number, $line): CrmHandoffEnvelope {
            $now = now();
            $userId = (int) $user->getKey();
            $name = trim((string) $patient->full_name);
            $document = trim((string) $patient->nro_identificacion);
            $handoffId = self::newHandoffId();

            $envelope = CrmHandoffEnvelope::query()->create([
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
                    'necesidad' => trim($user->name.' abrió la conversación desde la ficha del paciente'.($document !== '' ? ' (cédula '.$document.')' : '').'.'),
                    'origen' => self::ORIGIN,
                    'paciente' => [
                        'id' => (int) $patient->getKey(),
                        'nombre' => $name !== '' ? $name : null,
                        'cedula' => $document !== '' ? $document : null,
                    ],
                    'iniciado_por' => ['id' => $userId, 'nombre' => (string) $user->name],
                ],
                'accepted_at' => $now,
                'taken_at' => $now,
                'taken_by' => $userId,
            ]);

            CrmAuditTrail::record($envelope, CrmAuditTrail::TAKEN, $userId, [
                'area' => self::AREA,
                'origen' => self::ORIGIN,
                'linea' => $line,
                'assigned_to' => null,
            ], $now, CrmAuditTrail::envelopeKey((int) $envelope->getKey(), CrmAuditTrail::TAKEN));

            return $envelope;
        });
    }

    /**
     * @param  list<string>  $phones
     */
    private static function openCase(array $phones): ?CrmHandoffEnvelope
    {
        return CrmHandoffEnvelope::query()
            ->whereIn('phone', $phones)
            ->whereNull('released_at')
            ->whereNull('closed_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Lo que necesita la ficha para llevar al analista a un caso que ya estaba abierto.
     *
     * @return array{ok: true, handoff_id: string, existing: true, visible: bool, area: string, taken_by: ?string}
     */
    public static function existing(CrmHandoffEnvelope $open): array
    {
        $takenBy = $open->taken_at !== null && is_numeric($open->taken_by)
            ? User::query()->whereKey((int) $open->taken_by)->value('name')
            : null;

        return [
            'ok' => true,
            'handoff_id' => (string) $open->handoff_id,
            'existing' => true,
            'visible' => self::visibleInOperations($open),
            'area' => (string) $open->area,
            'taken_by' => is_string($takenBy) ? $takenBy : null,
        ];
    }

    private static function newHandoffId(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $id = '9'.str_pad((string) random_int(0, 999_999_999_999_999), 15, '0', STR_PAD_LEFT);

            if (! CrmHandoffEnvelope::query()->where('handoff_id', $id)->exists()) {
                return $id;
            }
        }

        throw new RuntimeException('No se pudo generar un número de caso libre.');
    }

    /**
     * El mismo candado que usa la llegada de derivaciones del bot: si el paciente escribe justo cuando el
     * analista abre el chat, uno espera al otro y no quedan dos casos.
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
     * @return array{ok: false, reason: string, message: string}
     */
    private static function fail(string $reason, string $message): array
    {
        return ['ok' => false, 'reason' => $reason, 'message' => $message];
    }
}
