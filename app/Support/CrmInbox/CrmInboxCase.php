<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use App\Models\CrmHandoffAttachment;
use App\Models\CrmHandoffEnvelope;
use App\Models\CrmHandoffMessage;
use Carbon\CarbonInterface;

/**
 * Arma lo que el analista lee de un sobre ya guardado. No consulta otras tablas.
 */
final class CrmInboxCase
{
    /**
     * Mensajes del hilo que se pintan: los más recientes. En una conversación larga, lo viejo no cabe ni ayuda.
     */
    public const THREAD_LIMIT = 150;

    /**
     * @return array{
     *     handoff_id: string,
     *     name: string,
     *     phone: string,
     *     phone_label: string,
     *     lid: bool,
     *     area: ?string,
     *     area_label: string,
     *     line_label: ?string,
     *     last_line: string,
     *     waiting: string,
     *     waiting_since: ?int,
     *     taken: bool,
     *     taken_by: ?int,
     *     assigned_to: ?int,
     *     assignee: ?string,
     *     follow_up_at: ?int,
     *     follow_up_label: ?string,
     *     follow_up_note: ?string,
     *     follow_up_due: bool
     * }
     */
    public static function row(CrmHandoffEnvelope $envelope, CarbonInterface $now, ?string $assignee = null): array
    {
        $payload = self::payload($envelope);
        $since = $envelope->last_customer_at ?? $envelope->accepted_at;

        return [
            'handoff_id' => (string) $envelope->handoff_id,
            'name' => self::name($payload),
            'phone' => (string) $envelope->phone,
            'phone_label' => CrmWhatsappLid::is((string) $envelope->phone, $payload) ? CrmWhatsappLid::label() : self::phoneLabel((string) $envelope->phone),
            'lid' => CrmWhatsappLid::is((string) $envelope->phone, $payload),
            'area' => $envelope->area,
            'area_label' => CrmInboxAreas::label($envelope->area),
            'line_label' => CrmEvolutionLines::caseLineLabel($payload['phone_number_id'] ?? null),
            'last_line' => self::excerpt(self::visibleLine($envelope, $payload)),
            'waiting' => self::waiting($since, $now),
            'waiting_since' => $since?->getTimestamp(),
            'taken' => $envelope->taken_at !== null,
            'taken_by' => $envelope->taken_at !== null && $envelope->taken_by !== null ? (int) $envelope->taken_by : null,
            'assigned_to' => $envelope->taken_at === null && $envelope->assigned_to !== null ? (int) $envelope->assigned_to : null,
            'assignee' => $envelope->taken_at === null ? $assignee : null,
            'follow_up_at' => $envelope->follow_up_at?->getTimestamp(),
            'follow_up_label' => CrmHandoffFollowUp::label($envelope->follow_up_at, $now instanceof \Illuminate\Support\Carbon ? $now : null),
            'follow_up_note' => $envelope->follow_up_at !== null ? $envelope->follow_up_note : null,
            'follow_up_due' => $envelope->follow_up_at !== null && $envelope->follow_up_at->getTimestamp() <= $now->getTimestamp(),
        ];
    }

    /**
     * @return array{
     *     handoff_id: string,
     *     name: string,
     *     phone: string,
     *     phone_label: string,
     *     area: ?string,
     *     area_label: string,
     *     last_line: string,
     *     waiting: string,
     *     waiting_since: ?int,
     *     taken: bool,
     *     taken_by: ?int,
     *     assigned_to: ?int,
     *     summary_lines: list<string>,
     *     context: array{motivo: ?string, necesidad: ?string, quote_control: ?string, quote_total: ?string},
     *     messages: list<array{author: string, text: string, time: ?string}>,
     *     quote_label: ?string,
     *     attention: list<array{id: string, text: string, time: string, author: string, role: string, status: string, document: bool, at: ?int, day: ?string, quote: ?array<string, mixed>}>,
     *     assignee: ?string,
     *     taker: ?string,
     *     timeline: list<array{time: string, label: string}>,
     *     accepted_time: ?string,
     *     lid_blocked: bool
     * }
     */
    public static function detail(CrmHandoffEnvelope $envelope, CarbonInterface $now, ?string $assignee = null, ?string $taker = null): array
    {
        $payload = self::payload($envelope);
        $row = self::row($envelope, $now, $assignee);

        return [
            ...$row,
            'last_line' => self::visibleLine($envelope, $payload),
            'summary_lines' => self::summaryLines($payload, $envelope->motivo),
            'context' => self::context($payload, $envelope->motivo),
            'messages' => self::messages($payload),
            'quote_label' => self::quoteLabel($payload['cotizacion'] ?? null),
            'attention' => self::attention($envelope),
            'taker' => $row['taken'] ? $taker : null,
            'timeline' => self::timeline($envelope, $row['area_label'], $row['assignee'], $taker, $now),
            'accepted_time' => $envelope->accepted_at?->copy()->timezone('America/Caracas')->format('H:i'),
            'lid_blocked' => $row['lid'] && CrmWhatsappLid::blocks((string) $envelope->handoff_id, (string) $envelope->phone, $payload),
        ];
    }

