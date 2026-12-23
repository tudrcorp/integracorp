<?php

declare(strict_types=1);

namespace App\Support\CrmInbox\Audit;

use App\Enums\CrmCaseOutcome;
use App\Models\CrmAuditEvent;
use App\Models\CrmHandoffEnvelope;
use App\Support\CrmInbox\CrmHandoffReply;
use App\Support\CrmInbox\CrmInboxAreas;
use App\Support\CrmInbox\CrmInboxCase;
use App\Support\CrmInbox\CrmInboxPresence;
use App\Support\CrmInbox\CrmPresenceLog;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Gestión de los analistas de Atención WhatsApp (todas las bandejas): qué hizo cada uno en el periodo,
 * calculado sobre la bitácora sellada y el historial de estados, no sobre el estado actual de la bandeja.
 *
 * Atribución:
 * - Tomar, derivar a otra área, asignar, finalizar, devolver al bot, cerrar y escribir: a quien lo hizo.
 * - Traspasos: recibido para quien lo recibe, enviado para quien lo tenía.
 * - Avisos: a quien se le mostraron. «Dejado pasar» = nadie tomó el caso; «lo tomó otro» va aparte.
 * - Primera respuesta: desde que tomó el caso hasta su primer mensaje al cliente.
 * - Duración: desde que lo tomó hasta que lo finalizó, lo devolvió, se cerró o lo traspasó.
 * - Horas por estado: del historial de estados (desde que existe; antes no se guardaba).
 */
final class CrmAnalystPerformance
{
    public const MAX_DAYS = 93;

    /**
     * Minutos sin que nadie tome un caso para contar el aviso como «dejado pasar».
     */
    public const MISSED_AFTER_MINUTES = 15;

    /**
     * @var array<string, string>
     */
    public const INBOXES = [
        '' => 'Todas las bandejas',
        'business' => 'Negocios',
        'operations' => 'Operaciones',
        'administration' => 'Administración',
    ];

    /**
     * Pasos con los que termina el tramo de atención de quien tomó el caso.
     *
     * @var list<string>
     */
    private const END_EVENTS = [CrmAuditTrail::FINISHED, CrmAuditTrail::RELEASED, CrmAuditTrail::CLOSED, CrmAuditTrail::RELAYED];

    /**
     * @return array{from: int, to: int, analysts: array<int, array<string, mixed>>, team: array<string, mixed>, presence_since: ?string}
     */
    public static function build(Carbon $from, Carbon $to, string $inbox = '', ?int $excludeUserId = null, ?int $onlyUserId = null): array
    {
        $range = [CrmAuditTrail::stamp($from), CrmAuditTrail::stamp($to)];
        $raw = [];

        self::simpleCounts($raw, $range, $inbox, $onlyUserId);
        self::detailedEvents($raw, $range, $inbox, $onlyUserId);
        self::missedAlerts($raw, $range, $inbox, $onlyUserId);
        self::firstReplies($raw, $range, $inbox, $onlyUserId);
        self::handlingTimes($raw, $range, $inbox, $onlyUserId);
        self::messagesSent($raw, $range, $inbox, $onlyUserId);

        $presence = CrmPresenceLog::totals($from, $to, $onlyUserId !== null ? [$onlyUserId] : null);

        foreach ($presence as $userId => $totals) {
            if (! isset($raw[$userId]) && ($totals['available'] + $totals['busy']) > 0 && $inbox === '') {
                $raw[$userId] = ['name' => null];
            }
        }

        unset($raw[0]);

        if ($excludeUserId !== null) {
            unset($raw[$excludeUserId]);
        }

        if ($onlyUserId !== null) {
            $raw = array_intersect_key($raw, [$onlyUserId => true]);
        }

        $rows = [];

        foreach ($raw as $userId => $values) {
            $rows[$userId] = self::summarize((int) $userId, $values, $presence[$userId] ?? null);
        }

        uasort($rows, fn (array $a, array $b): int => [$b['attended'], $b['taken'], $a['name']] <=> [$a['attended'], $a['taken'], $b['name']]);

        return [
            'from' => $from->getTimestamp(),
            'to' => $to->getTimestamp(),
            'analysts' => $rows,
            'team' => self::team($rows),
            'presence_since' => CrmPresenceLog::ready() ? DB::table(CrmPresenceLog::TABLE)->min('started_at') : null,
        ];
    }

