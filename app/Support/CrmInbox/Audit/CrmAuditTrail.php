<?php

declare(strict_types=1);

namespace App\Support\CrmInbox\Audit;

use App\Models\CrmAuditEvent;
use App\Models\CrmHandoffEnvelope;
use App\Models\CrmHandoffMessage;
use App\Models\User;
use App\Support\CrmInbox\CrmOutgoingFile;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Bitácora de auditoría de Atención WhatsApp: escribe cada paso de un caso en `crm_audit_events`.
 *
 * Reglas:
 * - Se llama dentro de la misma transacción que el cambio del caso: no puede quedar un caso
 *   tomado, traspasado o finalizado sin su evento (si el evento falla, el cambio se revierte).
 * - Solo agrega. Nadie edita ni borra; {@see CrmAuditSealer} encadena las huellas.
 * - Los pasos que ocurren una sola vez llevan una clave única (`dedupe_key`), la misma que usa
 *   {@see CrmAuditReconciler}, así que reconstruir nunca duplica.
 * - Guarda el nombre del usuario en ese momento: si mañana se renombra, el expediente no cambia.
 */
final class CrmAuditTrail
{
    public const ARRIVED = 'llegada';

    public const ASSIGNED = 'asignado';

    public const MOVED = 'movido';

    public const TAKEN = 'tomado';

    public const RELAYED = 'traspasado';

    public const FOLLOW_UP_SET = 'recordatorio';

    public const FOLLOW_UP_CLEARED = 'recordatorio_quitado';

    public const RELEASED = 'devuelto_bot';

    public const FINISHED = 'finalizado';

    public const CLOSED = 'cerrado';

    public const MESSAGE = 'mensaje';

    public const MESSAGE_CHANGED = 'mensaje_modificado';

    public const MESSAGE_FAILED = 'envio_fallido';

    public const MESSAGE_DELETED = 'mensaje_borrado';

    /** Un analista dejó de ver el caso en la modal roja «cliente sin respuesta» (con razón). */
    public const ALERT_DISMISSED = 'aviso_descartado';

    /** Se le mostró al analista la modal «Llegó una conversación» con este caso (una vez por analista y tipo). */
    public const ALERT_SHOWN = 'aviso_mostrado';

    /** «Recordar en 1 min» en la modal de caso entrante o en la roja de espera. */
    public const ALERT_SNOOZED = 'aviso_pospuesto';

    /** «Ver en la bandeja» desde la modal: abrió el caso sin tomarlo. */
    public const ALERT_OPENED = 'aviso_abierto';

    /** Tomó el caso desde la modal de caso entrante. */
    public const ALERT_TAKEN = 'aviso_tomado';

    /** El analista derivó el caso a la Bandeja WhatsApp de Farmadoc (farmasysdoc). */
    public const FARMADOC_REFERRED = 'derivado_farmadoc';

    /**
     * Eventos de los avisos (modales): miden la reacción del analista, no cambian el caso.
     *
     * @var list<string>
     */
    public const ALERT_EVENTS = [self::ALERT_SHOWN, self::ALERT_SNOOZED, self::ALERT_OPENED, self::ALERT_TAKEN, self::ALERT_DISMISSED];

    public const SOURCE_LIVE = 'en_vivo';

    public const SOURCE_REBUILT = 'reconstruido';

    public const SOURCE_LATE = 'tardio';

    /**
     * @var array<string, string>
     */
    public const LABELS = [
        self::ARRIVED => 'Llegó a la bandeja',
        self::ASSIGNED => 'Asignado',
        self::MOVED => 'Pasado a otra área',
        self::TAKEN => 'Tomó el caso',
        self::RELAYED => 'Traspaso',
        self::FOLLOW_UP_SET => 'Recordatorio programado',
        self::FOLLOW_UP_CLEARED => 'Recordatorio quitado',
        self::RELEASED => 'Devuelto al bot',
        self::FINISHED => 'Finalizó la atención',
        self::CLOSED => 'Cerrado sin atender',
        self::MESSAGE => 'Mensaje',
        self::MESSAGE_CHANGED => 'Mensaje modificado',
        self::MESSAGE_FAILED => 'Mensaje no entregado',
        self::MESSAGE_DELETED => 'Mensaje borrado',
        self::ALERT_DISMISSED => 'Descartó el aviso de espera',
        self::ALERT_SHOWN => 'Se le mostró el aviso',
        self::ALERT_SNOOZED => 'Pospuso el aviso',
        self::ALERT_OPENED => 'Abrió el caso sin tomarlo',
        self::ALERT_TAKEN => 'Tomó el caso desde el aviso',
        self::FARMADOC_REFERRED => 'Derivado a Farmadoc',
    ];

    private static ?bool $ready = null;

    /**
     * @var array<int, string|null>
     */
    private static array $names = [];

    public static function ready(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }

        try {
            return self::$ready = Schema::hasTable('crm_audit_events');
        } catch (Throwable) {
            return false;
        }
    }

    public static function forgetSchema(): void
    {
        self::$ready = null;
        self::$names = [];
    }

    /**
     * Escribe un paso. Con `dedupe_key` repetida no hace nada (el paso ya estaba).
     *
     * @param  array<string, mixed>  $data
     */
    public static function record(
        CrmHandoffEnvelope|string $case,
        string $event,
        ?int $actorId,
        array $data = [],
        ?CarbonInterface $at = null,
        ?string $dedupeKey = null,
        ?int $messageId = null,
        string $source = self::SOURCE_LIVE,
        bool $sealSoon = true,
    ): void {
        if (! self::ready()) {
            return;
        }

        $handoffId = $case instanceof CrmHandoffEnvelope ? (string) $case->handoff_id : $case;
        $envelopeId = $case instanceof CrmHandoffEnvelope ? (int) $case->getKey() : null;

        if ($handoffId === '') {
            return;
        }

        $envelopeId ??= self::envelopeId($handoffId);
        $at ??= Carbon::now();

        if ($dedupeKey !== null && DB::table('crm_audit_events')->where('dedupe_key', $dedupeKey)->exists()) {
            return;
        }

        $row = [
            'handoff_id' => mb_substr($handoffId, 0, 32),
            'envelope_id' => $envelopeId,
            'event' => $event,
            'actor_id' => $actorId,
            'actor_name' => self::name($actorId),
            'message_id' => $messageId,
            'data' => self::encode($data),
            'occurred_at' => self::stamp($at),
            'source' => $source,
            'ip' => $source === self::SOURCE_LIVE ? self::ip() : null,
            'dedupe_key' => $dedupeKey,
            'created_at' => Carbon::now(),
        ];

        try {
            DB::table('crm_audit_events')->insert($row);
        } catch (UniqueConstraintViolationException $exception) {
            if ($dedupeKey === null) {
                throw $exception;
            }

            return;
        }

        if ($sealSoon) {
            CrmAuditSealer::sealSoon();
        }
    }

    /**
     * Fecha con microsegundos en la zona de la app: así se guarda y así entra en la huella.
     */
    public static function stamp(CarbonInterface $at): string
    {
        return Carbon::instance($at)->timezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s.u');
    }

    /**
     * JSON estable: el mismo arreglo da siempre el mismo texto (entra en la huella tal cual se guarda).
     *
     * @param  array<string, mixed>  $data
     */
    public static function encode(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Copia completa del mensaje para el respaldo: si luego se altera en la bandeja, la bitácora conserva el original.
     *
     * @return array<string, mixed>
     */
    public static function messageData(CrmHandoffMessage $message): array
    {
        $body = (string) $message->body;
        $meta = is_array($message->meta) ? $message->meta : [];

        $data = [
            'direction' => (string) $message->direction,
            'kind' => (string) ($message->kind ?? 'message'),
            'status' => (string) ($message->status ?? ''),
            'user_id' => $message->user_id !== null ? (int) $message->user_id : null,
            'body' => $body,
            'body_sha256' => hash('sha256', $body),
            'message_ref' => (string) $message->message_id,
            'provider_message_id' => $message->provider_message_id !== null ? (string) $message->provider_message_id : null,
            'attachment_id' => isset($meta['attachment_id']) ? (int) $meta['attachment_id'] : null,
            'phone' => (string) $message->phone,
        ];

        if (CrmOutgoingFile::isUpload($meta)) {
            $data['file'] = [
                'name' => (string) ($meta['filename'] ?? ''),
                'mime' => (string) ($meta['mime'] ?? ''),
                'size' => (int) ($meta['size'] ?? 0),
                'sha256' => (string) ($meta['sha256'] ?? ''),
            ];
        }

        return $data;
    }

    public static function messageKey(int $messageId): string
    {
        return 'msg:'.$messageId;
    }

    public static function envelopeKey(int $envelopeId, string $event, ?CarbonInterface $at = null): string
    {
        return 'env:'.$envelopeId.':'.$event.($at !== null ? ':'.$at->getTimestamp() : '');
    }

    /**
     * Actor del mensaje: el analista que lo envió. Los del cliente no tienen usuario.
     */
    public static function messageActor(CrmHandoffMessage $message): ?int
    {
        return $message->direction === 'out' && $message->user_id !== null ? (int) $message->user_id : null;
    }

    public static function name(?int $userId): ?string
    {
        if ($userId === null) {
            return null;
        }

        if (! array_key_exists($userId, self::$names)) {
            $name = User::query()->whereKey($userId)->value('name');
            self::$names[$userId] = $name !== null ? mb_substr((string) $name, 0, 255) : null;
        }

        return self::$names[$userId];
    }

    private static function envelopeId(string $handoffId): ?int
    {
        $id = CrmHandoffEnvelope::query()->where('handoff_id', $handoffId)->value('id');

        return $id !== null ? (int) $id : null;
    }

    private static function ip(): ?string
    {
        if (app()->runningInConsole()) {
            return null;
        }

        try {
            $ip = request()->ip();
        } catch (Throwable) {
            return null;
        }

        return $ip !== null ? mb_substr($ip, 0, 45) : null;
    }
}
