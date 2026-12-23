<?php

declare(strict_types=1);

namespace App\Support\CrmInbox\Audit;

use App\Enums\CrmCaseOutcome;
use App\Models\CrmAuditEvent;
use App\Models\CrmHandoffEnvelope;
use App\Support\CrmInbox\CrmHandoffReply;
use App\Support\CrmInbox\CrmInboxAreas;
use App\Support\CrmInbox\CrmInboxCase;
use App\Support\CrmInbox\CrmInboxWatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Estadísticas de auditoría por analista (Atención WhatsApp de Negocios) calculadas sobre la
 * bitácora, no sobre el estado actual de la bandeja: un traspaso ya no borra el trabajo del
 * analista anterior.
 *
 * Reglas de atribución (se muestran en la página):
 * - Toma, traspaso, finalización, devolución y resultado: a quien hizo el paso, en su fecha.
 * - Espera hasta tomar y primera respuesta: a quien tomó el caso.
 * - Tiempo de respuesta: desde el primer mensaje del cliente sin contestar hasta la siguiente
 *   respuesta, a quien tenía el caso en ese momento. Si el tramo termina sin respuesta, cuenta como
 *   «mensaje sin respuesta» de ese analista.
 * - Duración de la atención: cada tramo (toma o traspaso recibido → entrega o cierre), a quien lo tuvo.
 */
final class CrmAuditStats
{
    public const MAX_DAYS = 93;

    public const PANEL = 'business';

