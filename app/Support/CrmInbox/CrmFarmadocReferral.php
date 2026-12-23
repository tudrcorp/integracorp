<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use App\Enums\CrmCaseOutcome;
use App\Jobs\SendCrmAttachmentsToFarmadocJob;
use App\Models\CrmHandoffEnvelope;
use App\Models\CrmHandoffMessage;
use App\Models\User;
use App\Support\CrmInbox\Audit\CrmAuditTrail;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * «Derivar a Farmadoc»: el analista que tiene el caso lo pasa a la Bandeja WhatsApp de Farmadoc (farmasysdoc) por
 * la misma API que usa el bot con la opción 2.
 *
 * Orden, y nada se da por hecho sin confirmación:
 * 1. Farmadoc recibe el caso (referencia fija SOL2-IC-{caso}: un reintento no lo duplica).
 * 2. Queda en la bitácora sellada y los archivos del cliente viajan en segundo plano a su expediente.
 * 3. El caso se finaliza aquí con «Derivado a Farmadoc» y el cliente recibe, como cierre, el número de Farmadoc.
 *
 * Si Farmadoc no responde o rechaza el envío, aquí no cambia nada. Si Farmadoc lo recibió pero el cierre falla,
 * el analista vuelve a pulsar: Farmadoc reconoce la referencia y solo se reintenta el cierre.
 */
final class CrmFarmadocReferral
{
    /**
     * @var array<string, string>
     */
    public const REASONS = [
        'medicamentos' => 'Medicamentos',
        'pedido' => 'Pedido o récipe',
        'disponibilidad' => 'Disponibilidad o precio',
        'otro' => 'Otro',
    ];

    public const NOTE_MAX = 3800;

    public const OTHER_MAX = 200;

    /** Tipos que el expediente de Farmadoc acepta. */
    public const FILE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    public static function configured(): bool
    {
        return self::url() !== '' && trim((string) config('crm-inbox.farmadoc.token', '')) !== '';
    }

    public static function url(): string
    {
        $url = rtrim(trim((string) config('crm-inbox.farmadoc.handoff_url', '')), '/');

        return preg_match('#^https://\S+$#i', $url) === 1 || preg_match('#^http://(127\.0\.0\.1|localhost)(:\d+)?/#i', $url) === 1 ? $url : '';
    }

    public static function number(): string
    {
        return mb_substr(trim((string) preg_replace('/[^\d+() .-]/', '', (string) config('crm-inbox.farmadoc.whatsapp_number', ''))), 0, 25);
    }

    public static function reference(CrmHandoffEnvelope $envelope): string
    {
        return 'SOL2-IC-'.mb_substr((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $envelope->handoff_id), 0, 50);
    }

    /**
     * Mensaje de cierre que recibe el cliente.
     */
    public static function clientMessage(string $clientName): string
    {
        $given = CrmAnalystName::given($clientName);
        $given = $given !== '' && ! in_array(mb_strtolower($given), ['sin', 'cliente', 'desconocido'], true) ? $given : '';
        $number = self::number();

        return ($given !== '' ? 'Gracias, '.$given.'. ' : 'Gracias. ')
            .'Su solicitud pasa al equipo de Farmadoc, que le escribirá por WhatsApp '
            .($number !== '' ? 'desde el número '.$number.'. Le recomendamos guardarlo para reconocer su mensaje.' : 'desde el número de Farmadoc.');
    }

    /**
     * Lo que ve el analista al abrir «Derivar a Farmadoc»: la nota ya escrita y los archivos que se pueden enviar.
     *
     * @return array{note: string, message: string, number: string, name: string, document: string, files: list<array{id: int, name: string, type_label: string, size: string, time: string}>, skipped: list<array{name: string, why: string}>}
     */
    public static function draft(CrmHandoffEnvelope $envelope): array
    {
        $payload = is_array($envelope->payload) ? $envelope->payload : [];
        $name = self::clientName($payload);
        $document = self::document($envelope, $payload);
        $lines = [];

        $need = trim((string) ($payload['necesidad'] ?? ''));
        $motivo = trim((string) ($envelope->motivo ?? $payload['motivo'] ?? ''));

        if ($motivo !== '') {
            $lines[] = 'Motivo en IntegraCorp: '.$motivo;
        }

        if ($need !== '') {
            $lines[] = $need;
        }

        $recent = CrmHandoffMessage::query()
            ->where('handoff_id', $envelope->handoff_id)
            ->whereIn('kind', ['message', CrmHandoffMedia::MESSAGE_KIND])
            ->where('direction', 'in')
            ->orderByDesc('id')
            ->limit(8)
            ->get(['body', 'received_at'])
            ->reverse();

        if ($recent->isNotEmpty()) {
            $lines[] = 'Últimos mensajes del cliente:';

            foreach ($recent as $message) {
                $lines[] = '· '.($message->received_at?->timezone('America/Caracas')->format('d/m H:i') ?? '').' '.mb_strimwidth(trim((string) $message->body), 0, 300, '…');
            }
        }

        $files = [];
        $skipped = [];
        $max = self::maxFileBytes();

        foreach (CrmHandoffMedia::forEnvelope($envelope)->whereNull('purged_at')->orderBy('id')->limit(30)->get() as $attachment) {
            if (! in_array((string) $attachment->mime_type, self::FILE_MIMES, true)) {
                $skipped[] = ['name' => (string) $attachment->original_name, 'why' => 'Farmadoc solo recibe imágenes y PDF'];

                continue;
            }

            if ((int) $attachment->size_bytes > $max) {
                $skipped[] = ['name' => (string) $attachment->original_name, 'why' => 'Pesa más de '.intdiv($max, 1024 * 1024).' MB'];

                continue;
            }

            $files[] = [
                'id' => (int) $attachment->id,
                'name' => (string) $attachment->original_name,
                'type_label' => CrmHandoffMedia::typeLabel((string) $attachment->media_type),
                'size' => $attachment->sizeLabel(),
                'time' => $attachment->created_at?->timezone('America/Caracas')->format('d/m H:i') ?? '',
            ];
        }

        return [
            'note' => mb_substr(implode("\n", $lines), 0, self::NOTE_MAX),
            'message' => self::clientMessage($name),
            'number' => self::number(),
            'name' => $name,
            'document' => $document,
            'files' => $files,
            'skipped' => $skipped,
        ];
    }