    /**
     * Línea de tiempo de un analista: todo lo que hizo (y lo que le pasó: traspasos y asignaciones
     * recibidas, cambios de estado), del más reciente al más viejo.
     *
     * @return array{items: list<array<string, mixed>>, more: bool}
     */
    public static function timeline(int $userId, Carbon $from, Carbon $to, int $limit = 300): array
    {
        $range = [CrmAuditTrail::stamp($from), CrmAuditTrail::stamp($to)];

        $events = CrmAuditEvent::query()
            ->whereBetween('occurred_at', $range)
            ->where(function ($query) use ($userId): void {
                $query->where('actor_id', $userId)
                    ->orWhere(fn ($inner) => $inner->whereIn('event', [CrmAuditTrail::RELAYED, CrmAuditTrail::ASSIGNED])->whereRaw(self::json('to_id').' = ?', [(string) $userId]))
                    ->orWhere(fn ($inner) => $inner->where('event', CrmAuditTrail::RELAYED)->whereRaw(self::json('from_id').' = ?', [(string) $userId]));
            })
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->limit($limit + 1)
            ->get(['id', 'handoff_id', 'event', 'actor_id', 'actor_name', 'occurred_at', 'data']);

        $more = $events->count() > $limit;
        $events = $events->take($limit);

        $envelopes = CrmHandoffEnvelope::query()
            ->whereIn('handoff_id', $events->pluck('handoff_id')->unique()->values())
            ->get(['handoff_id', 'phone', 'area', DB::raw(self::json('name', 'payload').' as p_name')])
            ->keyBy('handoff_id');

        $items = [];

        foreach ($events as $event) {
            $data = $event->payload();
            $envelope = $envelopes->get($event->handoff_id);
            $isMine = (int) $event->actor_id === $userId;
            $items[] = [
                'at' => $event->occurred_at?->getTimestamp() ?? 0,
                'kind' => in_array($event->event, CrmAuditTrail::ALERT_EVENTS, true) ? 'aviso' : ($event->event === CrmAuditTrail::MESSAGE ? 'mensaje' : 'caso'),
                'label' => self::timelineLabel($event->event, $data, $isMine, $userId),
                'detail' => $event->event === CrmAuditTrail::MESSAGE
                    ? mb_strimwidth(trim((string) ($data['body'] ?? '')), 0, 160, '…')
                    : CrmAuditCase::detail((string) $event->event, $data),
                'by' => $isMine ? null : ($event->actor_name ?: null),
                'handoff_id' => (string) $event->handoff_id,
                'client' => self::clientName($envelope),
                'phone' => $envelope !== null ? CrmInboxCase::phoneLabel((string) $envelope->phone) : null,
                'area' => $envelope !== null ? CrmInboxAreas::label($envelope->area) : null,
            ];
        }

        foreach (CrmPresenceLog::segments($userId, $from, $to) as $segment) {
            if ($segment['from'] < $from->getTimestamp() && $segment['to'] < $from->getTimestamp()) {
                continue;
            }

            $items[] = [
                'at' => max($segment['from'], $from->getTimestamp()),
                'kind' => 'estado',
                'label' => $segment['status'] === CrmInboxPresence::OFFLINE ? 'Desconectado' : 'Cambió a «'.CrmInboxPresence::label($segment['status']).'»',
                'detail' => 'Durante '.CrmAuditCase::duration(max(0, $segment['to'] - $segment['from'])).($segment['open'] ? ' (sigue así)' : '').match ($segment['source']) {
                    'aviso' => ' · desde la modal de caso entrante',
                    'conexion' => ' · al conectarse',
                    'inicio' => ' · al iniciar sesión (venía en «Ausente» de otro día)',
                    'franja' => ' · desde el aviso «Estás en Ausente»',
                    'sistema' => ' · la bandeja dejó de dar señales',
                    default => '',
                },
                'by' => null,
                'handoff_id' => null,
                'client' => null,
                'phone' => null,
                'area' => null,
            ];
        }

        usort($items, fn (array $a, array $b): int => $b['at'] <=> $a['at']);

        return ['items' => $items, 'more' => $more];
    }

