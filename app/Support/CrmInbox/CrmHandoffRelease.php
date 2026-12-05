<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use Illuminate\Support\Facades\DB;
use App\Support\CrmInbox\Audit\CrmAuditTrail;
use App\Enums\CrmCaseOutcome;
use App\Models\CrmHandoffEnvelope;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pide a n8n que el bot vuelva a hablar. El caso sale de la cola solo si n8n
 * confirma. Si n8n no responde, el analista sigue en el chat.
 */
final class CrmHandoffRelease
{
    /**
     * @return array{ok: true, already: bool}|array{ok: false, reason: string}
     */
    public function release(CrmHandoffEnvelope $envelope, ?CrmCaseOutcome $outcome = null, ?string $note = null, ?int $userId = null): array
    {
        if ($envelope->released_at !== null) {
            return ['ok' => true, 'already' => true];
        }

        if ($envelope->taken_at === null) {
            return ['ok' => false, 'reason' => 'not_taken'];
        }

        $failure = $this->askBotToResume($envelope);

        if ($failure !== null) {
            return ['ok' => false, 'reason' => $failure];
        }

        $now = now();
        $released = DB::transaction(static function () use ($envelope, $userId, $outcome, $note, $now): int {
            $released = CrmHandoffEnvelope::query()
                ->whereKey($envelope->id)
                ->whereNull('released_at')
                ->update([
                    'released_at' => $now,
                    ...CrmHandoffOutcome::columns($outcome, $note, $userId),
                ]);

            if ($released > 0) {
                CrmAuditTrail::record($envelope, CrmAuditTrail::RELEASED, $userId ?? ($envelope->taken_by !== null ? (int) $envelope->taken_by : null), [
                    'outcome' => $outcome?->value,
                    'outcome_note' => $note,
                    'holder_id' => $envelope->taken_by !== null ? (int) $envelope->taken_by : null,
                ], $now, CrmAuditTrail::envelopeKey((int) $envelope->id, CrmAuditTrail::RELEASED));
            }

            return $released;
        });

        if ($released > 0) {
            CrmInboxPulse::bump();
        }

        return ['ok' => true, 'already' => $released === 0];
    }

    /**
     * Pide a n8n que el bot vuelva a responder a este número. No escribe al cliente.
     *
     * @return 'unconfigured'|'unreachable'|'rejected'|null null si n8n confirmó
     */
    public function askBotToResume(CrmHandoffEnvelope $envelope): ?string
    {
        $url = $this->url();
        $key = (string) config('crm-inbox.takeover_key', '');

        if ($url === '' || $key === '') {
            return 'unconfigured';
        }

        try {
            $response = Http::timeout(4)
                ->connectTimeout(3)
                ->acceptJson()
                ->withHeaders([
                    'X-Handoff-Key' => $key,
                    'Accept' => 'application/json',
                ])
                ->post($url, [
                    'phone' => $envelope->phone,
                ]);
        } catch (Throwable $exception) {
            Log::warning('CRM handoff: n8n no confirmó la devolución', [
                'handoff_id' => $envelope->handoff_id,
                'error' => $exception->getMessage(),
            ]);

            return 'unreachable';
        }

        if (! $response->successful() || $response->json('ok') !== true) {
            Log::warning('CRM handoff: n8n rechazó la devolución', [
                'handoff_id' => $envelope->handoff_id,
                'status' => $response->status(),
            ]);

            return 'rejected';
        }

        return null;
    }

    private function url(): string
    {
        $configured = trim((string) config('crm-inbox.release_url', ''));

        if ($configured !== '') {
            return $configured;
        }

        $takeover = trim((string) config('crm-inbox.takeover_url', ''));

        if (str_ends_with($takeover, '/handoff/takeover')) {
            return substr($takeover, 0, -strlen('takeover')).'release';
        }

        return '';
    }
}
