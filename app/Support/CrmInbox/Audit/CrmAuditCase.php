<?php

declare(strict_types=1);

namespace App\Support\CrmInbox\Audit;

use App\Enums\CrmCaseOutcome;
use App\Models\CrmAuditEvent;
use App\Models\CrmHandoffEnvelope;
use App\Models\CrmHandoffMessage;
use App\Support\CrmInbox\CrmHandoffReply;
use App\Support\CrmInbox\CrmInboxAreas;
use App\Support\CrmInbox\CrmInboxCase;
use App\Support\CrmInbox\CrmInboxDirectory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Expediente de auditoría de un caso: cliente, conversación previa con el bot, conversación con
 * los analistas (copia de la bitácora, no de la bandeja), quién tuvo el caso en cada tramo, tiempos
 * y la verificación de integridad. Todo sale de `crm_audit_events`; la bandeja solo aporta el
 * estado de entrega de cada mensaje y sirve para detectar diferencias.
 */
final class CrmAuditCase
{
    public const TIMEZONE = 'America/Caracas';

    /**
     * @return array<string, mixed>|null
     */
    public static function build(string $handoffId): ?array
    {
        /** @var Collection<int, CrmAuditEvent> $events */
        $events = CrmAuditEvent::query()->where('handoff_id', $handoffId)->orderBy('occurred_at')->orderBy('id')->get();
        $envelope = CrmHandoffEnvelope::query()->where('handoff_id', $handoffId)->first();

        if ($events->isEmpty() && $envelope === null) {
            return null;
        }

        $arrival = $events->firstWhere('event', CrmAuditTrail::ARRIVED);
        $payload = $arrival !== null ? ($arrival->payload()['payload'] ?? []) : [];
        $payload = is_array($payload) && $payload !== [] ? $payload : ($envelope !== null && is_array($envelope->payload) ? $envelope->payload : []);

        $messageEvents = $events->where('event', CrmAuditTrail::MESSAGE)->values();
        $current = CrmHandoffMessage::query()
            ->where('handoff_id', $handoffId)
            ->get(['id', 'body', 'status', 'delivered_at', 'read_at', 'direction', 'kind', 'user_id'])
            ->keyBy('id');

        $segments = self::segments($events);
        $conversation = self::conversation($messageEvents, $current, $segments);
        $timeline = self::timeline($events);
        $integrity = self::integrity($events, $messageEvents, $current, $envelope);
        $times = self::times($events, $conversation);
        $phone = (string) ($envelope?->phone ?? ($arrival?->payload()['phone'] ?? ''));

        return [
            'handoff_id' => $handoffId,
            'exists' => $envelope !== null,
            'area' => CrmInboxAreas::label($envelope?->area ?? ($arrival?->payload()['area'] ?? null)),
            'motivo' => (string) ($envelope?->motivo ?? ($arrival?->payload()['motivo'] ?? '')),
            'client' => self::client($payload, $phone),
            'bot' => self::botTranscript($payload),
            'conversation' => $conversation,
            'timeline' => $timeline,
            'segments' => array_map(fn (array $segment): array => [
                ...$segment,
                'from_label' => self::when($segment['from']),
                'to_label' => $segment['to'] !== null ? self::when($segment['to']) : 'En curso',
                'duration' => self::duration($segment['to'] !== null ? $segment['to'] - $segment['from'] : null),
            ], $segments),
            'times' => $times,
            'outcome' => self::outcome($events),
            'status' => self::status($envelope, $events),
            'integrity' => $integrity,
            'participants' => array_values(array_unique(array_filter(array_map(fn (array $segment): ?int => $segment['user_id'], $segments)))),
            'head' => [
                'seq_to' => (int) ($events->max('seal_seq') ?? 0),
                'chain' => hash('sha256', $events->whereNotNull('hash')->sortBy('seal_seq')->pluck('hash')->implode('')),
            ],
        ];
    }

