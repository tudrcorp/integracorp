<?php

declare(strict_types=1);

namespace App\Support\CrmInbox\Audit;

use App\Models\CrmAuditEvent;
use App\Models\CrmHandoffEnvelope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lo que hace el analista con los avisos (modal «Llegó una conversación» y modal roja de espera):
 * se le mostró, lo pospuso, lo abrió sin tomar o lo tomó. Va a la bitácora sellada para medir su
 * reacción. Nunca corta la modal: si falla, queda en el log de Laravel.
 */
final class CrmAlertAudit
{
    public const MODAL_INCOMING = 'entrante';

    public const MODAL_WAITING = 'espera';

    /**
     * Una vez por analista, caso y tipo de aviso (nuevo, de otra área, asignado).
     *
     * @param  list<array<string, mixed>>  $items
     */
    public static function shown(int $userId, array $items): void
    {
        foreach (array_slice($items, 0, 10) as $item) {
            $handoffId = (string) ($item['id'] ?? '');
            $kind = (string) ($item['kind'] ?? 'new');

            if ($handoffId === '') {
                continue;
            }

            self::write($handoffId, CrmAuditTrail::ALERT_SHOWN, $userId, ['kind' => $kind, 'area' => $item['area'] ?? null], 'aviso:'.$handoffId.':'.$userId.':'.$kind);
        }
    }

    /**
     * @param  list<string>  $handoffIds
     */
    public static function snoozed(int $userId, array $handoffIds, string $modal): void
    {
        foreach (array_slice(array_values(array_unique($handoffIds)), 0, 10) as $handoffId) {
            self::write((string) $handoffId, CrmAuditTrail::ALERT_SNOOZED, $userId, ['modal' => $modal]);
        }
    }

    public static function opened(int $userId, string $handoffId): void
    {
        self::write($handoffId, CrmAuditTrail::ALERT_OPENED, $userId, ['modal' => self::MODAL_INCOMING]);
    }

    /**
     * Tomó el caso desde la modal; guarda cuánto tardó desde que se le mostró.
     */
    public static function taken(int $userId, CrmHandoffEnvelope $envelope): void
    {
        $shownAt = CrmAuditEvent::query()
            ->where('handoff_id', (string) $envelope->handoff_id)
            ->where('event', CrmAuditTrail::ALERT_SHOWN)
            ->where('actor_id', $userId)
            ->orderByDesc('occurred_at')
            ->value('occurred_at');

        $reaction = $shownAt !== null ? max(0, Carbon::now()->getTimestamp() - Carbon::parse($shownAt)->getTimestamp()) : null;

        self::write((string) $envelope->handoff_id, CrmAuditTrail::ALERT_TAKEN, $userId, array_filter(['reaction_seconds' => $reaction], fn (mixed $value): bool => $value !== null), 'aviso-tomado:'.$envelope->handoff_id.':'.$userId);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function write(string $handoffId, string $event, int $userId, array $data, ?string $dedupeKey = null): void
    {
        if ($handoffId === '' || $userId <= 0) {
            return;
        }

        try {
            // Los avisos no disparan el sellado: se sellan con el siguiente paso real del caso (o desde Auditoría),
            // así N analistas viendo un caso nuevo no compiten por el candado del sellado.
            CrmAuditTrail::record($handoffId, $event, $userId, $data, dedupeKey: $dedupeKey !== null ? mb_substr($dedupeKey, 0, 120) : null, sealSoon: false);
        } catch (Throwable $exception) {
            Log::warning('Atención WhatsApp: no se pudo registrar el aviso en la bitácora', ['event' => $event, 'handoff' => $handoffId, 'error' => $exception->getMessage()]);
        }
    }
}