    /**
     * Conteos que no necesitan el detalle del evento: los agrupa MySQL con el índice (event, occurred_at).
     *
     * @param  array<int, array<string, mixed>>  $raw
     * @param  array{0: string, 1: string}  $range
     */
    private static function simpleCounts(array &$raw, array $range, string $inbox, ?int $onlyUserId): void
    {
        $keys = [
            CrmAuditTrail::TAKEN => 'taken',
            CrmAuditTrail::FOLLOW_UP_SET => 'follow_ups',
            CrmAuditTrail::MESSAGE_FAILED => 'failed',
            CrmAuditTrail::ALERT_SHOWN => 'alerts_shown',
            CrmAuditTrail::ALERT_SNOOZED => 'alerts_snoozed',
            CrmAuditTrail::ALERT_OPENED => 'alerts_opened',
            CrmAuditTrail::ALERT_DISMISSED => 'alerts_dismissed',
            CrmAuditTrail::FARMADOC_REFERRED => 'farmadoc',
        ];

        self::scoped(DB::table('crm_audit_events'), $inbox)
            ->whereIn('event', array_keys($keys))
            ->whereBetween('occurred_at', $range)
            ->whereNotNull('actor_id')
            ->when($onlyUserId !== null, fn ($query) => $query->where('actor_id', $onlyUserId))
            ->groupBy('actor_id', 'event')
            ->selectRaw('actor_id, event, COUNT(*) as total, MAX(actor_name) as actor_name')
            ->get()
            ->each(function (object $row) use (&$raw, $keys): void {
                $user = (int) $row->actor_id;
                $raw[$user][$keys[$row->event]] = (int) $row->total;

                if (is_string($row->actor_name) && trim($row->actor_name) !== '') {
                    $raw[$user]['name'] = trim($row->actor_name);
                }
            });
    }

    /**
     * Pasos que necesitan su detalle (a quién, a qué área, con qué resultado). Se leen de a poco para no
     * cargar todo el periodo en memoria.
     *
     * @param  array<int, array<string, mixed>>  $raw
     * @param  array{0: string, 1: string}  $range
     */
    private static function detailedEvents(array &$raw, array $range, string $inbox, ?int $onlyUserId): void
    {
        $events = [CrmAuditTrail::ASSIGNED, CrmAuditTrail::MOVED, CrmAuditTrail::RELAYED, CrmAuditTrail::FINISHED, CrmAuditTrail::RELEASED, CrmAuditTrail::CLOSED, CrmAuditTrail::ALERT_TAKEN];

        $query = self::scoped(DB::table('crm_audit_events'), $inbox)
            ->whereIn('event', $events)
            ->whereBetween('occurred_at', $range)
            ->when($onlyUserId !== null, fn ($builder) => $builder->where(function ($mine) use ($onlyUserId): void {
                $mine->where('actor_id', $onlyUserId)
                    ->orWhere(fn ($received) => $received->whereIn('event', [CrmAuditTrail::RELAYED, CrmAuditTrail::ASSIGNED])->whereRaw(self::json('to_id').' = ?', [(string) $onlyUserId]))
                    ->orWhere(fn ($given) => $given->where('event', CrmAuditTrail::RELAYED)->whereRaw(self::json('from_id').' = ?', [(string) $onlyUserId]));
            }))
            ->select(['id', 'event', 'actor_id', 'actor_name', 'data']);

        foreach ($query->lazyById(1000, 'id') as $event) {
            $actor = (int) ($event->actor_id ?? 0);
            $data = json_decode((string) $event->data, true);
            $data = is_array($data) ? $data : [];

            switch ($event->event) {
                case CrmAuditTrail::ALERT_TAKEN:
                    self::add($raw, $actor, $event->actor_name, 'taken_from_alert');
                    if (isset($data['reaction_seconds']) && is_numeric($data['reaction_seconds'])) {
                        $raw[$actor]['reaction'][] = (int) $data['reaction_seconds'];
                    }
                    break;
                case CrmAuditTrail::ASSIGNED:
                    self::add($raw, $actor, $event->actor_name, 'assigned_given');
                    self::add($raw, (int) ($data['to_id'] ?? 0), $data['to_name'] ?? null, 'assigned_received');
                    break;
                case CrmAuditTrail::MOVED:
                    self::add($raw, $actor, $event->actor_name, 'moved_out');
                    $label = (string) ($data['to_label'] ?? CrmInboxAreas::label($data['to_area'] ?? null));
                    $raw[$actor]['moved_to'][$label] = ($raw[$actor]['moved_to'][$label] ?? 0) + 1;
                    break;
                case CrmAuditTrail::RELAYED:
                    self::add($raw, (int) ($data['to_id'] ?? 0), $data['to_name'] ?? null, 'relays_in');
                    self::add($raw, (int) ($data['from_id'] ?? 0), $data['from_name'] ?? null, 'relays_out');
                    break;
                case CrmAuditTrail::FINISHED:
                case CrmAuditTrail::RELEASED:
                    self::add($raw, $actor, $event->actor_name, $event->event === CrmAuditTrail::FINISHED ? 'finished' : 'released');
                    $outcome = is_string($data['outcome'] ?? null) ? $data['outcome'] : null;
                    $enum = $outcome !== null ? CrmCaseOutcome::tryFrom($outcome) : null;
                    $key = $outcome !== null ? ($enum?->label() ?? $outcome) : 'Sin resultado';
                    $raw[$actor]['outcomes'][$key] = ($raw[$actor]['outcomes'][$key] ?? 0) + 1;
                    if ($enum?->isWon() === true) {
                        self::add($raw, $actor, $event->actor_name, 'won');
                    }
                    break;
                case CrmAuditTrail::CLOSED:
                    self::add($raw, $actor, $event->actor_name, ($data['forced'] ?? false) === true ? 'force_closed' : 'closed');
                    break;
            }
        }
    }

