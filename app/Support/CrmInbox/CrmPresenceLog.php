<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Historial de estados del analista: un tramo por estado con inicio y fin.
 *
 * - Al cambiar de estado se cierra el tramo abierto y se abre otro.
 * - «Desconectado» no lo marca nadie: si la bandeja calló más de lo permitido, al volver se cierra el
 *   tramo anterior en la última señal y se guarda el hueco como desconectado.
 * - Un tramo abierto de alguien que cerró el navegador se cuenta, al medir, solo hasta su última señal
 *   más el margen de desconexión ({@see self::effectiveEnd()}).
 * - Nunca corta la bandeja: si falla, queda en el log de Laravel.
 */
final class CrmPresenceLog
{
    public const TABLE = 'crm_analyst_presence_log';

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }

        try {
            return self::$ready = Schema::hasTable(self::TABLE);
        } catch (Throwable) {
            return false;
        }
    }

    public static function forgetSchema(): void
    {
        self::$ready = null;
    }

    public static function offlineMinutes(): int
    {
        return max(1, (int) config('crm-inbox.presence_offline_minutes', 5));
    }

    /**
     * El analista eligió un estado (o la modal lo marcó ausente). Si su bandeja estuvo callada antes de
     * elegir, ese hueco queda como desconectado.
     */
    public static function changed(int $userId, string $status, string $source = 'manual', ?Carbon $at = null, ?Carbon $previousSeenAt = null): void
    {
        self::guard($userId, function () use ($userId, $status, $source, $at, $previousSeenAt): void {
            $at ??= Carbon::now();
            $open = self::openRow($userId);

            if ($open !== null && self::isGap($previousSeenAt, $at)) {
                $open = self::closeWithGap($userId, $open, $previousSeenAt, $at);
            }

            if ($open !== null && (string) $open->status === $status) {
                return;
            }

            self::open($userId, $status, $source, $at);
        });
    }

    /**
     * La bandeja dio señal. Nunca cambia el estado (eso lo hace solo el analista): si estuvo callada más del
     * margen, guarda el hueco como desconectado y reabre su estado; si no había tramo abierto, lo abre.
     */
    public static function touched(int $userId, string $chosen, ?Carbon $previousSeenAt, ?Carbon $at = null): void
    {
        self::guard($userId, function () use ($userId, $chosen, $previousSeenAt, $at): void {
            $at ??= Carbon::now();
            $open = self::openRow($userId);
            $current = self::currentStatus($userId) ?? $chosen;

            if ($open !== null && ! self::isGap($previousSeenAt, $at)) {
                return;
            }

            if ($open !== null) {
                self::closeWithGap($userId, $open, $previousSeenAt, $at);
            }

            self::open($userId, $current, 'conexion', $at);
        });
    }

    /**
     * Segundos por estado de cada analista dentro del periodo (desconectado no se cuenta como jornada).
     *
     * @param  list<int>|null  $userIds  null = todos
     * @return array<int, array{available: int, busy: int, away: int, offline: int, first: ?int, last: ?int}>
     */
    public static function totals(Carbon $from, Carbon $to, ?array $userIds = null): array
    {
        if (! self::ready()) {
            return [];
        }

        $fromTs = $from->getTimestamp();
        $toTs = min($to->getTimestamp(), Carbon::now()->getTimestamp());
        $seen = self::lastSeen($userIds);
        $result = [];

        $rows = DB::table(self::TABLE)
            ->when($userIds !== null, fn ($query) => $query->whereIn('user_id', $userIds))
            ->where('started_at', '<=', self::stamp($to))
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '>=', self::stamp($from)))
            ->orderBy('started_at')
            ->get(['user_id', 'status', 'started_at', 'ended_at']);

        foreach ($rows as $row) {
            $userId = (int) $row->user_id;
            $start = max($fromTs, Carbon::parse($row->started_at)->getTimestamp());
            $end = min($toTs, self::effectiveEnd($row, $seen[$userId] ?? null));

            if ($end <= $start) {
                continue;
            }

            $result[$userId] ??= ['available' => 0, 'busy' => 0, 'away' => 0, 'offline' => 0, 'first' => null, 'last' => null];
            $status = in_array($row->status, ['available', 'busy', 'away', 'offline'], true) ? (string) $row->status : 'available';
            $result[$userId][$status] += $end - $start;

            if ($status !== CrmInboxPresence::OFFLINE) {
                $result[$userId]['first'] = $result[$userId]['first'] === null ? $start : min($result[$userId]['first'], $start);
                $result[$userId]['last'] = $result[$userId]['last'] === null ? $end : max($result[$userId]['last'], $end);
            }
        }

        return $result;
    }

    /**
     * Tramos de un analista en el periodo (para su línea de tiempo).
     *
     * @return list<array{status: string, source: string, from: int, to: int, open: bool}>
     */
    public static function segments(int $userId, Carbon $from, Carbon $to): array
    {
        if (! self::ready()) {
            return [];
        }

        $seen = self::lastSeen([$userId])[$userId] ?? null;

        return DB::table(self::TABLE)
            ->where('user_id', $userId)
            ->where('started_at', '<=', self::stamp($to))
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '>=', self::stamp($from)))
            ->orderBy('started_at')
            ->limit(2000)
            ->get()
            ->map(fn (object $row): array => [
                'status' => (string) $row->status,
                'source' => (string) $row->source,
                'from' => Carbon::parse($row->started_at)->getTimestamp(),
                'to' => self::effectiveEnd($row, $seen),
                'open' => $row->ended_at === null,
            ])
            ->all();
    }

    /**
     * Fin real de un tramo: el guardado o, si sigue abierto, ahora (si la bandeja sigue viva) o la última
     * señal más el margen de desconexión (si cerró el navegador sin avisar).
     */
    private static function effectiveEnd(object $row, ?int $lastSeen): int
    {
        if ($row->ended_at !== null) {
            return Carbon::parse($row->ended_at)->getTimestamp();
        }

        $now = Carbon::now()->getTimestamp();

        if ($lastSeen === null) {
            return $now;
        }

        return min($now, max(Carbon::parse($row->started_at)->getTimestamp(), $lastSeen + self::offlineMinutes() * 60));
    }

    /**
     * @param  list<int>|null  $userIds
     * @return array<int, int>
     */
    private static function lastSeen(?array $userIds): array
    {
        return DB::table('crm_analyst_presence')
            ->when($userIds !== null, fn ($query) => $query->whereIn('user_id', $userIds))
            ->whereNotNull('seen_at')
            ->pluck('seen_at', 'user_id')
            ->mapWithKeys(fn (mixed $seen, mixed $id): array => [(int) $id => Carbon::parse((string) $seen)->getTimestamp()])
            ->all();
    }

    private static function openRow(int $userId): ?object
    {
        return DB::table(self::TABLE)->where('user_id', $userId)->whereNull('ended_at')->orderByDesc('id')->first();
    }

    private static function currentStatus(int $userId): ?string
    {
        $status = DB::table('crm_analyst_presence')->where('user_id', $userId)->value('status');

        return is_string($status) && isset(CrmInboxPresence::STATUSES[$status]) ? $status : null;
    }

    private static function isGap(?Carbon $previousSeenAt, Carbon $at): bool
    {
        return $previousSeenAt !== null && $previousSeenAt->lessThan($at->copy()->subMinutes(self::offlineMinutes()));
    }

    /**
     * Cierra el tramo abierto en la última señal y guarda el hueco hasta ahora como desconectado.
     */
    private static function closeWithGap(int $userId, object $open, ?Carbon $previousSeenAt, Carbon $at): ?object
    {
        $lastSignal = max(Carbon::parse($open->started_at), $previousSeenAt ?? Carbon::parse($open->started_at));

        if ($lastSignal->greaterThanOrEqualTo($at)) {
            return $open;
        }

        DB::table(self::TABLE)->where('id', $open->id)->update(['ended_at' => self::stamp($lastSignal)]);
        DB::table(self::TABLE)->insert([
            'user_id' => $userId,
            'status' => CrmInboxPresence::OFFLINE,
            'source' => 'sistema',
            'started_at' => self::stamp($lastSignal),
            'ended_at' => self::stamp($at),
            'created_at' => self::stamp($at),
        ]);

        return null;
    }

    private static function open(int $userId, string $status, string $source, Carbon $at): void
    {
        DB::table(self::TABLE)->where('user_id', $userId)->whereNull('ended_at')->update(['ended_at' => self::stamp($at)]);
        DB::table(self::TABLE)->insert([
            'user_id' => $userId,
            'status' => $status,
            'source' => mb_substr($source, 0, 16),
            'started_at' => self::stamp($at),
            'ended_at' => null,
            'created_at' => self::stamp($at),
        ]);
    }

    private static function stamp(Carbon $at): string
    {
        return $at->copy()->timezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s.v');
    }

    /**
     * Un analista a la vez: varias pestañas o componentes que marcan al mismo tiempo se ponen en fila con un
     * candado corto en la caché (Redis) y la transacción se reintenta ante un interbloqueo. Nunca corta la bandeja.
     */
    private static function guard(int $userId, callable $operation): void
    {
        if (! self::ready()) {
            return;
        }

        try {
            Cache::lock('crm-presence-log:'.$userId, 5)->block(3, fn () => DB::transaction($operation, 3));
        } catch (Throwable $exception) {
            Log::warning('Atención WhatsApp: no se pudo registrar el estado del analista', ['user_id' => $userId, 'error' => $exception->getMessage()]);
        }
    }
}
