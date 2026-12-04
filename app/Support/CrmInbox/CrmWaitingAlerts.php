<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use App\Models\CrmHandoffEnvelope;
use App\Models\CrmWaitingAlertDismissal;
use App\Models\User;
use App\Support\CrmInbox\Audit\CrmAuditTrail;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Modal roja «un cliente espera sin respuesta»: clientes que llevan más de
 * {@see CrmInboxWatch::relayMinutes()} minutos sin que nadie de nuestro equipo les conteste.
 *
 * - La ve todo el que atiende el área del caso ({@see CrmIncomingAlerts::panelsFor()}), en cualquier
 *   página de los paneles internos, si está Disponible u Ocupado.
 * - Entran dos tipos de caso:
 *   - sin tomar, esperando más del umbral (salen de la modal de «llegó una conversación» y suben aquí);
 *   - en atención, donde el cliente escribió y ni quien lo atiende ni nadie le respondió después.
 * - Un compañero lo atiende en un clic: toma el caso libre o releva a quien lo tiene
 *   ({@see CrmHandoffRelay}). A quien lo tiene se le pide responder.
 * - Un caso sale en cuanto alguien le responde, se cierra o se devuelve al bot.
 * - Al atender o abrir un caso la modal se cierra: ese caso no vuelve en dos minutos ni mientras el
 *   analista lo tenga abierto en el chat, y la modal calla un minuto para que pueda responder.
 * - «No volver a mostrar este mensaje»: el analista deja de ver ese caso (mientras siga abierto) con
 *   una razón obligatoria que queda en {@see CrmWaitingAlertDismissal} y en el expediente del caso.
 *   No aplica a sus propios casos: esos los responde o los devuelve.
 */
final class CrmWaitingAlerts
{
    public const SNOOZE_SECONDS = 120;

    public const MAX_ITEMS = 6;

    /** Segundos de silencio de la modal después de atender o abrir un caso. */
    public const QUIET_SECONDS = 60;

    public const REASON_MIN = 10;

    public const REASON_MAX = 500;

    /** Sin tomar, esperando más del umbral. */
    public const KIND_UNTAKEN = 'untaken';

    /** En atención de otro analista que no responde: se puede relevar. */
    public const KIND_RELAY = 'relay';

    /** En atención del propio usuario: le toca responder. */
    public const KIND_MINE = 'mine';

    /**
     * Casos que esperan respuesta hace más del umbral en las áreas del usuario, del que más espera al que
     * menos; los suyos primero. No se muestran: lo pospuesto (hasta que vence), el caso que el usuario
     * tiene abierto en el chat (`$viewing`) y los que descartó (salvo que hoy sean suyos).
     *
     * @return array{items: list<array<string, mixed>>, total: int, wake_at: ?int}
     */
    public static function pendingFor(User $user, ?Carbon $now = null, ?string $viewing = null): array
    {
        $panels = CrmIncomingAlerts::panelsFor($user);

        if ($panels === []) {
            return ['items' => [], 'total' => 0, 'wake_at' => null];
        }

        $now ??= Carbon::now();
        $userId = (int) $user->getKey();
        $areas = [];

        foreach ($panels as $panel) {
            $areas = [...$areas, ...CrmInboxAreas::forPanel($panel)];
        }

        $envelopes = self::query(array_values(array_unique($areas)), in_array('business', $panels, true), $now)->get();
        $ids = $envelopes->map(fn (CrmHandoffEnvelope $envelope): string => (string) $envelope->handoff_id)->all();
        $snoozed = CrmIncomingAlerts::snoozedWith(self::snoozePrefix(), $userId, $ids);
        $dismissed = self::dismissedIds($userId, $ids);
        $waiting = $envelopes
            ->reject(fn (CrmHandoffEnvelope $envelope): bool => isset($snoozed[(string) $envelope->handoff_id])
                || ($viewing !== null && (string) $envelope->handoff_id === $viewing)
                || (isset($dismissed[(string) $envelope->handoff_id]) && ! ($envelope->taken_at !== null && (int) $envelope->taken_by === $userId)))
            ->sortBy(fn (CrmHandoffEnvelope $envelope): array => [
                $envelope->taken_at !== null && (int) $envelope->taken_by === $userId ? 0 : 1,
                self::since($envelope)?->getTimestamp() ?? PHP_INT_MAX,
            ])
            ->values();
        $shown = $waiting->take(self::MAX_ITEMS);
        $owners = self::owners($shown);

        return [
            'items' => $shown->map(fn (CrmHandoffEnvelope $envelope): array => self::item($envelope, $userId, $owners, $now, $panels))->all(),
            'total' => $waiting->count(),
            'wake_at' => $snoozed !== [] ? min($snoozed) : null,
        ];
    }