    /**
     * Avisos que se le mostraron: «dejado pasar» = nadie tomó el caso (terminó sin atenderse o lleva más de
     * {@see self::MISSED_AFTER_MINUTES} min esperando); «lo tomó otro» va aparte y no es una falta. Un aviso
     * recién mostrado todavía no cuenta. Las tomas se buscan en todo el caso, no solo dentro del periodo.
     *
     * @param  array<int, array<string, mixed>>  $raw
     * @param  array{0: string, 1: string}  $range
     */
    private static function missedAlerts(array &$raw, array $range, string $inbox, ?int $onlyUserId): void
    {
        $takes = "'".CrmAuditTrail::TAKEN."','".CrmAuditTrail::ALERT_TAKEN."'";
        $ends = "'".CrmAuditTrail::FINISHED."','".CrmAuditTrail::RELEASED."','".CrmAuditTrail::CLOSED."'";

        $pairs = self::scoped(DB::table('crm_audit_events as s'), $inbox, 's.handoff_id')
            ->where('s.event', CrmAuditTrail::ALERT_SHOWN)
            ->whereBetween('s.occurred_at', $range)
            ->whereNotNull('s.actor_id')
            ->when($onlyUserId !== null, fn ($query) => $query->where('s.actor_id', $onlyUserId))
            ->groupBy('s.actor_id', 's.handoff_id')
            ->selectRaw('s.actor_id as actor_id, MIN(s.occurred_at) as shown_at,'
                ." CASE WHEN EXISTS (SELECT 1 FROM crm_audit_events t WHERE t.handoff_id = s.handoff_id AND t.event IN ({$takes}) AND t.actor_id = s.actor_id) THEN 1 ELSE 0 END as own,"
                ." CASE WHEN EXISTS (SELECT 1 FROM crm_audit_events t WHERE t.handoff_id = s.handoff_id AND t.event IN ({$takes})) THEN 1 ELSE 0 END as taken_any,"
                ." CASE WHEN EXISTS (SELECT 1 FROM crm_audit_events x WHERE x.handoff_id = s.handoff_id AND x.event IN ({$ends})) THEN 1 ELSE 0 END as ended");

        $stale = CrmAuditTrail::stamp(Carbon::now()->subMinutes(self::MISSED_AFTER_MINUTES));

        DB::query()->fromSub($pairs, 'p')
            ->groupBy('actor_id')
            ->selectRaw('actor_id, SUM(CASE WHEN own = 0 AND taken_any = 0 AND (ended > 0 OR shown_at < ?) THEN 1 ELSE 0 END) as missed, SUM(CASE WHEN own = 0 AND taken_any > 0 THEN 1 ELSE 0 END) as by_other', [$stale])
            ->get()
            ->each(function (object $row) use (&$raw): void {
                $user = (int) $row->actor_id;
                $raw[$user]['alerts_missed'] = (int) $row->missed;
                $raw[$user]['alerts_taken_by_other'] = (int) $row->by_other;
            });
    }