    /**
     * Quién tuvo el caso y en qué tramo: desde que lo toma (o lo recibe en un traspaso) hasta que lo
     * entrega, lo devuelve al bot o lo finaliza.
     *
     * @param  Collection<int, CrmAuditEvent>  $events
     * @return list<array{user_id: int|null, name: string, from: int, to: int|null, via: string, end: string|null, source: string}>
     */
    public static function segments(Collection $events): array
    {
        $segments = [];
        $open = null;

        foreach ($events as $event) {
            $at = $event->occurred_at?->getTimestamp() ?? 0;
            $data = $event->payload();

            if ($event->event === CrmAuditTrail::TAKEN && $open === null) {
                $open = ['user_id' => $event->actor_id, 'name' => $event->actor_name ?? 'Sin nombre', 'from' => $at, 'to' => null, 'via' => 'Tomó el caso', 'end' => null, 'source' => (string) $event->source];

                continue;
            }

            if ($event->event === CrmAuditTrail::RELAYED) {
                $to = isset($data['to_id']) ? (int) $data['to_id'] : null;

                if ($open !== null) {
                    $open['to'] = $at;
                    $open['end'] = 'Traspasó a '.($data['to_name'] ?? 'otro analista');
                    $segments[] = $open;
                }

                $open = ['user_id' => $to, 'name' => (string) ($data['to_name'] ?? CrmAuditTrail::name($to) ?? 'Sin nombre'), 'from' => $at, 'to' => null, 'via' => 'Recibió el traspaso'.(! empty($event->actor_name) ? ' de '.$event->actor_name : ''), 'end' => null, 'source' => (string) $event->source];

                continue;
            }

            if (in_array($event->event, [CrmAuditTrail::RELEASED, CrmAuditTrail::FINISHED, CrmAuditTrail::CLOSED], true) && $open !== null) {
                $open['to'] = $at;
                $open['end'] = ($data['forced'] ?? false) === true ? 'Cierre forzado (SUPERADMIN)' : CrmAuditTrail::LABELS[$event->event];
                $segments[] = $open;
                $open = null;
            }
        }

        if ($open !== null) {
            $segments[] = $open;
        }

        return $segments;
    }

