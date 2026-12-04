<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use Illuminate\Support\Facades\DB;
use App\Support\CrmInbox\Audit\CrmAuditTrail;
use App\Enums\CrmCaseOutcome;
use App\Models\CrmHandoffEnvelope;

/**
 * Quita de la bandeja un caso que nadie tomó. No escribe al cliente ni llama a n8n.
 */
final class CrmHandoffClose
{
    /**
     * @return array{ok: true, already: bool}|array{ok: false, reason: string}
     */
    public function close(CrmHandoffEnvelope $envelope, ?int $userId, ?CrmCaseOutcome $outcome = null, ?string $note = null): array
    {
        if ($envelope->closed_at !== null || $envelope->released_at !== null) {
            return ['ok' => true, 'already' => true];
        }

        if ($envelope->taken_at !== null) {
            return ['ok' => false, 'reason' => 'taken'];
        }

        $now = now();
        $closed = DB::transaction(static function () use ($envelope, $userId, $outcome, $note, $now): int {
            $closed = CrmHandoffEnvelope::query()
                ->whereKey($envelope->id)
                ->whereNull('closed_at')
                ->whereNull('taken_at')
                ->whereNull('released_at')
                ->update([
                    'closed_at' => $now,
                    'closed_by' => $userId,
                    ...CrmHandoffOutcome::columns($outcome, $note, $userId),
                ]);

            if ($closed > 0) {
                CrmAuditTrail::record($envelope, CrmAuditTrail::CLOSED, $userId, [
                    'outcome' => $outcome?->value,
                    'outcome_note' => $note,
                ], $now, CrmAuditTrail::envelopeKey((int) $envelope->id, CrmAuditTrail::CLOSED));
            }

            return $closed;
        });

        if ($closed > 0) {
            CrmInboxPulse::bump();
        }

        return ['ok' => true, 'already' => $closed === 0];
    }
}
