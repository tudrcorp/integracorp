<?php

declare(strict_types=1);

namespace App\Support\CrmInbox\Audit;

use App\Models\CrmAuditEvent;
use App\Models\CrmAuditSeal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sella la bitácora de auditoría: a cada evento le asigna un número consecutivo (`seal_seq`) y una
 * huella SHA-256 que incluye la huella del anterior. Alterar, borrar o intercalar un evento ya
 * sellado rompe la cadena desde ese punto, y {@see self::verify()} lo señala con el número exacto.
 *
 * El orden de la cadena es el del sellado, no el del id: dos transacciones pueden confirmar en
 * otro orden y la cadena sigue siendo válida. `seal_seq` es único, así que dos selladores a la vez
 * no pueden dar el mismo número (el segundo falla y no escribe nada).
 */
final class CrmAuditSealer
{
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    public const VERSION = 'v1';

    private const BATCH = 500;

    private static bool $scheduled = false;

    /**
     * Sella al terminar la petición (ya enviada la respuesta) o, en consola, al confirmar la transacción.
     */
    public static function sealSoon(): void
    {
        if (self::$scheduled) {
            return;
        }

        self::$scheduled = true;

        $run = static function (): void {
            self::$scheduled = false;

            try {
                self::seal();
            } catch (Throwable $exception) {
                report($exception);
            }
        };

        if (app()->runningInConsole()) {
            DB::afterCommit($run);

            return;
        }

        app()->terminating($run);
    }

    /**
     * @return int eventos sellados
     */
    public static function seal(int $max = 5000): int
    {
        if (! CrmAuditTrail::ready()) {
            return 0;
        }

        $lock = null;

        try {
            $lock = Cache::lock('crm-audit:seal', 60);

            if (! $lock->get()) {
                return 0;
            }
        } catch (Throwable) {
            $lock = null;
        }

        try {
            $total = 0;

            while ($total < $max) {
                $sealed = self::sealBatch();
                $total += $sealed;

                if ($sealed < self::BATCH) {
                    break;
                }
            }

            return $total;
        } finally {
            $lock?->release();
        }
    }

    private static function sealBatch(): int
    {
        return DB::transaction(static function (): int {
            $last = CrmAuditEvent::query()->whereNotNull('seal_seq')->orderByDesc('seal_seq')->lockForUpdate()->first(['id', 'seal_seq', 'hash']);
            $rows = CrmAuditEvent::query()->whereNull('seal_seq')->orderBy('id')->limit(self::BATCH)->lockForUpdate()->get();

            if ($rows->isEmpty()) {
                return 0;
            }

            $seq = (int) ($last?->seal_seq ?? 0);
            $prev = (string) ($last?->hash ?? self::GENESIS);
            $from = $seq + 1;
            $now = Carbon::now();

            foreach ($rows as $row) {
                $seq++;
                $hash = self::hash($row, $prev, $seq);

                $updated = DB::table('crm_audit_events')
                    ->where('id', $row->id)
                    ->whereNull('seal_seq')
                    ->update(['seal_seq' => $seq, 'prev_hash' => $prev, 'hash' => $hash, 'sealed_at' => $now]);

                if ($updated !== 1) {
                    throw new \RuntimeException('Otro proceso selló a la vez; se reintenta en la próxima corrida.');
                }

                $prev = $hash;
            }

            CrmAuditSeal::query()->create([
                'seq_from' => $from,
                'seq_to' => $seq,
                'events' => $rows->count(),
                'head_hash' => $prev,
                'sealed_at' => $now,
            ]);

            return $rows->count();
        });
    }

    /**
     * Huella de un evento: todos sus campos tal como quedaron guardados, más la huella anterior.
     */
    public static function hash(CrmAuditEvent $event, string $prev, int $seq): string
    {
        return hash('sha256', implode("\n", [
            self::VERSION,
            $prev,
            (string) $seq,
            (string) $event->id,
            (string) $event->getRawOriginal('handoff_id'),
            (string) ($event->getRawOriginal('envelope_id') ?? ''),
            (string) $event->getRawOriginal('event'),
            (string) ($event->getRawOriginal('actor_id') ?? ''),
            (string) ($event->getRawOriginal('actor_name') ?? ''),
            (string) ($event->getRawOriginal('message_id') ?? ''),
            self::normalizeStamp($event->occurredRaw()),
            (string) $event->getRawOriginal('source'),
            (string) ($event->getRawOriginal('ip') ?? ''),
            (string) ($event->getRawOriginal('dedupe_key') ?? ''),
            (string) $event->getRawOriginal('data'),
        ]));
    }