    /**
     * Quién tenía el caso en un instante.
     *
     * @param  list<array{user_id: int|null, from: int, to: int|null}>  $segments
     */
    public static function holderAt(array $segments, int $at): ?int
    {
        foreach ($segments as $segment) {
            if ($at >= $segment['from'] && ($segment['to'] === null || $at < $segment['to'])) {
                return $segment['user_id'];
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, CrmAuditEvent>  $messageEvents
     * @param  Collection<int, CrmHandoffMessage>  $current
     * @param  list<array<string, mixed>>  $segments
     * @return list<array<string, mixed>>
     */
    private static function conversation(Collection $messageEvents, Collection $current, array $segments): array
    {
        $rows = [];

        foreach ($messageEvents as $event) {
            $data = $event->payload();
            $live = $event->message_id !== null ? $current->get($event->message_id) : null;
            $direction = (string) ($data['direction'] ?? 'in');
            $kind = (string) ($data['kind'] ?? 'message');
            $at = $event->occurred_at?->getTimestamp() ?? 0;

            $rows[] = [
                'id' => (int) $event->id,
                'at' => $at,
                'time' => self::when($at, true),
                'direction' => $direction,
                'kind' => $kind,
                'kind_label' => self::kindLabel($direction, $kind, is_array($data['file'] ?? null) ? $data['file'] : null),
                'author' => $direction === 'in' ? 'Cliente' : ($event->actor_name ?? ($kind === 'note' ? 'Sistema' : 'Sistema / bot')),
                'author_id' => $event->actor_id,
                'holder_id' => self::holderAt($segments, $at),
                'body' => (string) ($data['body'] ?? ''),
                'human' => $direction === 'out' && in_array($kind, CrmHandoffReply::HUMAN, true),
                'status' => self::statusLabel($live?->status ?? ($data['status'] ?? null), $direction, $live?->read_at !== null, $live?->delivered_at !== null),
                'changed' => $live !== null && (string) $live->body !== (string) ($data['body'] ?? ''),
                'missing' => $event->message_id !== null && $live === null,
                'source' => (string) $event->source,
            ];
        }

        return $rows;
    }

    /**
     * @param  Collection<int, CrmAuditEvent>  $events
     * @return list<array<string, mixed>>
     */
    private static function timeline(Collection $events): array
    {
        $rows = [];

        foreach ($events as $event) {
            if ($event->event === CrmAuditTrail::MESSAGE || $event->event === CrmAuditTrail::ALERT_SHOWN) {
                continue;
            }

            $data = $event->payload();
            $at = $event->occurred_at?->getTimestamp() ?? 0;

            $rows[] = [
                'id' => (int) $event->id,
                'seq' => $event->seal_seq,
                'event' => (string) $event->event,
                'label' => $event->event === CrmAuditTrail::CLOSED && ($data['forced'] ?? false) === true
                    ? 'Cierre forzado'
                    : (CrmAuditTrail::LABELS[$event->event] ?? ($event->event === 'caso_borrado' ? 'Caso borrado de la bandeja' : $event->event)),
                'actor' => $event->actor_name ?? ($event->actor_id !== null ? 'Usuario #'.$event->actor_id : 'Sistema'),
                'time' => self::when($at, true),
                'at' => $at,
                'detail' => self::detail((string) $event->event, $data),
                'source' => (string) $event->source,
                'ip' => $event->ip,
                'sealed' => $event->hash !== null,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function detail(string $event, array $data): string
    {
        $outcome = isset($data['outcome']) && is_string($data['outcome']) ? (CrmCaseOutcome::tryFrom($data['outcome'])?->label() ?? $data['outcome']) : null;
        $outcomeText = $outcome !== null ? 'Resultado: '.$outcome.(! empty($data['outcome_note']) ? ' · «'.$data['outcome_note'].'»' : '') : 'Sin resultado registrado';
        $note = ! empty($data['note']) ? ' '.$data['note'] : '';

        return trim(match ($event) {
            CrmAuditTrail::ARRIVED => 'Área: '.CrmInboxAreas::label($data['area'] ?? null).(! empty($data['motivo']) ? ' · '.$data['motivo'] : ''),
            CrmAuditTrail::ASSIGNED => 'Asignado a '.($data['to_name'] ?? '—').$note,
            CrmAuditTrail::MOVED => 'A '.($data['to_label'] ?? CrmInboxAreas::label($data['to_area'] ?? null)).(isset($data['from_area']) ? ' (venía de '.CrmInboxAreas::label($data['from_area']).')' : '').$note,
            CrmAuditTrail::TAKEN => $note !== '' ? ltrim($note) : 'El bot quedó en silencio para este cliente.',
            CrmAuditTrail::RELAYED => 'De '.($data['from_name'] ?? 'nadie').' a '.($data['to_name'] ?? '—').'. '.($data['reason'] ?? ''),
            CrmAuditTrail::FOLLOW_UP_SET => 'Para '.(isset($data['at']) ? self::when(Carbon::parse((string) $data['at'])->getTimestamp()) : '—').(! empty($data['note']) ? ' · «'.$data['note'].'»' : ''),
            CrmAuditTrail::FOLLOW_UP_CLEARED => 'Quitado'.(isset($data['was_at']) ? ' (era para '.self::when(Carbon::parse((string) $data['was_at'])->getTimestamp()).')' : ''),
            CrmAuditTrail::CLOSED => ($data['forced'] ?? false) === true
                ? 'Cierre forzado por SUPERADMIN, sin escribirle al cliente'.(($data['was_taken'] ?? false) === true ? ' (estaba en atención)' : '').'. Razón: «'.mb_strimwidth((string) ($data['reason'] ?? ''), 0, 300, '…').'»'
                : $outcomeText.$note,
            CrmAuditTrail::RELEASED, CrmAuditTrail::FINISHED => $outcomeText.$note,
            CrmAuditTrail::MESSAGE_CHANGED => self::changeText($data),
            CrmAuditTrail::MESSAGE_FAILED => 'WhatsApp no confirmó la entrega ('.($data['attempts'] ?? 0).' intento(s)).',
            CrmAuditTrail::MESSAGE_DELETED => 'Se borró de la bandeja. Texto original: «'.mb_strimwidth((string) ($data['body'] ?? ''), 0, 300, '…').'»',
            CrmAuditTrail::ALERT_DISMISSED => 'No verá más este caso en la modal roja. Razón: «'.mb_strimwidth((string) ($data['reason'] ?? ''), 0, 300, '…').'»',
            CrmAuditTrail::ALERT_SHOWN => (($data['kind'] ?? '') === 'assign' ? 'Aviso de caso asignado' : (($data['kind'] ?? '') === 'move' ? 'Aviso de caso que llegó de otra área' : 'Aviso de caso nuevo')).' en la modal «Llegó una conversación».',
            CrmAuditTrail::ALERT_SNOOZED => ($data['modal'] ?? '') === 'espera' ? 'Pospuso 1 hora la modal roja de espera.' : 'Pulsó «Recordar en 1 min» en la modal de caso entrante.',
            CrmAuditTrail::ALERT_OPENED => 'Abrió el caso desde la modal sin tomarlo.',
            CrmAuditTrail::FARMADOC_REFERRED => 'Lo derivó a la Bandeja WhatsApp de Farmadoc'.(isset($data['reason']) && is_string($data['reason']) ? ' · motivo: '.$data['reason'] : '').(isset($data['conversation_id']) ? ' · caso #'.(int) $data['conversation_id'].' en Farmadoc' : '').(isset($data['files']) ? ' · '.(int) $data['files'].' archivo(s) enviados' : '').'.',
            CrmAuditTrail::ALERT_TAKEN => 'Tomó el caso desde la modal'.(isset($data['reaction_seconds']) ? ' a los '.self::duration((int) $data['reaction_seconds']).' de verlo.' : '.'),
            'caso_borrado' => 'El caso se borró de la bandeja. La bitácora conserva su historia.',
            default => '',
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function changeText(array $data): string
    {
        $before = is_array($data['before'] ?? null) ? $data['before'] : [];
        $after = is_array($data['after'] ?? null) ? $data['after'] : [];

        if (array_keys($after) === ['handoff_id']) {
            return 'El mensaje se unió a este caso (venía de la derivación '.($before['handoff_id'] ?? '—').').';
        }

        if (isset($after['body'])) {
            return 'Antes: «'.mb_strimwidth((string) ($before['body'] ?? ''), 0, 200, '…').'» · Ahora: «'.mb_strimwidth((string) $after['body'], 0, 200, '…').'»';
        }

        return 'Cambió: '.implode(', ', array_keys($after));
    }

    /**
     * @param  Collection<int, CrmAuditEvent>  $events
     * @param  Collection<int, CrmAuditEvent>  $messageEvents
     * @param  Collection<int, CrmHandoffMessage>  $current
     * @return array<string, mixed>
     */
    private static function integrity(Collection $events, Collection $messageEvents, Collection $current, ?CrmHandoffEnvelope $envelope): array
    {
        $chain = CrmAuditSealer::verifyEvents($events);
        $warnings = $chain['problems'];
        $logged = $messageEvents->pluck('message_id')->filter()->map(fn (mixed $id): int => (int) $id)->all();
        $unlogged = $current->keys()->map(fn (mixed $id): int => (int) $id)->diff($logged)->count();
        $changed = 0;
        $missing = 0;

        foreach ($messageEvents as $event) {
            $live = $event->message_id !== null ? $current->get($event->message_id) : null;

            if ($live === null) {
                $missing++;
            } elseif ((string) $live->body !== (string) ($event->payload()['body'] ?? '')) {
                $changed++;
            }
        }

        if ($missing > 0) {
            $warnings[] = $missing.' mensaje(s) ya no están en la bandeja. El expediente muestra el texto original guardado en la bitácora.';
        }

        if ($changed > 0) {
            $warnings[] = $changed.' mensaje(s) tienen en la bandeja un texto distinto al registrado. Se muestra el original.';
        }

        if ($unlogged > 0) {
            $warnings[] = $unlogged.' mensaje(s) de la bandeja aún no están en la bitácora (se agregan en la próxima revisión, en menos de un minuto).';
        }

        if ($envelope === null && $events->isNotEmpty()) {
            $warnings[] = 'El caso ya no existe en la bandeja. La bitácora conserva su historia completa.';
        }

        $rebuilt = $events->where('source', CrmAuditTrail::SOURCE_REBUILT)->count();
        $late = $events->where('source', CrmAuditTrail::SOURCE_LATE)->count();

        return [
            'ok' => $chain['ok'],
            'sealed' => $chain['sealed'],
            'unsealed' => $chain['unsealed'],
            'rebuilt' => $rebuilt,
            'late' => $late,
            'warnings' => $warnings,
            'tampered' => ! $chain['ok'],
        ];
    }

    /**
     * @param  Collection<int, CrmAuditEvent>  $events
     * @param  list<array<string, mixed>>  $conversation
     * @return array<string, string>
     */
    private static function times(Collection $events, array $conversation): array
    {
        $at = fn (string $event): ?int => $events->firstWhere('event', $event)?->occurred_at?->getTimestamp();
        $arrived = $at(CrmAuditTrail::ARRIVED);
        $taken = $at(CrmAuditTrail::TAKEN);
        $ended = $at(CrmAuditTrail::FINISHED) ?? $at(CrmAuditTrail::RELEASED) ?? $at(CrmAuditTrail::CLOSED);
        $firstReply = null;

        foreach ($conversation as $row) {
            if ($row['human'] && $taken !== null && $row['at'] >= $taken) {
                $firstReply = $row['at'];

                break;
            }
        }

        $customer = count(array_filter($conversation, fn (array $row): bool => $row['direction'] === 'in'));
        $human = count(array_filter($conversation, fn (array $row): bool => $row['human']));

        return [
            'Llegó' => $arrived !== null ? self::when($arrived, true) : '—',
            'Tomado' => $taken !== null ? self::when($taken, true) : 'No se tomó',
            'Espera hasta tomarlo' => self::duration($arrived !== null && $taken !== null ? $taken - $arrived : null),
            'Primera respuesta' => $firstReply !== null ? self::when($firstReply, true).' ('.self::duration($firstReply - (int) $taken).' después de tomarlo)' : '—',
            'Terminó' => $ended !== null ? self::when($ended, true) : 'Sigue abierto',
            'Duración de la atención' => self::duration($taken !== null && $ended !== null ? $ended - $taken : null),
            'Mensajes' => $customer.' del cliente · '.$human.' de analistas',
        ];
    }

    /**
     * @param  Collection<int, CrmAuditEvent>  $events
     */
    private static function outcome(Collection $events): string
    {
        $end = $events->first(fn (CrmAuditEvent $event): bool => in_array($event->event, [CrmAuditTrail::FINISHED, CrmAuditTrail::RELEASED, CrmAuditTrail::CLOSED], true));
        $value = $end?->payload()['outcome'] ?? null;

        if (! is_string($value) || $value === '') {
            return '—';
        }

        return CrmCaseOutcome::tryFrom($value)?->label() ?? $value;
    }

    /**
     * @param  Collection<int, CrmAuditEvent>  $events
     */
    private static function status(?CrmHandoffEnvelope $envelope, Collection $events): string
    {
        return match (true) {
            $envelope === null => 'Borrado de la bandeja',
            $envelope->finished_at !== null => 'Finalizado',
            $envelope->released_at !== null => 'Devuelto al bot',
            $envelope->closed_at !== null => 'Cerrado sin atender',
            $envelope->taken_at !== null => 'En atención',
            default => 'Esperando analista',
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{name: string, phone: string, phone_label: string, directory: string|null}
     */
    private static function client(array $payload, string $phone): array
    {
        $name = trim((string) ($payload['name'] ?? ''));
        $session = is_array($payload['sesion'] ?? null) ? $payload['sesion'] : [];
        $profile = trim((string) ($session['name'] ?? ''));
        $directory = null;

        try {
            $match = $phone !== '' ? CrmInboxDirectory::match($phone) : null;
            $directory = $match !== null ? match ($match['kind']) {
                'afiliado' => 'Afiliado individual: ',
                'afiliado_corporativo' => 'Afiliado corporativo: ',
                default => 'Agente: ',
            }.$match['name'] : null;
        } catch (Throwable) {
            $directory = null;
        }

        return [
            'name' => $name !== '' ? $name.($profile !== '' && $profile !== $name ? ' (WhatsApp: '.$profile.')' : '') : ($profile !== '' ? $profile : 'Sin nombre'),
            'phone' => $phone,
            'phone_label' => $phone !== '' ? CrmInboxCase::phoneLabel($phone) : '—',
            'directory' => $directory,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{author: string, text: string, time: string}>
     */
    private static function botTranscript(array $payload): array
    {
        $raw = is_array($payload['mensajes'] ?? null) ? $payload['mensajes'] : [];
        $rows = [];

        foreach ($raw as $message) {
            if (! is_array($message)) {
                continue;
            }

            $text = trim((string) ($message['text'] ?? ''));

            if ($text === '') {
                continue;
            }

            $rows[] = [
                'author' => ($message['direction'] ?? '') === 'in' ? 'Cliente' : 'Bot Sol',
                'text' => $text,
                'time' => trim((string) ($message['hora'] ?? '')),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>|null  $file  Archivo que el analista adjuntó desde su computadora.
     */
    private static function kindLabel(string $direction, string $kind, ?array $file = null): string
    {
        if ($file !== null && $direction === 'out') {
            return 'Archivo enviado: '.mb_substr((string) ($file['name'] ?? ''), 0, 80);
        }

        if ($direction === 'in') {
            return $kind === 'media' ? 'Adjunto del cliente' : 'Cliente';
        }

        return match ($kind) {
            'intro' => 'Saludo al tomar',
            'closing', 'finish' => 'Mensaje de cierre',
            'quote' => 'Cotización enviada',
            'document' => 'Documento enviado',
            'note' => 'Nota interna (el cliente no la ve)',
            default => 'Respuesta',
        };
    }

    private static function statusLabel(?string $status, string $direction, bool $read, bool $delivered): string
    {
        if ($direction === 'in') {
            return 'Recibido';
        }

        return match (true) {
            $status === 'failed' => 'No entregado',
            $read => 'Leído',
            $delivered => 'Entregado',
            $status === 'sent' => 'Enviado',
            $status === 'stored' => 'Interno',
            $status === 'pending' => 'Pendiente de envío',
            default => (string) ($status ?? '—'),
        };
    }

    public static function when(?int $timestamp, bool $seconds = false): string
    {
        if ($timestamp === null) {
            return '—';
        }

        return Carbon::createFromTimestamp($timestamp)->timezone(self::TIMEZONE)->format($seconds ? 'd/m/Y h:i:s a' : 'd/m/Y h:i a');
    }

    public static function duration(?int $seconds): string
    {
        if ($seconds === null || $seconds < 0) {
            return '—';
        }

        if ($seconds < 60) {
            return $seconds.' s';
        }

        $minutes = intdiv($seconds, 60);

        if ($minutes < 60) {
            return $minutes.' min'.($seconds % 60 > 0 && $minutes < 10 ? ' '.($seconds % 60).' s' : '');
        }

        $hours = intdiv($minutes, 60);

        if ($hours < 24) {
            return $hours.' h '.($minutes % 60).' min';
        }

        return intdiv($hours, 24).' d '.($hours % 24).' h';
    }
}