    /**
     * Primera respuesta: desde que tomó el caso hasta su primer mensaje al cliente en ese caso.
     *
     * @param  array<int, array<string, mixed>>  $raw
     * @param  array{0: string, 1: string}  $range
     */
    private static function firstReplies(array &$raw, array $range, string $inbox, ?int $onlyUserId): void
    {
        self::scoped(DB::table('crm_audit_events as t'), $inbox, 't.handoff_id')
            ->join('crm_audit_events as m', function ($join): void {
                $join->on('m.handoff_id', '=', 't.handoff_id')
                    ->on('m.actor_id', '=', 't.actor_id')
                    ->on('m.occurred_at', '>=', 't.occurred_at')
                    ->where('m.event', CrmAuditTrail::MESSAGE);
            })
            ->where('t.event', CrmAuditTrail::TAKEN)
            ->whereBetween('t.occurred_at', $range)
            ->whereRaw(self::json('direction', 'm.data').' = ?', ['out'])
            ->whereIn(DB::raw(self::json('kind', 'm.data')), CrmHandoffReply::HUMAN)
            ->when($onlyUserId !== null, fn ($query) => $query->where('t.actor_id', $onlyUserId))
            ->groupBy('t.id', 't.actor_id', 't.occurred_at')
            ->selectRaw('t.actor_id as actor_id, t.occurred_at as taken_at, MIN(m.occurred_at) as done_at')
            ->get()
            ->each(function (object $row) use (&$raw): void {
                $raw[(int) $row->actor_id]['first_reply'][] = max(0, Carbon::parse($row->done_at)->getTimestamp() - Carbon::parse($row->taken_at)->getTimestamp());
            });
    }

    /**
     * Duración: desde que tomó el caso hasta que lo finalizó, lo devolvió al bot, se cerró o él lo traspasó.
     *
     * @param  array<int, array<string, mixed>>  $raw
     * @param  array{0: string, 1: string}  $range
     */
    private static function handlingTimes(array &$raw, array $range, string $inbox, ?int $onlyUserId): void
    {
        self::scoped(DB::table('crm_audit_events as t'), $inbox, 't.handoff_id')
            ->join('crm_audit_events as e', function ($join): void {
                $join->on('e.handoff_id', '=', 't.handoff_id')
                    ->on('e.occurred_at', '>=', 't.occurred_at')
                    ->whereIn('e.event', [CrmAuditTrail::FINISHED, CrmAuditTrail::RELEASED, CrmAuditTrail::CLOSED, CrmAuditTrail::RELAYED]);
            })
            ->where('t.event', CrmAuditTrail::TAKEN)
            ->whereBetween('t.occurred_at', $range)
            ->whereRaw('(e.event <> ? OR '.self::json('from_id', 'e.data').' = t.actor_id)', [CrmAuditTrail::RELAYED])
            ->when($onlyUserId !== null, fn ($query) => $query->where('t.actor_id', $onlyUserId))
            ->groupBy('t.id', 't.actor_id', 't.occurred_at')
            ->selectRaw('t.actor_id as actor_id, t.occurred_at as taken_at, MIN(e.occurred_at) as done_at')
            ->get()
            ->each(function (object $row) use (&$raw): void {
                $raw[(int) $row->actor_id]['handle'][] = max(0, Carbon::parse($row->done_at)->getTimestamp() - Carbon::parse($row->taken_at)->getTimestamp());
            });
    }