    /**
     * @return array<string, mixed>
     */
    public static function build(Carbon $from, Carbon $to, ?int $excludeUserId = null): array
    {
        $fromTs = $from->getTimestamp();
        $toTs = $to->getTimestamp();
        $late = CrmInboxWatch::lateMinutes() * 60;

        $handoffIds = CrmAuditEvent::query()
            ->whereBetween('occurred_at', [CrmAuditTrail::stamp($from), CrmAuditTrail::stamp($to)])
            ->whereIn('handoff_id', self::scope()->select('handoff_id'))
            ->distinct()
            ->pluck('handoff_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        $analysts = [];
        $cases = [];

        foreach (array_chunk($handoffIds, 300) as $chunk) {
            $events = CrmAuditEvent::query()
                ->whereIn('handoff_id', $chunk)
                ->where('event', '!=', CrmAuditTrail::MESSAGE)
                ->whereNotIn('event', [CrmAuditTrail::ALERT_SHOWN, CrmAuditTrail::ALERT_SNOOZED, CrmAuditTrail::ALERT_OPENED, CrmAuditTrail::ALERT_TAKEN])
                ->orderBy('occurred_at')->orderBy('id')
                ->get(['id', 'handoff_id', 'event', 'actor_id', 'actor_name', 'occurred_at', 'source', 'data'])
                ->groupBy('handoff_id');

            $messages = CrmAuditEvent::query()
                ->whereIn('handoff_id', $chunk)
                ->where('event', CrmAuditTrail::MESSAGE)
                ->orderBy('occurred_at')->orderBy('id')
                ->get(['id', 'handoff_id', 'actor_id', 'occurred_at', 'message_id', DB::raw(self::json('direction').' as m_direction'), DB::raw(self::json('kind').' as m_kind')])
                ->groupBy('handoff_id');

            $failed = CrmAuditEvent::query()->whereIn('handoff_id', $chunk)->where('event', CrmAuditTrail::MESSAGE_FAILED)->pluck('message_id')->filter()->flip();

            $envelopes = CrmHandoffEnvelope::query()
                ->whereIn('handoff_id', $chunk)
                ->get(['handoff_id', 'phone', 'area', DB::raw(self::json('name', 'payload').' as p_name')])
                ->keyBy('handoff_id');

            foreach ($chunk as $handoffId) {
                self::case(
                    $handoffId,
                    $events->get($handoffId, collect()),
                    $messages->get($handoffId, collect()),
                    $failed,
                    $envelopes->get($handoffId),
                    $fromTs,
                    $toTs,
                    $late,
                    $analysts,
                    $cases,
                );
            }
        }

        unset($analysts[0]);

        if ($excludeUserId !== null) {
            unset($analysts[$excludeUserId]);
        }

        $rows = [];

        foreach ($analysts as $id => $raw) {
            $rows[$id] = self::summarize($id, $raw);
        }

        uasort($rows, fn (array $a, array $b): int => [$b['taken'] + $b['relays_in'], $a['name']] <=> [$a['taken'] + $a['relays_in'], $b['name']]);

        $team = self::summarize(0, self::merge($analysts));
        $team['name'] = 'Equipo (todos)';

        return [
            'from' => $fromTs,
            'to' => $toTs,
            'late_minutes' => intdiv($late, 60),
            'analysts' => $rows,
            'team' => $team,
            'averages' => self::averages($rows),
            'cases' => $cases,
            'case_count' => count($handoffIds),
        ];
    }

    /**
     * Casos de la bandeja de Negocios: sus áreas y los que llegaron sin área.
     *
     * @return Builder<CrmHandoffEnvelope>
     */
    public static function scope(): Builder
    {
        $areas = CrmInboxAreas::forPanel(self::PANEL);

        return CrmHandoffEnvelope::query()->where(function (Builder $query) use ($areas): void {
            $query->whereIn('area', $areas)->orWhereNull('area');
        });
    }

    /**
     * @param  Collection<int, CrmAuditEvent>  $events
     * @param  Collection<int, CrmAuditEvent>  $messages
     * @param  Collection<int|string, int>  $failed
     * @param  array<int, array<string, mixed>>  $analysts
     * @param  array<int, array<string, array<string, mixed>>>  $cases
     */
    private static function case(string $handoffId, Collection $events, Collection $messages, Collection $failed, ?CrmHandoffEnvelope $envelope, int $from, int $to, int $late, array &$analysts, array &$cases): void
    {
        $in = fn (?int $at): bool => $at !== null && $at >= $from && $at <= $to;
        $segments = CrmAuditCase::segments($events);
        $arrived = $events->firstWhere('event', CrmAuditTrail::ARRIVED)?->occurred_at?->getTimestamp();
        $takenEvent = $events->firstWhere('event', CrmAuditTrail::TAKEN);
        $taken = $takenEvent?->occurred_at?->getTimestamp();
        $endEvent = $events->first(fn (CrmAuditEvent $event): bool => in_array($event->event, [CrmAuditTrail::FINISHED, CrmAuditTrail::RELEASED, CrmAuditTrail::CLOSED], true));
        $rebuilt = $events->contains(fn (CrmAuditEvent $event): bool => $event->source !== CrmAuditTrail::SOURCE_LIVE);
        $outcome = $endEvent?->payload()['outcome'] ?? null;

        foreach ($events as $event) {
            $at = $event->occurred_at?->getTimestamp();
            $actor = (int) ($event->actor_id ?? 0);

            if (! $in($at)) {
                continue;
            }

            $data = $event->payload();

            switch ($event->event) {
                case CrmAuditTrail::TAKEN:
                    self::bump($analysts, $actor, $event->actor_name, 'taken');

                    if ($arrived !== null && $at !== null) {
                        $analysts[$actor]['wait_take'][] = max(0, $at - $arrived);
                    }

                    break;
                case CrmAuditTrail::RELAYED:
                    $toId = (int) ($data['to_id'] ?? 0);
                    $fromId = (int) ($data['from_id'] ?? 0);
                    self::bump($analysts, $toId, $data['to_name'] ?? null, 'relays_in');

                    if ($fromId > 0) {
                        self::bump($analysts, $fromId, $data['from_name'] ?? null, 'relays_out');
                    }

                    break;
                case CrmAuditTrail::FINISHED:
                case CrmAuditTrail::RELEASED:
                    $key = $event->event === CrmAuditTrail::FINISHED ? 'finished' : 'released';
                    self::bump($analysts, $actor, $event->actor_name, $key);
                    $value = is_string($data['outcome'] ?? null) ? $data['outcome'] : 'sin_resultado';
                    $analysts[$actor]['outcomes'][$value] = ($analysts[$actor]['outcomes'][$value] ?? 0) + 1;

                    break;
                case CrmAuditTrail::FOLLOW_UP_SET:
                    self::bump($analysts, $actor, $event->actor_name, 'follow_ups');

                    break;
                case CrmAuditTrail::MESSAGE_FAILED:
                    self::bump($analysts, $actor, $event->actor_name, 'failed');

                    break;
            }
        }

        $firstReplyDone = false;
        $pendingSince = null;
        $pendingHolder = null;
        $replyKinds = array_values(array_diff(CrmHandoffReply::SENDABLE, ['intro']));

        foreach ($messages as $message) {
            $at = $message->occurred_at?->getTimestamp() ?? 0;
            $direction = (string) $message->getAttribute('m_direction');
            $kind = (string) ($message->getAttribute('m_kind') ?: 'message');
            $holder = CrmAuditCase::holderAt($segments, $at);
            $actor = (int) ($message->actor_id ?? 0);

            if ($direction === 'in') {
                if ($holder !== null && $pendingSince === null) {
                    $pendingSince = $at;
                    $pendingHolder = $holder;
                }

                continue;
            }

            if ($actor > 0 && $in($at)) {
                if (in_array($kind, CrmHandoffReply::HUMAN, true)) {
                    self::bump($analysts, $actor, null, 'human_messages');
                    $hour = (int) Carbon::createFromTimestamp($at)->timezone(CrmAuditCase::TIMEZONE)->format('G');
                    $analysts[$actor]['hours'][$hour] = ($analysts[$actor]['hours'][$hour] ?? 0) + 1;
                    $day = Carbon::createFromTimestamp($at)->timezone(CrmAuditCase::TIMEZONE)->format('Y-m-d');
                    $analysts[$actor]['days'][$day] = ($analysts[$actor]['days'][$day] ?? 0) + 1;
                }

                if ($kind === 'quote') {
                    self::bump($analysts, $actor, null, 'quotes');
                } elseif ($kind === 'document') {
                    self::bump($analysts, $actor, null, 'documents');
                } elseif ($kind === 'note') {
                    self::bump($analysts, $actor, null, 'notes');
                }
            }

            if (! $firstReplyDone && $taken !== null && $at >= $taken && in_array($kind, CrmHandoffReply::HUMAN, true) && $failed->has($message->message_id) === false) {
                $firstReplyDone = true;
                $taker = (int) ($takenEvent->actor_id ?? 0);

                if ($taker > 0 && $actor === $taker && $in($taken)) {
                    $analysts[$taker]['first_reply'][] = $at - $taken;

                    if ($at - $taken > $late) {
                        self::bump($analysts, $taker, null, 'late_first');
                    }
                }
            }

            if ($pendingSince !== null && in_array($kind, $replyKinds, true) && ! $failed->has($message->message_id)) {
                if ($pendingHolder !== null && $in($at)) {
                    self::bump($analysts, $pendingHolder, null, 'answered');
                    $analysts[$pendingHolder]['response'][] = $at - $pendingSince;
                }

                $pendingSince = null;
                $pendingHolder = null;
            }

            if ($pendingSince !== null && $holder !== $pendingHolder) {
                $pendingSince = null;
                $pendingHolder = null;
            }
        }

        $unansweredBy = [];

        if ($pendingSince !== null && $pendingHolder !== null) {
            $segment = null;

            foreach ($segments as $candidate) {
                if ($candidate['user_id'] === $pendingHolder && $pendingSince >= $candidate['from'] && ($candidate['to'] === null || $pendingSince < $candidate['to'])) {
                    $segment = $candidate;
                }
            }

            $closedAt = $segment['to'] ?? null;
            $waited = ($closedAt ?? time()) - $pendingSince;

            if ($in($pendingSince) && ($closedAt !== null || $waited > $late)) {
                self::bump($analysts, $pendingHolder, null, 'unanswered');
                $unansweredBy[$pendingHolder] = true;
            }
        }

        foreach ($segments as $segment) {
            $user = (int) ($segment['user_id'] ?? 0);

            if ($user === 0 || ! self::overlaps($segment['from'], $segment['to'], $from, $to)) {
                continue;
            }

            self::bump($analysts, $user, $segment['name'], 'segments');

            if ($segment['to'] !== null && $in($segment['to'])) {
                $analysts[$user]['handle'][] = $segment['to'] - $segment['from'];
            }

            $human = $messages->filter(fn (CrmAuditEvent $message): bool => (int) ($message->actor_id ?? 0) === $user
                && in_array((string) $message->getAttribute('m_kind'), CrmHandoffReply::HUMAN, true))->count();
            $customer = $messages->filter(function (CrmAuditEvent $message) use ($segment): bool {
                $at = $message->occurred_at?->getTimestamp() ?? 0;

                return $message->getAttribute('m_direction') === 'in' && $at >= $segment['from'] && ($segment['to'] === null || $at < $segment['to']);
            })->count();

            $cases[$user][$handoffId] = [
                'handoff_id' => $handoffId,
                'client' => self::clientName($envelope),
                'phone' => $envelope !== null ? CrmInboxCase::phoneLabel((string) $envelope->phone) : '—',
                'area' => CrmInboxAreas::label($envelope?->area),
                'via' => $segment['via'],
                'from' => $segment['from'],
                'to' => $segment['to'],
                'from_label' => CrmAuditCase::when($segment['from']),
                'to_label' => $segment['to'] !== null ? CrmAuditCase::when($segment['to']) : 'En curso',
                'end' => $segment['end'] ?? 'En curso',
                'duration' => CrmAuditCase::duration($segment['to'] !== null ? $segment['to'] - $segment['from'] : null),
                'outcome' => is_string($outcome) ? (CrmCaseOutcome::tryFrom($outcome)?->label() ?? $outcome) : '—',
                'customer_messages' => $customer,
                'human_messages' => $human,
                'unanswered' => isset($unansweredBy[$user]),
                'rebuilt' => $rebuilt,
                'waited' => $taken !== null && $arrived !== null && (int) ($takenEvent->actor_id ?? 0) === $user ? CrmAuditCase::duration($taken - $arrived) : '—',
            ];
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $analysts
     */
    private static function bump(array &$analysts, int $userId, ?string $name, string $key): void
    {
        if (! isset($analysts[$userId])) {
            $analysts[$userId] = ['name' => null];
        }

        if (($analysts[$userId]['name'] ?? null) === null && $name !== null && $name !== '') {
            $analysts[$userId]['name'] = $name;
        }

        $analysts[$userId][$key] = (int) ($analysts[$userId][$key] ?? 0) + 1;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private static function summarize(int $id, array $raw): array
    {
        $count = fn (string $key): int => (int) ($raw[$key] ?? 0);
        $samples = fn (string $key): array => array_values(array_filter((array) ($raw[$key] ?? []), 'is_int'));
        $outcomes = (array) ($raw['outcomes'] ?? []);
        $closedWithOutcome = array_sum(array_diff_key($outcomes, ['sin_resultado' => true]));
        $won = (int) ($outcomes[CrmCaseOutcome::Sold->value] ?? 0);
        $answered = $count('answered');
        $unanswered = $count('unanswered');
        $hours = array_replace(array_fill(0, 24, 0), (array) ($raw['hours'] ?? []));
        $days = (array) ($raw['days'] ?? []);
        ksort($days);

        return [
            'id' => $id,
            'name' => (string) ($raw['name'] ?? ($id > 0 ? (CrmAuditTrail::name($id) ?? 'Usuario #'.$id) : '—')),
            'taken' => $count('taken'),
            'relays_in' => $count('relays_in'),
            'relays_out' => $count('relays_out'),
            'finished' => $count('finished'),
            'released' => $count('released'),
            'segments' => $count('segments'),
            'human_messages' => $count('human_messages'),
            'quotes' => $count('quotes'),
            'documents' => $count('documents'),
            'notes' => $count('notes'),
            'failed' => $count('failed'),
            'follow_ups' => $count('follow_ups'),
            'late_first' => $count('late_first'),
            'answered' => $answered,
            'unanswered' => $unanswered,
            'answer_rate' => $answered + $unanswered > 0 ? round($answered / ($answered + $unanswered) * 100) : null,
            'wait_take_median' => self::median($samples('wait_take')),
            'first_reply_median' => self::median($samples('first_reply')),
            'first_reply_samples' => count($samples('first_reply')),
            'response_median' => self::median($samples('response')),
            'response_p90' => self::percentile($samples('response'), 90),
            'handle_median' => self::median($samples('handle')),
            'won' => $won,
            'closed_with_outcome' => $closedWithOutcome,
            'conversion' => $closedWithOutcome > 0 ? round($won / $closedWithOutcome * 100) : null,
            'without_outcome' => (int) ($outcomes['sin_resultado'] ?? 0),
            'outcomes' => self::outcomeRows($outcomes),
            'hours' => array_values($hours),
            'days' => $days,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $analysts
     * @return array<string, mixed>
     */
    private static function merge(array $analysts): array
    {
        $merged = [];

        foreach ($analysts as $raw) {
            foreach ($raw as $key => $value) {
                if ($key === 'name') {
                    continue;
                }

                if (is_int($value)) {
                    $merged[$key] = (int) ($merged[$key] ?? 0) + $value;
                } elseif (is_array($value)) {
                    if (in_array($key, ['outcomes', 'hours', 'days'], true)) {
                        foreach ($value as $k => $v) {
                            $merged[$key][$k] = ($merged[$key][$k] ?? 0) + $v;
                        }
                    } else {
                        $merged[$key] = [...($merged[$key] ?? []), ...$value];
                    }
                }
            }
        }

        return $merged;
    }

    /**
     * Promedio por analista (no por caso): la referencia justa para comparar a una persona con sus pares.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, float|int|null>
     */
    private static function averages(array $rows): array
    {
        $keys = ['taken', 'relays_in', 'relays_out', 'finished', 'released', 'human_messages', 'unanswered', 'late_first', 'failed', 'answer_rate', 'wait_take_median', 'first_reply_median', 'response_median', 'handle_median', 'conversion'];
        $averages = [];

        foreach ($keys as $key) {
            $values = array_values(array_filter(array_map(fn (array $row): mixed => $row[$key], $rows), fn (mixed $value): bool => $value !== null));
            $averages[$key] = $values === [] ? null : round(array_sum($values) / count($values), 1);
        }

        return $averages;
    }

    /**
     * @param  array<string, int>  $outcomes
     * @return list<array{key: string, label: string, total: int}>
     */
    private static function outcomeRows(array $outcomes): array
    {
        arsort($outcomes);
        $rows = [];

        foreach ($outcomes as $key => $total) {
            $rows[] = [
                'key' => (string) $key,
                'label' => $key === 'sin_resultado' ? 'Sin resultado registrado' : (CrmCaseOutcome::tryFrom((string) $key)?->label() ?? (string) $key),
                'total' => (int) $total,
            ];
        }

        return $rows;
    }

    private static function overlaps(int $start, ?int $end, int $from, int $to): bool
    {
        return $start <= $to && ($end === null || $end >= $from);
    }

    private static function clientName(?CrmHandoffEnvelope $envelope): string
    {
        $name = trim((string) ($envelope?->getAttribute('p_name') ?? ''));

        return $name !== '' && $name !== 'null' ? $name : 'Sin nombre';
    }

    /**
     * @param  list<int>  $values
     */
    public static function median(array $values): ?int
    {
        return self::percentile($values, 50);
    }

    /**
     * @param  list<int>  $values
     */
    public static function percentile(array $values, int $percent): ?int
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $index = ($percent / 100) * (count($values) - 1);
        $low = (int) floor($index);
        $high = (int) ceil($index);

        return (int) round($values[$low] + ($values[$high] - $values[$low]) * ($index - $low));
    }

    private static function json(string $key, string $column = 'data'): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "json_extract({$column}, '$.{$key}')"
            : "JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.{$key}'))";
    }
}
