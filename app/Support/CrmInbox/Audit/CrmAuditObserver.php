<?php

declare(strict_types=1);

namespace App\Support\CrmInbox\Audit;

use App\Models\CrmHandoffEnvelope;
use App\Models\CrmHandoffMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Engancha la bitácora a los modelos de la bandeja: la llegada de cada caso y cada mensaje
 * (con copia completa del texto), y cualquier cambio o borrado posterior de un mensaje.
 * Corre en la misma transacción que guarda el modelo.
 */
final class CrmAuditObserver
{
    public static function envelopeCreated(CrmHandoffEnvelope $envelope): void
    {
        $payload = is_array($envelope->payload) ? $envelope->payload : [];

        CrmAuditTrail::record($envelope, CrmAuditTrail::ARRIVED, null, [
            'area' => $envelope->area,
            'motivo' => $envelope->motivo,
            'phone' => $envelope->phone,
            'payload_sha256' => hash('sha256', CrmAuditTrail::encode($payload)),
            'payload' => $payload,
        ], $envelope->accepted_at ?? Carbon::now(), CrmAuditTrail::envelopeKey((int) $envelope->getKey(), CrmAuditTrail::ARRIVED));
    }

    public static function envelopeDeleted(CrmHandoffEnvelope $envelope): void
    {
        $actor = Auth::id();

        CrmAuditTrail::record((string) $envelope->handoff_id, 'caso_borrado', $actor !== null ? (int) $actor : null, [
            'snapshot' => $envelope->attributesToArray(),
        ]);
    }

    public static function messageCreated(CrmHandoffMessage $message): void
    {
        if (! self::belongsToCase($message)) {
            return;
        }

        self::recordMessage($message);
    }

    public static function messageUpdated(CrmHandoffMessage $message): void
    {
        if ($message->wasChanged('handoff_id') && self::belongsToCase($message)) {
            self::recordMessage($message);
        }

        $relevant = array_values(array_intersect(array_keys($message->getChanges()), ['body', 'direction', 'user_id', 'kind', 'handoff_id', 'phone']));

        if ($relevant !== [] && ! ($relevant === ['handoff_id'] && $message->getOriginal('handoff_id') === null)) {
            $before = [];
            $after = [];

            foreach ($relevant as $column) {
                $before[$column] = $message->getOriginal($column);
                $after[$column] = $message->getAttribute($column);
            }

            $actor = Auth::id();

            CrmAuditTrail::record(
                (string) ($message->handoff_id ?? $message->getOriginal('handoff_id') ?? ''),
                CrmAuditTrail::MESSAGE_CHANGED,
                $actor !== null ? (int) $actor : null,
                ['before' => $before, 'after' => $after, 'message_ref' => (string) $message->message_id],
                null,
                null,
                (int) $message->id,
            );
        }

        if ($message->wasChanged('status') && $message->status === 'failed' && $message->handoff_id !== null) {
            CrmAuditTrail::record(
                (string) $message->handoff_id,
                CrmAuditTrail::MESSAGE_FAILED,
                CrmAuditTrail::messageActor($message),
                ['message_ref' => (string) $message->message_id, 'kind' => (string) $message->kind, 'attempts' => (int) $message->attempts],
                null,
                'msg:'.$message->id.':failed',
                (int) $message->id,
            );
        }
    }

    public static function messageDeleted(CrmHandoffMessage $message): void
    {
        if ($message->handoff_id === null) {
            return;
        }

        $actor = Auth::id();

        CrmAuditTrail::record((string) $message->handoff_id, CrmAuditTrail::MESSAGE_DELETED, $actor !== null ? (int) $actor : null, [
            ...CrmAuditTrail::messageData($message),
        ], null, null, (int) $message->id);
    }

    private static function recordMessage(CrmHandoffMessage $message): void
    {
        CrmAuditTrail::record(
            (string) $message->handoff_id,
            CrmAuditTrail::MESSAGE,
            CrmAuditTrail::messageActor($message),
            CrmAuditTrail::messageData($message),
            $message->received_at ?? Carbon::now(),
            CrmAuditTrail::messageKey((int) $message->id),
            (int) $message->id,
        );
    }

    private static function belongsToCase(CrmHandoffMessage $message): bool
    {
        return $message->handoff_id !== null
            && CrmAuditTrail::ready()
            && CrmHandoffEnvelope::query()->where('handoff_id', $message->handoff_id)->exists();
    }
}
