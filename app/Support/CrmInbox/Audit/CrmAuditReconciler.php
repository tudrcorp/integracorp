<?php

declare(strict_types=1);

namespace App\Support\CrmInbox\Audit;

use App\Models\CrmAuditEvent;
use App\Models\CrmHandoffEnvelope;
use App\Models\CrmHandoffMessage;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Completa la bitácora con lo que la bandeja ya tiene guardado y no figura como evento:
 *
 * - Casos anteriores a la auditoría: se reconstruyen y quedan marcados «reconstruido». Lo que se
 *   sobrescribía antes (traspasos) no se puede recuperar; el expediente lo advierte.
 * - Red de seguridad: si un paso posterior a la auditoría no dejó evento, se agrega como «tardío»
 *   y el expediente lo muestra en ámbar. No debería pasar; si pasa, se ve.
 *
 * Usa las mismas claves únicas que los eventos en vivo: correrlo varias veces no duplica nada.
 */
final class CrmAuditReconciler
{
    /**
     * @return array{envelopes: int, messages: int}
     */
    public static function run(?CarbonInterface $since = null): array
    {
        if (! CrmAuditTrail::ready()) {
            return ['envelopes' => 0, 'messages' => 0];
        }

        $liveSince = self::liveSince();
        $before = CrmAuditEvent::query()->count();

        CrmHandoffEnvelope::query()
            ->when($since !== null, fn ($query) => $query->where('updated_at', '>=', $since))
            ->chunkById(200, function ($envelopes) use ($liveSince): void {
                foreach ($envelopes as $envelope) {
                    self::envelope($envelope, $liveSince);
                }
            });

        $afterEnvelopes = CrmAuditEvent::query()->count();

        CrmHandoffMessage::query()
            ->whereNotNull('handoff_id')
            ->when($since !== null, fn ($query) => $query->where('updated_at', '>=', $since))
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('crm_audit_events')->whereColumn('crm_audit_events.message_id', 'crm_handoff_messages.id');
            })
            ->chunkById(500, function ($messages) use ($liveSince): void {
                foreach ($messages as $message) {
                    $at = $message->received_at ?? $message->created_at ?? Carbon::now();

                    CrmAuditTrail::record(
                        (string) $message->handoff_id,
                        CrmAuditTrail::MESSAGE,
                        CrmAuditTrail::messageActor($message),
                        CrmAuditTrail::messageData($message),
                        $at,
                        CrmAuditTrail::messageKey((int) $message->id),
                        (int) $message->id,
                        self::source($at, $liveSince),
                    );
                }
            });

        $after = CrmAuditEvent::query()->count();

        return ['envelopes' => $afterEnvelopes - $before, 'messages' => $after - $afterEnvelopes];
    }

    /**
     * Desde cuándo la bitácora se escribe en vivo: el primer evento en vivo, o ahora si aún no hay.
     */
    public static function liveSince(): Carbon
    {
        $first = CrmAuditEvent::query()->where('source', CrmAuditTrail::SOURCE_LIVE)->min('occurred_at');

        return $first !== null ? Carbon::parse((string) $first) : Carbon::now();
    }

    private static function envelope(CrmHandoffEnvelope $envelope, Carbon $liveSince): void
    {
        $id = (int) $envelope->getKey();
        $outcome = [
            'outcome' => $envelope->outcome,
            'outcome_note' => $envelope->outcome_note,
        ];
        $rebuiltNote = 'Reconstruido con el estado guardado del caso.';

        $arrived = $envelope->accepted_at ?? $envelope->created_at;

        if ($arrived !== null) {
            self::put($envelope, CrmAuditTrail::ARRIVED, null, CrmAuditTrail::envelopeKey($id, CrmAuditTrail::ARRIVED), $arrived, $liveSince, [
                'area' => $envelope->area,
                'motivo' => $envelope->motivo,
                'phone' => $envelope->phone,
                'payload_sha256' => hash('sha256', CrmAuditTrail::encode(is_array($envelope->payload) ? $envelope->payload : [])),
                'payload' => is_array($envelope->payload) ? $envelope->payload : [],
            ]);
        }

        if ($envelope->assigned_at !== null && $envelope->assigned_to !== null) {
            self::put($envelope, CrmAuditTrail::ASSIGNED, self::int($envelope->assigned_by), CrmAuditTrail::envelopeKey($id, CrmAuditTrail::ASSIGNED, $envelope->assigned_at), $envelope->assigned_at, $liveSince, [
                'to_id' => self::int($envelope->assigned_to),
                'to_name' => CrmAuditTrail::name(self::int($envelope->assigned_to)),
                'note' => $rebuiltNote,
            ]);
        }

        if ($envelope->moved_at !== null) {
            self::put($envelope, CrmAuditTrail::MOVED, self::int($envelope->moved_by), CrmAuditTrail::envelopeKey($id, CrmAuditTrail::MOVED, $envelope->moved_at), $envelope->moved_at, $liveSince, [
                'to_area' => $envelope->area,
                'note' => $rebuiltNote,
            ]);
        }

        if ($envelope->taken_at !== null) {
            self::put($envelope, CrmAuditTrail::TAKEN, self::int($envelope->taken_by), CrmAuditTrail::envelopeKey($id, CrmAuditTrail::TAKEN), $envelope->taken_at, $liveSince, [
                'note' => 'Reconstruido: figura quien tenía el caso al final. Los traspasos anteriores a la auditoría no quedaron registrados.',
            ]);
        }

        if ($envelope->released_at !== null) {
            self::put($envelope, CrmAuditTrail::RELEASED, self::int($envelope->outcome_by) ?? self::int($envelope->taken_by), CrmAuditTrail::envelopeKey($id, CrmAuditTrail::RELEASED), $envelope->released_at, $liveSince, [
                ...$outcome,
                'holder_id' => self::int($envelope->taken_by),
                'note' => $rebuiltNote,
            ]);
        }

        if ($envelope->finished_at !== null) {
            self::put($envelope, CrmAuditTrail::FINISHED, self::int($envelope->finished_by), CrmAuditTrail::envelopeKey($id, CrmAuditTrail::FINISHED), $envelope->finished_at, $liveSince, [
                ...$outcome,
                'holder_id' => self::int($envelope->taken_by),
                'note' => $rebuiltNote,
            ]);
        } elseif ($envelope->closed_at !== null) {
            self::put($envelope, CrmAuditTrail::CLOSED, self::int($envelope->closed_by), CrmAuditTrail::envelopeKey($id, CrmAuditTrail::CLOSED), $envelope->closed_at, $liveSince, [
                ...$outcome,
                'note' => $rebuiltNote,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function put(CrmHandoffEnvelope $envelope, string $event, ?int $actorId, string $key, CarbonInterface $at, Carbon $liveSince, array $data): void
    {
        CrmAuditTrail::record($envelope, $event, $actorId, $data, $at, $key, null, self::source($at, $liveSince));
    }

    private static function source(CarbonInterface $at, Carbon $liveSince): string
    {
        return $at->lessThan($liveSince) ? CrmAuditTrail::SOURCE_REBUILT : CrmAuditTrail::SOURCE_LATE;
    }

    private static function int(mixed $value): ?int
    {
        return $value !== null && $value !== '' ? (int) $value : null;
    }

    /**
     * Corre como mucho una vez por minuto (lo llaman la página y el programador).
     */
    public static function runThrottled(): void
    {
        try {
            if (! Cache::add('crm-audit:reconcile', 1, 60)) {
                return;
            }
        } catch (\Throwable) {
            return;
        }

        self::run(Carbon::now()->subDays(2));
        CrmAuditSealer::seal();
    }
}