    /**
     * Casos abiertos de estas áreas cuyo cliente espera respuesta humana desde antes del umbral.
     *
     * @param  list<string>  $areas
     * @return Builder<CrmHandoffEnvelope>
     */
    public static function query(array $areas, bool $includeUnassigned, Carbon $now): Builder
    {
        return self::waiting(CrmInboxQueue::queryFor($areas, $includeUnassigned), $now)
            ->orderByRaw('COALESCE(last_customer_at, accepted_at)')
            ->limit(60);
    }

    /**
     * El caso sigue abierto y esperando respuesta hace más del umbral (se revisa justo antes de actuar).
     */
    public static function stillWaiting(CrmHandoffEnvelope $envelope, ?Carbon $now = null): bool
    {
        return self::waiting(
            CrmHandoffEnvelope::query()->whereKey($envelope->getKey())->whereNull('closed_at')->whereNull('released_at'),
            $now ?? Carbon::now(),
        )->exists();
    }

    /**
     * Sin tomar desde antes del umbral, o en atención con un mensaje del cliente anterior al umbral
     * que nadie respondió después (respuesta humana que no falló).
     *
     * @param  Builder<CrmHandoffEnvelope>  $query
     * @return Builder<CrmHandoffEnvelope>
     */
    private static function waiting(Builder $query, Carbon $now): Builder
    {
        $limit = $now->copy()->subMinutes(CrmInboxWatch::relayMinutes());

        return $query
            ->where(function (Builder $query) use ($limit): void {
                $query
                    ->where(fn (Builder $untaken) => $untaken
                        ->whereNull('taken_at')
                        ->whereRaw('COALESCE(last_customer_at, accepted_at) <= ?', [$limit]))
                    ->orWhere(fn (Builder $taken) => $taken
                        ->whereNotNull('taken_at')
                        ->whereNotNull('last_customer_at')
                        ->where('last_customer_at', '<=', $limit)
                        ->whereNotExists(function ($replies): void {
                            $replies->select(DB::raw(1))
                                ->from('crm_handoff_messages')
                                ->whereColumn('crm_handoff_messages.handoff_id', 'crm_handoff_envelopes.handoff_id')
                                ->where('crm_handoff_messages.direction', 'out')
                                ->whereIn('crm_handoff_messages.kind', CrmHandoffReply::HUMAN)
                                ->where('crm_handoff_messages.status', '!=', 'failed')
                                ->whereColumn('crm_handoff_messages.received_at', '>=', 'crm_handoff_envelopes.last_customer_at');
                        }));
            });
    }

    /**
     * Momento desde el que el cliente espera.
     */
    public static function since(CrmHandoffEnvelope $envelope): ?Carbon
    {
        return $envelope->last_customer_at ?? $envelope->accepted_at;
    }

    /**
     * @param  array<int, string>  $owners
     * @param  list<string>  $userPanels
     * @return array<string, mixed>
     */
    public static function item(CrmHandoffEnvelope $envelope, int $userId, array $owners, Carbon $now, array $userPanels = []): array
    {
        $row = CrmInboxCase::row($envelope, $now);
        $kind = match (true) {
            $envelope->taken_at === null => self::KIND_UNTAKEN,
            (int) $envelope->taken_by === $userId => self::KIND_MINE,
            default => self::KIND_RELAY,
        };
        $panel = CrmIncomingAlerts::panelForUser($envelope->area, $userPanels);
        $owner = $kind === self::KIND_RELAY ? ($owners[(int) $envelope->taken_by] ?? null) : null;

        return [
            'id' => (string) $envelope->handoff_id,
            'kind' => $kind,
            'name' => $row['name'],
            'initials' => CrmIncomingAlerts::initials($row['name']),
            'phone' => $row['phone_label'],
            'area' => $row['area_label'],
            'owner' => $owner !== null ? CrmAnalystName::given($owner) : null,
            'last_line' => $row['last_line'],
            'since' => self::since($envelope)?->getTimestamp(),
            'panel' => $panel,
            'url' => CrmIncomingAlerts::inboxUrl($panel, (string) $envelope->handoff_id),
        ];
    }