    /**
     * Lo mismo que el resumen, en piezas: la vista lo muestra como etiquetas y no como texto corrido.
     *
     * @param  array<string, mixed>  $payload
     * @return array{motivo: ?string, necesidad: ?string, quote_control: ?string, quote_total: ?string}
     */
    private static function context(array $payload, ?string $motivo): array
    {
        $quote = is_array($payload['cotizacion'] ?? null) ? $payload['cotizacion'] : [];
        $control = trim((string) ($quote['control'] ?? ''));
        $total = $quote['total'] ?? null;
        $reason = trim((string) ($payload['motivo'] ?? $motivo ?? ''));
        $need = trim((string) ($payload['necesidad'] ?? ''));

        return [
            'motivo' => $reason !== '' ? $reason : null,
            'necesidad' => $need !== '' ? $need : null,
            'quote_control' => $control !== '' ? $control : null,
            'quote_total' => is_numeric($total) ? number_format((float) $total, 2, ',', '.') : null,
        ];
    }

    /**
     * Recorrido del caso con las marcas que ya guarda el sobre. Sin consultas extra.
     *
     * @return list<array{time: string, label: string}>
     */
    private static function timeline(CrmHandoffEnvelope $envelope, string $areaLabel, ?string $assignee, ?string $taker, CarbonInterface $now): array
    {
        $events = [];

        if ($envelope->accepted_at !== null) {
            $events[] = [$envelope->accepted_at, 'SolIA lo pasó a '.$areaLabel];
        }

        if ($envelope->assigned_at !== null && $assignee !== null) {
            $events[] = [$envelope->assigned_at, 'Marcado para '.$assignee];
        }

        if ($envelope->taken_at !== null) {
            $events[] = [$envelope->taken_at, $taker !== null && $taker !== '' ? 'Lo tomó '.$taker : 'Tomado por un analista'];
        }

        if ($envelope->first_reply_at !== null) {
            $events[] = [$envelope->first_reply_at, 'Primera respuesta del equipo'];
        }

        if ($envelope->last_customer_at !== null) {
            $events[] = [$envelope->last_customer_at, 'Último mensaje del cliente'];
        }

        usort($events, fn (array $a, array $b): int => $a[0]->getTimestamp() <=> $b[0]->getTimestamp());
        $today = $now->copy()->timezone('America/Caracas')->toDateString();

        return array_map(function (array $event) use ($today): array {
            $local = $event[0]->copy()->timezone('America/Caracas');

            return [
                'time' => $local->toDateString() === $today ? $local->format('H:i') : $local->format('d/m H:i'),
                'label' => $event[1],
            ];
        }, $events);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function visibleLine(CrmHandoffEnvelope $envelope, array $payload): string
    {
        $latest = trim((string) $envelope->last_customer_text);

        if ($latest !== '') {
            return $latest;
        }

        return self::lastLine($payload, $envelope->motivo);
    }

    /**
     * @return list<array{id: string, text: string, time: string, author: string, role: string, status: string, document: bool, at: ?int, day: ?string, quote: ?array<string, mixed>}>
     */
    private static function attention(CrmHandoffEnvelope $envelope): array
    {
        $messages = CrmHandoffMessage::query()
            ->where(function ($query) use ($envelope): void {
                $query->where('handoff_id', $envelope->handoff_id)
                    ->orWhere(function ($query) use ($envelope): void {
                        $query->whereNull('handoff_id')->where('phone', $envelope->phone);
                    });
            })
            ->orderByDesc('id')
            ->limit(self::THREAD_LIMIT)
            ->get(['id', 'message_id', 'body', 'received_at', 'direction', 'kind', 'status', 'meta', 'delivered_at', 'read_at'])
            ->reverse()
            ->values();

        $attachmentIds = $messages
            ->filter(fn (CrmHandoffMessage $message): bool => $message->kind === CrmHandoffMedia::MESSAGE_KIND && is_array($message->meta))
            ->map(fn (CrmHandoffMessage $message): int => (int) ($message->meta['attachment_id'] ?? 0))
            ->filter()
            ->values()
            ->all();
        $attachments = $attachmentIds === [] ? collect() : CrmHandoffAttachment::query()
            ->whereIn('id', $attachmentIds)
            ->get(['id', 'media_type', 'mime_type', 'original_name', 'size_bytes', 'telemedicine_case_id', 'filed_at', 'filing_skipped', 'purged_at'])
            ->keyBy('id');

        return $messages
            ->map(fn (CrmHandoffMessage $message): array => self::attentionItem($message, $attachments->get((int) (is_array($message->meta) ? ($message->meta['attachment_id'] ?? 0) : 0))))
            ->all();
    }

    /**
     * @return array{id: int, type: string, type_label: string, name: string, size: string, previewable: bool, audio: bool, url: string, download_url: string, purged: bool, filed: ?string}
     */
    private static function mediaItem(CrmHandoffAttachment $attachment): array
    {
        $url = route('crm.attachments.show', ['attachment' => $attachment->id]);

        return [
            'id' => (int) $attachment->id,
            'type' => (string) $attachment->media_type,
            'type_label' => CrmHandoffMedia::typeLabel((string) $attachment->media_type),
            'name' => (string) $attachment->original_name,
            'size' => $attachment->sizeLabel(),
            'previewable' => $attachment->isPreviewableImage(),
            'audio' => $attachment->media_type === CrmHandoffAttachment::TYPE_AUDIO && $attachment->mime_type !== 'audio/amr',
            'url' => $url,
            'download_url' => $url.'?descargar=1',
            'purged' => $attachment->isPurged(),
            'filed' => match (true) {
                $attachment->filed_at !== null => 'Agregado al caso de telemedicina',
                (bool) $attachment->filing_skipped => 'Sin caso de telemedicina',
                default => null,
            },
        ];
    }

    /**
     * @return array{id: string, text: string, time: string, author: string, role: string, status: string, delivery: string, read_time: ?string, delivered_time: ?string, document: bool, at: ?int, day: ?string, quote: ?array<string, mixed>}
     */
    private static function attentionItem(CrmHandoffMessage $message, ?CrmHandoffAttachment $attachment = null): array
    {
        $kind = (string) ($message->kind ?: 'message');
        $direction = (string) ($message->direction ?: 'in');
        $role = 'in';
        $author = 'Cliente';

        if ($kind === 'note') {
            $role = 'note';
            $author = str_starts_with((string) $message->body, 'Relevo: ') ? 'Relevo' : 'Nota interna';
        } elseif ($direction === 'out') {
            $role = 'out';
            $author = 'Tú';
        }

        return [
            'id' => (string) $message->message_id,
            'text' => (string) $message->body,
            'time' => $message->received_at?->timezone('America/Caracas')->format('H:i') ?? '',
            'author' => $author,
            'role' => $role,
            'status' => (string) ($message->status ?: 'received'),
            'delivery' => self::delivery($message),
            'read_time' => $message->read_at?->timezone('America/Caracas')->format('H:i'),
            'delivered_time' => $message->delivered_at?->timezone('America/Caracas')->format('H:i'),
            'document' => $kind === 'quote',
            'kind' => $kind,
            'file' => $kind === 'document' && CrmOutgoingFile::isUpload(is_array($message->meta) ? $message->meta : null) ? CrmOutgoingFile::item($message) : null,
            'caption' => $kind === 'document' && is_array($message->meta) && CrmOutgoingFile::isUpload($message->meta) ? (string) ($message->meta['caption'] ?? '') : '',
            'library' => $kind === 'document' && is_array($message->meta) && ! CrmOutgoingFile::isUpload($message->meta) ? [
                'title' => mb_substr((string) ($message->meta['title'] ?? $message->body), 0, 80),
                'filename' => mb_substr((string) ($message->meta['filename'] ?? ''), 0, 120),
            ] : null,
            'at' => $message->received_at?->getTimestamp(),
            'day' => $message->received_at?->timezone('America/Caracas')->toDateString(),
            'quote' => $kind === 'quote' && is_array($message->meta) ? $message->meta : null,
            'media' => $kind === CrmHandoffMedia::MESSAGE_KIND && $attachment !== null ? self::mediaItem($attachment) : null,
        ];
    }

    /**
     * Estado de una respuesta del analista para el chat: enviado (✓), entregado (✓✓ gris) o leído
     * (✓✓ azul). Lo que no salió de aquí, o no salió aún, queda en blanco.
     */
    private static function delivery(CrmHandoffMessage $message): string
    {
        if ($message->direction !== 'out' || $message->kind === 'note' || $message->status !== 'sent') {
            return '';
        }

        return match (true) {
            $message->read_at !== null => 'read',
            $message->delivered_at !== null => 'delivered',
            default => 'sent',
        };
    }

    public static function phoneLabel(string $digits): string
    {
        $digits = preg_replace('/\D+/', '', $digits) ?? '';

        if (strlen($digits) === 12 && str_starts_with($digits, '58')) {
            return '+58 '.substr($digits, 2, 3).' '.substr($digits, 5, 3).' '.substr($digits, 8, 4);
        }

        return $digits;
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(CrmHandoffEnvelope $envelope): array
    {
        return is_array($envelope->payload) ? $envelope->payload : [];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function name(array $payload): string
    {
        $name = trim((string) ($payload['name'] ?? ''));

        return $name !== '' ? $name : 'Sin nombre';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function lastLine(array $payload, ?string $motivo): string
    {
        $latest = trim((string) ($payload['ultimo_mensaje'] ?? ''));

        if ($latest !== '') {
            return $latest;
        }

        $messages = self::messages($payload);

        for ($index = count($messages) - 1; $index >= 0; $index--) {
            if ($messages[$index]['author'] === 'Cliente' && $messages[$index]['text'] !== '') {
                return $messages[$index]['text'];
            }
        }

        $motivo = trim((string) $motivo);

        return $motivo !== '' ? $motivo : 'Sin mensaje del cliente';
    }

    private static function excerpt(string $text): string
    {
        if (mb_strlen($text) <= 120) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, 117)).'…';
    }

    private static function waiting(?CarbonInterface $acceptedAt, CarbonInterface $now): string
    {
        if ($acceptedAt === null) {
            return 'sin hora de llegada';
        }

        return $acceptedAt->locale('es')->diffForHumans($now, [
            'syntax' => CarbonInterface::DIFF_RELATIVE_TO_NOW,
            'parts' => 1,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private static function summaryLines(array $payload, ?string $motivo): array
    {
        $lines = [];
        $motivo = trim((string) ($payload['motivo'] ?? $motivo ?? ''));
        $necesidad = trim((string) ($payload['necesidad'] ?? ''));
        $quote = self::quoteLabel($payload['cotizacion'] ?? null);

        if ($motivo !== '') {
            $lines[] = 'Motivo: '.$motivo;
        }

        if ($necesidad !== '') {
            $lines[] = 'Necesidad: '.$necesidad;
        }

        if ($quote !== null) {
            $lines[] = 'Propuesta: '.$quote;
        }

        if ($lines === []) {
            $lines[] = 'El bot no dejó un resumen.';
        }

        return array_slice($lines, 0, 3);
    }

    private static function quoteLabel(mixed $quote): ?string
    {
        if (! is_array($quote)) {
            return null;
        }

        $control = trim((string) ($quote['control'] ?? ''));
        $total = $quote['total'] ?? null;
        $parts = [];

        if ($control !== '') {
            $parts[] = $control;
        }

        if (is_numeric($total)) {
            $parts[] = number_format((float) $total, 2, ',', '.');
        }

        if ($parts === []) {
            return null;
        }

        return implode(' · ', $parts);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{author: string, text: string, time: ?string}>
     */
    private static function messages(array $payload): array
    {
        $raw = $payload['mensajes'] ?? null;

        if (! is_array($raw)) {
            return [];
        }

        $messages = [];

        foreach ($raw as $message) {
            if (! is_array($message)) {
                continue;
            }

            $text = trim((string) ($message['text'] ?? ''));

            if ($text === '') {
                continue;
            }

            $time = trim((string) ($message['hora'] ?? ''));

            $messages[] = [
                'author' => self::author($message['direction'] ?? null),
                'text' => $text,
                'time' => $time !== '' ? $time : null,
            ];
        }

        return $messages;
    }

    private static function author(mixed $direction): string
    {
        $direction = strtolower(trim((string) $direction));

        if (in_array($direction, ['in', 'inbound', 'user', 'customer'], true)) {
            return 'Cliente';
        }

        if (in_array($direction, ['out', 'outbound', 'bot', 'assistant'], true)) {
            return 'Bot';
        }

        return 'Mensaje';
    }
}