    /**
     * Revisa la cadena completa. Devuelve el primer punto roto de cada tipo (hasta 50).
     *
     * @return array{ok: bool, checked: int, unsealed: int, head_seq: int, anchored_seq: int, problems: list<array{seq: int|null, id: int|null, reason: string}>, verified_at: string}
     */
    public static function verify(): array
    {
        $problems = [];
        $anchors = CrmAuditSeal::query()->pluck('head_hash', 'seq_to')->all();
        $anchoredSeq = $anchors === [] ? 0 : (int) max(array_keys($anchors));
        $expectedSeq = 1;
        $prev = self::GENESIS;
        $checked = 0;
        $cursor = 0;

        do {
            /** @var Collection<int, CrmAuditEvent> $chunk */
            $chunk = CrmAuditEvent::query()
                ->whereNotNull('seal_seq')
                ->where('seal_seq', '>', $cursor)
                ->orderBy('seal_seq')
                ->limit(1000)
                ->get();

            foreach ($chunk as $event) {
                $seq = (int) $event->seal_seq;

                if ($seq !== $expectedSeq) {
                    $problems[] = ['seq' => $expectedSeq, 'id' => null, 'reason' => 'Faltan los registros '.$expectedSeq.($seq - 1 > $expectedSeq ? ' a '.($seq - 1) : '').' de la cadena (fueron borrados).'];
                }

                if ((string) $event->prev_hash !== $prev) {
                    $problems[] = ['seq' => $seq, 'id' => (int) $event->id, 'reason' => 'El registro '.$seq.' no enlaza con el anterior (se borró o se alteró algo antes de él).'];
                }

                if (! hash_equals((string) $event->hash, self::hash($event, (string) $event->prev_hash, $seq))) {
                    $problems[] = ['seq' => $seq, 'id' => (int) $event->id, 'reason' => 'El registro '.$seq.' fue alterado después de sellarse.'];
                }

                if (isset($anchors[$seq]) && ! hash_equals((string) $anchors[$seq], (string) $event->hash)) {
                    $problems[] = ['seq' => $seq, 'id' => (int) $event->id, 'reason' => 'El registro '.$seq.' no coincide con el sello guardado en ese punto.'];
                }

                $prev = (string) $event->hash;
                $expectedSeq = $seq + 1;
                $cursor = $seq;
                $checked++;

                if (count($problems) >= 50) {
                    break 2;
                }
            }
        } while ($chunk->count() === 1000);

        $headSeq = $expectedSeq - 1;

        if ($anchoredSeq > $headSeq && count($problems) < 50) {
            $problems[] = ['seq' => $headSeq + 1, 'id' => null, 'reason' => 'La cadena termina en '.$headSeq.' pero se selló hasta '.$anchoredSeq.': borraron los últimos registros.'];
        }

        $result = [
            'ok' => $problems === [],
            'checked' => $checked,
            'unsealed' => CrmAuditEvent::query()->whereNull('seal_seq')->count(),
            'head_seq' => $headSeq,
            'anchored_seq' => $anchoredSeq,
            'problems' => $problems,
            'verified_at' => Carbon::now()->toIso8601String(),
        ];

        if (! app()->runningUnitTests()) {
            try {
                Cache::put('crm-audit:last-verify', $result, now()->addDays(7));
            } catch (Throwable) {
            }
        }

        return $result;
    }

    /**
     * Revisa solo los eventos de un caso: que cada uno conserve su huella y que siga enlazado con
     * sus vecinos de la cadena (si alguien borró un evento del caso, el siguiente ya no enlaza).
     *
     * @param  Collection<int, CrmAuditEvent>  $events
     * @return array{ok: bool, sealed: int, unsealed: int, problems: list<string>}
     */
    public static function verifyEvents(Collection $events): array
    {
        $sealed = $events->whereNotNull('seal_seq');
        $problems = [];

        if ($sealed->isNotEmpty()) {
            $seqs = $sealed->pluck('seal_seq')->map(fn (mixed $seq): int => (int) $seq)->all();
            $neighbours = CrmAuditEvent::query()
                ->where(function ($query) use ($seqs): void {
                    $query->whereIn('seal_seq', array_map(fn (int $seq): int => $seq - 1, $seqs))
                        ->orWhereIn('seal_seq', array_map(fn (int $seq): int => $seq + 1, $seqs));
                })
                ->get(['seal_seq', 'prev_hash', 'hash'])
                ->keyBy('seal_seq');
            $maxSeq = (int) (CrmAuditEvent::query()->max('seal_seq') ?? 0);

            foreach ($sealed as $event) {
                $seq = (int) $event->seal_seq;

                if (! hash_equals((string) $event->hash, self::hash($event, (string) $event->prev_hash, $seq))) {
                    $problems[] = 'El evento '.$seq.' («'.(CrmAuditTrail::LABELS[$event->event] ?? $event->event).'») fue alterado después de sellarse.';

                    continue;
                }

                $before = $seq === 1 ? null : $neighbours->get($seq - 1);
                $expectedPrev = $seq === 1 ? self::GENESIS : ($before?->hash ?? null);

                if ($expectedPrev === null || ! hash_equals((string) $expectedPrev, (string) $event->prev_hash)) {
                    $problems[] = 'Antes del evento '.$seq.' se borró o alteró un registro.';
                }

                $after = $neighbours->get($seq + 1);

                if ($seq < $maxSeq && ($after === null || ! hash_equals((string) $after->prev_hash, (string) $event->hash))) {
                    $problems[] = 'Después del evento '.$seq.' se borró o alteró un registro.';
                }
            }
        }

        return [
            'ok' => $problems === [],
            'sealed' => $sealed->count(),
            'unsealed' => $events->count() - $sealed->count(),
            'problems' => array_values(array_unique($problems)),
        ];
    }

    /**
     * @return array{ok: bool, checked: int, unsealed: int, head_seq: int, anchored_seq: int, problems: list<array{seq: int|null, id: int|null, reason: string}>, verified_at: string}|null
     */
    public static function lastVerification(): ?array
    {
        try {
            $value = Cache::get('crm-audit:last-verify');
        } catch (Throwable) {
            return null;
        }

        return is_array($value) ? $value : null;
    }

    /**
     * La base devuelve la fecha con o sin microsegundos según el motor: siempre 6 decimales.
     */
    private static function normalizeStamp(string $raw): string
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?/', $raw, $match) !== 1) {
            return $raw;
        }

        return $match[1].'.'.str_pad($match[2] ?? '', 6, '0');
    }
}