    /**
     * @param  list<int>  $fileIds
     * @return array{ok: true, conversation_id: int, files: int, already: bool}|array{ok: false, reason: string, detail?: string}
     */
    public function refer(CrmHandoffEnvelope $envelope, User $user, string $reasonKey, string $other, string $note, array $fileIds): array
    {
        $userId = (int) $user->getKey();
        $envelope->refresh();

        if ($envelope->finished_at !== null && $envelope->outcome === CrmCaseOutcome::FarmadocReferred->value) {
            return ['ok' => true, 'conversation_id' => 0, 'files' => 0, 'already' => true];
        }

        if ($envelope->closed_at !== null || $envelope->released_at !== null) {
            return ['ok' => false, 'reason' => 'ended'];
        }

        if ($envelope->taken_at === null || (int) $envelope->taken_by !== $userId) {
            return ['ok' => false, 'reason' => 'not_mine'];
        }

        if (! self::configured()) {
            return ['ok' => false, 'reason' => 'unconfigured'];
        }

        $reason = self::reasonText($reasonKey, $other);

        if ($reason === null) {
            return ['ok' => false, 'reason' => 'reason'];
        }

        $note = trim(str_replace(["\r\n", "\r"], "\n", $note));

        if (mb_strlen($note) > self::NOTE_MAX) {
            return ['ok' => false, 'reason' => 'note_too_long'];
        }

        $lock = null;

        try {
            $lock = Cache::lock('crm-farmadoc:'.$envelope->handoff_id, 60);

            if (! $lock->get()) {
                return ['ok' => false, 'reason' => 'busy'];
            }
        } catch (Throwable) {
            $lock = null;
        }

        try {
            $payload = is_array($envelope->payload) ? $envelope->payload : [];
            $reference = self::reference($envelope);
            $analyst = trim((string) $user->name);
            $sent = $this->send($envelope, $reference, [
                'reference' => $reference,
                'phone' => (string) $envelope->phone,
                'name' => self::clientName($payload) !== '' ? mb_substr(self::clientName($payload), 0, 160) : null,
                'document_number' => self::document($envelope, $payload) !== '' ? self::document($envelope, $payload) : null,
                'reason' => mb_substr('Derivado desde IntegraCorp'.($analyst !== '' ? ' por '.$analyst : '').': '.$reason, 0, 300),
                'summary' => $note !== '' ? $note : null,
                'line' => self::line($payload),
                'origin' => 'integracorp',
                'referred_by' => $analyst !== '' ? mb_substr($analyst, 0, 120) : null,
            ]);

            if ($sent['ok'] !== true) {
                return $sent;
            }

            $files = $this->allowedFiles($envelope, $fileIds);

            CrmAuditTrail::record($envelope, CrmAuditTrail::FARMADOC_REFERRED, $userId, [
                'reference' => $reference,
                'conversation_id' => $sent['conversation_id'],
                'reason' => $reason,
                'files' => count($files),
                'note_sha256' => hash('sha256', $note),
            ], now(), CrmAuditTrail::envelopeKey((int) $envelope->id, CrmAuditTrail::FARMADOC_REFERRED));

            if ($files !== []) {
                SendCrmAttachmentsToFarmadocJob::dispatch($reference, (string) $envelope->handoff_id, $files);
            }

            $finished = app(CrmHandoffFinish::class)->finish(
                $envelope,
                $userId,
                CrmCaseOutcome::FarmadocReferred,
                mb_substr('Farmadoc #'.$sent['conversation_id'].' · '.$reason, 0, 255),
                self::clientMessage(self::clientName($payload)),
            );

            if ($finished['ok'] !== true) {
                return ['ok' => false, 'reason' => 'finish_failed', 'detail' => $finished['reason']];
            }

            return ['ok' => true, 'conversation_id' => $sent['conversation_id'], 'files' => count($files), 'already' => false];
        } finally {
            $lock?->release();
        }
    }