    /**
     * Pospone estos casos para el usuario (en todas sus pestañas).
     *
     * @param  list<string>  $handoffIds
     */
    public static function snooze(int $userId, array $handoffIds, int $seconds = self::SNOOZE_SECONDS): void
    {
        CrmIncomingAlerts::snoozeWith(self::snoozePrefix(), $userId, $handoffIds, $seconds);
    }

    private static function snoozePrefix(): string
    {
        return 'crm-waiting-snooze';
    }

    /**
     * Calla la modal para el usuario unos segundos (en todas sus pestañas).
     */
    public static function quiet(int $userId, int $seconds = self::QUIET_SECONDS): void
    {
        CrmInboxCache::attempt(static function (Repository $store) use ($userId, $seconds): void {
            $store->put(self::quietKey($userId), time() + $seconds, $seconds);
        });
    }

    public static function isQuiet(int $userId): bool
    {
        $until = CrmInboxCache::attempt(static fn (Repository $store): mixed => $store->get(self::quietKey($userId)));

        return is_numeric($until) && (int) $until > time();
    }

    /**
     * El usuario deja de ver este caso en la modal, con su razón. Idempotente: descartar de nuevo
     * actualiza la razón. Queda también en el expediente del caso.
     *
     * @return array{ok: bool, reason: string|null}  reason: invalid_reason | mine | gone
     */
    public static function dismiss(User $user, CrmHandoffEnvelope $envelope, string $reason): array
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));
        $length = mb_strlen($reason);

        if ($length < self::REASON_MIN || $length > self::REASON_MAX) {
            return ['ok' => false, 'reason' => 'invalid_reason'];
        }

        $userId = (int) $user->getKey();

        return DB::transaction(function () use ($user, $userId, $envelope, $reason): array {
            $locked = CrmHandoffEnvelope::query()->whereKey($envelope->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->closed_at !== null || $locked->released_at !== null) {
                return ['ok' => false, 'reason' => 'gone'];
            }

            if ($locked->taken_at !== null && (int) $locked->taken_by === $userId) {
                return ['ok' => false, 'reason' => 'mine'];
            }

            $kind = $locked->taken_at === null ? self::KIND_UNTAKEN : self::KIND_RELAY;
            $attributes = [
                'user_name' => mb_substr(trim((string) $user->name), 0, 255) ?: null,
                'case_kind' => $kind,
                'owner_user_id' => $kind === self::KIND_RELAY ? (int) $locked->taken_by : null,
                'reason' => $reason,
            ];

            try {
                CrmWaitingAlertDismissal::query()->updateOrCreate(['handoff_id' => (string) $locked->handoff_id, 'user_id' => $userId], $attributes);
            } catch (UniqueConstraintViolationException) {
                CrmWaitingAlertDismissal::query()->where('handoff_id', (string) $locked->handoff_id)->where('user_id', $userId)->update($attributes);
            }

            CrmAuditTrail::record($locked, CrmAuditTrail::ALERT_DISMISSED, $userId, [
                'reason' => $reason,
                'kind' => $kind,
                'owner_id' => $attributes['owner_user_id'],
            ]);

            return ['ok' => true, 'reason' => null];
        });
    }

    /**
     * Casos que el usuario descartó entre estos.
     *
     * @param  list<string>  $handoffIds
     * @return array<string, true>
     */
    public static function dismissedIds(int $userId, array $handoffIds): array
    {
        if ($handoffIds === [] || ! self::dismissalsReady()) {
            return [];
        }

        return CrmWaitingAlertDismissal::query()
            ->where('user_id', $userId)
            ->whereIn('handoff_id', $handoffIds)
            ->pluck('handoff_id')
            ->mapWithKeys(fn (mixed $id): array => [(string) $id => true])
            ->all();
    }

    private static function quietKey(int $userId): string
    {
        return 'crm-waiting-quiet:'.$userId;
    }

    /**
     * Si la migración aún no corrió, la modal sigue funcionando (sin descartes).
     */
    private static function dismissalsReady(): bool
    {
        static $ready = null;

        try {
            return $ready ??= Schema::hasTable('crm_waiting_alert_dismissals');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Nombre de quien atiende cada caso en atención.
     *
     * @param  Collection<int, CrmHandoffEnvelope>  $envelopes
     * @return array<int, string>
     */
    private static function owners(Collection $envelopes): array
    {
        $ids = $envelopes->pluck('taken_by')->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();

        if ($ids === []) {
            return [];
        }

        return User::query()->whereKey($ids)->pluck('name', 'id')
            ->mapWithKeys(fn (mixed $name, mixed $id): array => [(int) $id => trim((string) $name)])
            ->all();
    }
}
