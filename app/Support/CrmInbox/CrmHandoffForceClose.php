<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use App\Jobs\ResumeCrmBotAfterForceCloseJob;
use App\Models\CrmHandoffEnvelope;
use App\Models\User;
use App\Support\CrmInbox\Audit\CrmAuditTrail;
use App\Support\Filament\UserNavigationAccess;
use App\Support\SecurityAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cierre forzado de una conversación, solo para SUPERADMIN. Sirve cuando WhatsApp queda
 * desvinculado: devolver o finalizar necesitan escribirle al cliente, y cerrar normal no
 * acepta casos tomados, así que la conversación se queda pegada en la bandeja.
 *
 * No escribe al cliente ni espera a WhatsApp. El historial (mensajes, adjuntos, etiquetas) se
 * conserva y la bitácora guarda quién lo hizo y por qué. Si el caso estaba tomado, el bot estaba
 * en pausa para ese número: se le pide en cola que vuelva a responder ({@see ResumeCrmBotAfterForceCloseJob}).
 */
final class CrmHandoffForceClose
{
    public const REASON_MIN = 10;

    public const REASON_MAX = 500;

    /**
     * Tope de casos por operación masiva.
     */
    public const BATCH_MAX = 100;

    public static function allowed(?User $user): bool
    {
        return $user instanceof User && UserNavigationAccess::isSuperAdmin($user);
    }

    /**
     * Razón limpia (espacios colapsados) o null si no cumple el largo.
     */
    public static function cleanReason(string $reason): ?string
    {
        $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
        $length = mb_strlen($reason);

        return $length >= self::REASON_MIN && $length <= self::REASON_MAX ? $reason : null;
    }

    /**
     * @return array{ok: true, already: bool, bot: bool}|array{ok: false, reason: 'forbidden'|'reason'}
     */
    public function close(CrmHandoffEnvelope $envelope, ?User $actor, string $reason): array
    {
        if (! self::allowed($actor)) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }

        $clean = self::cleanReason($reason);

        if ($clean === null) {
            return ['ok' => false, 'reason' => 'reason'];
        }

        $result = $this->closeOne((int) $envelope->id, (int) $actor->getKey(), $clean);

        if ($result['closed']) {
            CrmInboxPulse::bump();
        }

        return ['ok' => true, 'already' => ! $result['closed'], 'bot' => $result['bot']];
    }

    /**
     * Cierra varios casos abiertos de las áreas indicadas. Cada caso va en su propia transacción:
     * uno que falle no deja a los demás a medias ni los bloquea.
     *
     * @param  list<int|string>  $ids
     * @param  list<string>  $areas
     * @return array{ok: true, closed: int, already: int, failed: int, bot: int}|array{ok: false, reason: 'forbidden'|'reason'|'empty'|'too_many'}
     */
    public function closeMany(array $ids, ?User $actor, string $reason, array $areas, bool $includeUnassigned): array
    {
        if (! self::allowed($actor)) {
            return ['ok' => false, 'reason' => 'forbidden'];
        }

        $clean = self::cleanReason($reason);

        if ($clean === null) {
            return ['ok' => false, 'reason' => 'reason'];
        }

        $ids = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids),
            static fn (int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            return ['ok' => false, 'reason' => 'empty'];
        }

        if (count($ids) > self::BATCH_MAX) {
            return ['ok' => false, 'reason' => 'too_many'];
        }

        $inScope = CrmInboxQueue::queryFor($areas, $includeUnassigned)
            ->whereIn('id', $ids)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $counts = ['closed' => 0, 'already' => count($ids) - count($inScope), 'failed' => 0, 'bot' => 0];
        $actorId = (int) $actor->getKey();

        foreach ($inScope as $id) {
            try {
                $result = $this->closeOne($id, $actorId, $clean);
            } catch (Throwable $exception) {
                report($exception);
                $counts['failed']++;

                continue;
            }

            $counts[$result['closed'] ? 'closed' : 'already']++;
            $counts['bot'] += $result['bot'] ? 1 : 0;
        }

        if ($counts['closed'] > 0) {
            CrmInboxPulse::bump();
        }

        return ['ok' => true, ...$counts];
    }

    /**
     * @return array{closed: bool, bot: bool}
     */
    private function closeOne(int $id, int $actorId, string $reason): array
    {
        $now = now();

        $closed = DB::transaction(static function () use ($id, $actorId, $reason, $now): ?CrmHandoffEnvelope {
            $envelope = CrmHandoffEnvelope::query()->whereKey($id)->lockForUpdate()->first();

            if ($envelope === null || $envelope->closed_at !== null || $envelope->released_at !== null || $envelope->finished_at !== null) {
                return null;
            }

            $updated = CrmHandoffEnvelope::query()
                ->whereKey($id)
                ->whereNull('closed_at')
                ->whereNull('released_at')
                ->update([
                    'closed_at' => $now,
                    'closed_by' => $actorId,
                    'follow_up_at' => null,
                ]);

            if ($updated === 0) {
                return null;
            }

            CrmAuditTrail::record($envelope, CrmAuditTrail::CLOSED, $actorId, [
                'forced' => true,
                'reason' => $reason,
                'was_taken' => $envelope->taken_at !== null,
                'holder_id' => $envelope->taken_by !== null ? (int) $envelope->taken_by : null,
            ], $now, CrmAuditTrail::envelopeKey($id, CrmAuditTrail::CLOSED));

            return $envelope;
        });

        if ($closed === null) {
            return ['closed' => false, 'bot' => false];
        }

        try {
            SecurityAudit::log('AUDIT_CRM_CASE_FORCE_CLOSED', 'crm-inbox.force-close', [
                'handoff_id' => (string) $closed->handoff_id,
                'area' => $closed->area,
                'was_taken' => $closed->taken_at !== null,
                'reason' => $reason,
            ]);
        } catch (Throwable $exception) {
            Log::warning('CRM: no se pudo registrar el cierre forzado en la auditoría de seguridad', [
                'handoff_id' => $closed->handoff_id,
                'error' => $exception->getMessage(),
            ]);
        }

        $bot = $closed->taken_at !== null;

        if ($bot) {
            ResumeCrmBotAfterForceCloseJob::dispatch((string) $closed->handoff_id);
        }

        return ['closed' => true, 'bot' => $bot];
    }
}