    public static function reasonText(string $key, string $other): ?string
    {
        if (! isset(self::REASONS[$key])) {
            return null;
        }

        if ($key !== 'otro') {
            return self::REASONS[$key];
        }

        $other = trim((string) preg_replace('/\s+/u', ' ', $other));

        return mb_strlen($other) >= 3 ? mb_substr($other, 0, self::OTHER_MAX) : null;
    }

    public static function maxFileBytes(): int
    {
        return max(1, min(10, (int) config('crm-inbox.farmadoc.max_file_mb', 10))) * 1024 * 1024;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{ok: true, conversation_id: int}|array{ok: false, reason: string, detail?: string}
     */
    private function send(CrmHandoffEnvelope $envelope, string $reference, array $body): array
    {
        try {
            $response = Http::timeout(max(3, (int) config('crm-inbox.farmadoc.timeout', 12)))
                ->connectTimeout(4)
                ->acceptJson()
                ->withToken(trim((string) config('crm-inbox.farmadoc.token', '')))
                ->retry(2, 800, fn (Throwable $exception): bool => $exception instanceof ConnectionException || ($exception instanceof RequestException && $exception->response->serverError()), throw: false)
                ->post(self::url(), array_filter($body, fn (mixed $value): bool => $value !== null));
        } catch (Throwable $exception) {
            Log::warning('CRM: Farmadoc no respondió a la derivación', ['handoff_id' => $envelope->handoff_id, 'error' => $exception->getMessage()]);

            return ['ok' => false, 'reason' => 'farmadoc_unreachable'];
        }

        $conversationId = (int) $response->json('data.conversation_id');

        if ($response->successful() && (string) $response->json('data.reference') === $reference && $conversationId > 0) {
            return ['ok' => true, 'conversation_id' => $conversationId];
        }

        Log::warning('CRM: Farmadoc rechazó la derivación', ['handoff_id' => $envelope->handoff_id, 'status' => $response->status()]);

        $detail = match (true) {
            $response->status() === 401 => 'la clave de Farmadoc no es válida',
            $response->status() === 403 => 'Farmadoc no acepta la conexión desde este servidor',
            $response->status() === 422 => mb_substr((string) ($response->json('message') ?? 'datos incompletos'), 0, 200),
            $response->serverError() => 'Farmadoc tuvo un error interno',
            default => 'respuesta inesperada ('.$response->status().')',
        };

        return ['ok' => false, 'reason' => $response->serverError() ? 'farmadoc_unreachable' : 'farmadoc_rejected', 'detail' => $detail];
    }

    /**
     * Solo archivos de este caso, vigentes y de un tipo que Farmadoc acepta.
     *
     * @param  list<int>  $fileIds
     * @return list<int>
     */
    private function allowedFiles(CrmHandoffEnvelope $envelope, array $fileIds): array
    {
        $fileIds = array_values(array_unique(array_filter(array_map('intval', $fileIds), fn (int $id): bool => $id > 0)));

        if ($fileIds === []) {
            return [];
        }

        return CrmHandoffMedia::forEnvelope($envelope)
            ->whereKey(array_slice($fileIds, 0, 30))
            ->whereNull('purged_at')
            ->whereIn('mime_type', self::FILE_MIMES)
            ->where('size_bytes', '<=', self::maxFileBytes())
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function clientName(array $payload): string
    {
        $lead = is_array($payload['lead'] ?? null) ? $payload['lead'] : [];

        foreach ([$payload['name'] ?? null, $lead['nombre'] ?? null] as $name) {
            if (is_string($name) && trim($name) !== '' && trim($name) !== 'Sin nombre') {
                return trim($name);
            }
        }

        return '';
    }

    /**
     * Cédula: la que el bot dejó en el resumen («Cédula: 12345678») o la que escribió el cliente.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function document(CrmHandoffEnvelope $envelope, array $payload): string
    {
        $sources = [(string) ($payload['necesidad'] ?? ''), (string) ($envelope->motivo ?? '')];

        foreach ($sources as $text) {
            if (preg_match('/c[ée]dula\s*:?\s*(?:[VEve]\s*-?\s*)?([\d.]{5,12})/iu', $text, $match) === 1) {
                $digits = preg_replace('/\D/', '', $match[1]) ?? '';

                if (strlen($digits) >= 5 && strlen($digits) <= 10) {
                    return $digits;
                }
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function line(array $payload): ?string
    {
        $line = mb_strtolower(trim((string) ($payload['phone_number_id'] ?? '')));

        return preg_match('/^sol\d{0,2}$/', $line) === 1 ? $line : null;
    }
}