    /**
     * @param  array<int, array<string, mixed>>  $raw
     * @param  array{0: string, 1: string}  $range
     */
    private static function messagesSent(array &$raw, array $range, string $inbox, ?int $onlyUserId): void
    {
        self::scoped(DB::table('crm_audit_events'), $inbox)
            ->where('event', CrmAuditTrail::MESSAGE)
            ->whereBetween('occurred_at', $range)
            ->whereNotNull('actor_id')
            ->when($onlyUserId !== null, fn ($query) => $query->where('actor_id', $onlyUserId))
            ->whereRaw(self::json('direction').' = ?', ['out'])
            ->whereIn(DB::raw(self::json('kind')), CrmHandoffReply::HUMAN)
            ->groupBy('actor_id')
            ->selectRaw('actor_id, COUNT(*) as total, COUNT(DISTINCT handoff_id) as cases, SUM(CASE WHEN '.self::json('file.sha256').' IS NOT NULL THEN 1 ELSE 0 END) as files')
            ->get()
            ->each(function (object $row) use (&$raw): void {
                $user = (int) $row->actor_id;
                $raw[$user]['messages'] = (int) $row->total;
                $raw[$user]['messaged_cases'] = (int) $row->cases;
                $raw[$user]['files_sent'] = (int) $row->files;
            });
    }

    /**
     * Limita a los casos de una bandeja (por su área actual; Negocios incluye los que no tienen área).
     */
    private static function scoped(QueryBuilder $query, string $inbox, string $column = 'handoff_id'): QueryBuilder
    {
        if ($inbox === '' || ! isset(self::INBOXES[$inbox])) {
            return $query;
        }

        $areas = CrmInboxAreas::forPanel($inbox);

        return $query->whereIn($column, DB::table('crm_handoff_envelopes')
            ->where(fn ($inner) => $inner->whereIn('area', $areas)->when($inbox === 'business', fn ($business) => $business->orWhereNull('area')))
            ->select('handoff_id'));
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array{available: int, busy: int, away: int, offline: int, first: ?int, last: ?int}|null  $presence
     * @return array<string, mixed>
     */
    private static function summarize(int $userId, array $values, ?array $presence): array
    {
        $count = fn (string $key): int => (int) ($values[$key] ?? 0);
        $taken = $count('taken');
        $attended = $taken + $count('relays_in');
        $connected = $presence !== null ? $presence['available'] + $presence['busy'] : 0;
        $shown = $count('alerts_shown');
        $closedWithOutcome = $count('finished') + $count('released');
        $movedTo = $values['moved_to'] ?? [];
        arsort($movedTo);
        $outcomes = $values['outcomes'] ?? [];
        arsort($outcomes);

        return [
            'id' => $userId,
            'name' => (string) ($values['name'] ?? (CrmAuditTrail::name($userId) ?? 'Usuario #'.$userId)),
            'attended' => $attended,
            'taken' => $taken,
            'taken_from_alert' => $count('taken_from_alert'),
            'assigned_received' => $count('assigned_received'),
            'assigned_given' => $count('assigned_given'),
            'relays_in' => $count('relays_in'),
            'relays_out' => $count('relays_out'),
            'moved_out' => $count('moved_out'),
            'moved_to' => $movedTo,
            'derived' => $count('moved_out') + $count('relays_out'),
            'finished' => $count('finished'),
            'released' => $count('released'),
            'closed' => $count('closed'),
            'force_closed' => $count('force_closed'),
            'won' => $count('won'),
            'conversion' => $closedWithOutcome > 0 ? (int) round($count('won') / $closedWithOutcome * 100) : null,
            'outcomes' => $outcomes,
            'follow_ups' => $count('follow_ups'),
            'messages' => $count('messages'),
            'messaged_cases' => $count('messaged_cases'),
            'files_sent' => $count('files_sent'),
            'farmadoc' => $count('farmadoc'),
            'failed' => $count('failed'),
            'alerts_shown' => $shown,
            'alerts_snoozed' => $count('alerts_snoozed'),
            'alerts_opened' => $count('alerts_opened'),
            'alerts_dismissed' => $count('alerts_dismissed'),
            'alerts_missed' => $count('alerts_missed'),
            'alerts_taken_by_other' => $count('alerts_taken_by_other'),
            'alert_take_rate' => $shown > 0 ? (int) round($count('taken_from_alert') / $shown * 100) : null,
            'reaction_median' => self::median($values['reaction'] ?? []),
            'first_reply_median' => self::median($values['first_reply'] ?? []),
            'handle_median' => self::median($values['handle'] ?? []),
            'available_seconds' => $presence['available'] ?? 0,
            'busy_seconds' => $presence['busy'] ?? 0,
            'away_seconds' => $presence['away'] ?? 0,
            'offline_seconds' => $presence['offline'] ?? 0,
            'connected_seconds' => $connected,
            'first_seen' => $presence['first'] ?? null,
            'last_seen' => $presence['last'] ?? null,
            'per_hour' => $connected >= 600 ? round($attended / ($connected / 3600), 1) : null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private static function team(array $rows): array
    {
        $sum = fn (string $key): int => (int) array_sum(array_column($rows, $key));
        $connected = $sum('connected_seconds');
        $shown = $sum('alerts_shown');
        $closedWithOutcome = $sum('finished') + $sum('released');

        return [
            'name' => 'Equipo (todos)',
            'analysts' => count($rows),
            'attended' => $sum('attended'),
            'taken' => $sum('taken'),
            'taken_from_alert' => $sum('taken_from_alert'),
            'assigned_received' => $sum('assigned_received'),
            'relays_in' => $sum('relays_in'),
            'relays_out' => $sum('relays_out'),
            'moved_out' => $sum('moved_out'),
            'derived' => $sum('derived'),
            'finished' => $sum('finished'),
            'released' => $sum('released'),
            'closed' => $sum('closed'),
            'force_closed' => $sum('force_closed'),
            'won' => $sum('won'),
            'conversion' => $closedWithOutcome > 0 ? (int) round($sum('won') / $closedWithOutcome * 100) : null,
            'follow_ups' => $sum('follow_ups'),
            'messages' => $sum('messages'),
            'files_sent' => $sum('files_sent'),
            'farmadoc' => $sum('farmadoc'),
            'failed' => $sum('failed'),
            'alerts_shown' => $shown,
            'alerts_snoozed' => $sum('alerts_snoozed'),
            'alerts_missed' => $sum('alerts_missed'),
            'alert_take_rate' => $shown > 0 ? (int) round($sum('taken_from_alert') / $shown * 100) : null,
            'connected_seconds' => $connected,
            'available_seconds' => $sum('available_seconds'),
            'busy_seconds' => $sum('busy_seconds'),
            'away_seconds' => $sum('away_seconds'),
            'per_hour' => $connected >= 600 ? round($sum('attended') / ($connected / 3600), 1) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function timelineLabel(string $event, array $data, bool $isMine, int $userId): string
    {
        if ($event === CrmAuditTrail::RELAYED) {
            return (int) ($data['to_id'] ?? 0) === $userId ? 'Recibió un caso por traspaso' : 'Traspasó un caso';
        }

        if ($event === CrmAuditTrail::ASSIGNED && ! $isMine) {
            return 'Le asignaron un caso';
        }

        return match ($event) {
            CrmAuditTrail::MESSAGE => 'Escribió al cliente',
            CrmAuditTrail::MOVED => 'Derivó el caso a otra área',
            CrmAuditTrail::ASSIGNED => 'Asignó un caso a '.($data['to_name'] ?? 'un analista'),
            default => CrmAuditTrail::LABELS[$event] ?? ucfirst(str_replace('_', ' ', $event)),
        };
    }

    private static function clientName(?CrmHandoffEnvelope $envelope): string
    {
        $name = trim((string) ($envelope?->getAttribute('p_name') ?? ''));

        return $name !== '' && $name !== 'null' ? $name : 'Sin nombre';
    }

    /**
     * @param  array<int, array<string, mixed>>  $raw
     */
    private static function add(array &$raw, int $userId, mixed $name, string $key): void
    {
        if ($userId <= 0) {
            return;
        }

        $raw[$userId][$key] = (int) ($raw[$userId][$key] ?? 0) + 1;

        if (is_string($name) && trim($name) !== '') {
            $raw[$userId]['name'] = trim($name);
        }
    }

    /**
     * @param  list<int>  $values
     */
    private static function median(array $values): ?int
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1 ? $values[$middle] : intdiv($values[$middle - 1] + $values[$middle], 2);
    }

    private static function json(string $key, string $column = 'data'): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "json_extract({$column}, '$.{$key}')"
            : "JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.{$key}'))";
    }
}
