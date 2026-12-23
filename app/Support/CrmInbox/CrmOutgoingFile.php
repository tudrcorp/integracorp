<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use App\Models\CrmHandoffEnvelope;
use App\Models\CrmHandoffMessage;
use Carbon\CarbonInterface;
use finfo;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

/**
 * Archivo que el analista adjunta desde su computadora y le envía al cliente: PDF, imagen, Word o Excel.
 *
 * El tipo se decide por el contenido (la firma del archivo), no por la extensión: un ejecutable renombrado
 * a «.pdf» no pasa. Queda como mensaje «document» del hilo con meta.upload = true; el archivo vive en el disco
 * privado y se envía con CrmHandoffReply::deliver(), como los documentos de la Biblioteca.
 */
final class CrmOutgoingFile
{
    /**
     * Tipos permitidos. media: cómo lo recibe el cliente en WhatsApp (image = foto; document = archivo).
     * La WebP va como documento: WhatsApp la mostraría como sticker.
     *
     * @var array<string, array{mime: string, label: string, media: string}>
     */
    public const TYPES = [
        'pdf' => ['mime' => 'application/pdf', 'label' => 'PDF', 'media' => 'document'],
        'jpg' => ['mime' => 'image/jpeg', 'label' => 'Imagen', 'media' => 'image'],
        'png' => ['mime' => 'image/png', 'label' => 'Imagen', 'media' => 'image'],
        'webp' => ['mime' => 'image/webp', 'label' => 'Imagen', 'media' => 'document'],
        'docx' => ['mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'label' => 'Word', 'media' => 'document'],
        'doc' => ['mime' => 'application/msword', 'label' => 'Word', 'media' => 'document'],
        'xlsx' => ['mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'label' => 'Excel', 'media' => 'document'],
        'xls' => ['mime' => 'application/vnd.ms-excel', 'label' => 'Excel', 'media' => 'document'],
    ];

    /** Lo que acepta el selector de archivos del navegador (la validación real es la del servidor). */
    public const ACCEPT = '.pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx';

    public const CAPTION_MAX = 1024;

    private const OLE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    /**
     * Máximo por archivo: el configurado, sin pasar de lo que PHP deja subir (upload_max_filesize y post_max_size)
     * ni de lo que acepta Livewire. Así la pantalla nunca promete más de lo que el servidor recibe.
     */
    public static function maxBytes(): int
    {
        $limit = max(1, min(15, (int) config('crm-inbox.outgoing_files.max_mb', 10))) * 1024 * 1024;

        foreach ([ini_get('upload_max_filesize'), ini_get('post_max_size')] as $setting) {
            $bytes = self::iniBytes(is_string($setting) ? $setting : '');

            if ($bytes > 0) {
                $limit = min($limit, $setting === ini_get('post_max_size') ? $bytes - 65536 : $bytes);
            }
        }

        return max(1024 * 1024, min($limit, 12 * 1024 * 1024));
    }

    public static function maxLabel(): string
    {
        $bytes = self::maxBytes();

        return $bytes % (1024 * 1024) === 0 ? intdiv($bytes, 1024 * 1024).' MB' : self::sizeLabel($bytes);
    }

    private static function iniBytes(string $value): int
    {
        $value = trim($value);

        if ($value === '' || $value === '0' || $value === '-1') {
            return 0;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    public static function isUpload(?array $meta): bool
    {
        return is_array($meta) && ($meta['upload'] ?? false) === true;
    }

    /**
     * Revisa el archivo antes de guardarlo: tamaño, tipo real por su firma y nombre seguro para WhatsApp.
     *
     * @return array{ok: true, ext: string, mime: string, label: string, media: string, size: int, sha256: string, filename: string}|array{ok: false, reason: string}
     */
    public static function inspect(string $path, string $originalName): array
    {
        $size = is_file($path) ? (int) filesize($path) : 0;

        if ($size <= 0) {
            return ['ok' => false, 'reason' => 'file_empty'];
        }

        if ($size > self::maxBytes()) {
            return ['ok' => false, 'reason' => 'file_size'];
        }

        $ext = self::detect($path, strtolower(pathinfo($originalName, PATHINFO_EXTENSION)));

        if ($ext === null) {
            return ['ok' => false, 'reason' => 'file_type'];
        }

        $type = self::TYPES[$ext];
        $sha256 = hash_file('sha256', $path);

        return [
            'ok' => true,
            'ext' => $ext,
            'mime' => $type['mime'],
            'label' => $type['label'],
            'media' => $type['media'],
            'size' => $size,
            'sha256' => is_string($sha256) ? $sha256 : '',
            'filename' => self::filename($originalName, $ext),
        ];
    }

    /**
     * Guarda el archivo y lo deja en el hilo como pendiente. El envío lo hace deliver() con el mismo id.
     * Un doble clic (mismo id) no lo duplica. Solo puede hacerlo quien tomó el caso.
     *
     * @return array{ok: true, already: bool}|array{ok: false, reason: string}
     */
    public function stage(CrmHandoffEnvelope $envelope, ?int $userId, string $replyId, string $path, string $originalName, string $caption = ''): array
    {
        if ($envelope->taken_at === null) {
            return ['ok' => false, 'reason' => 'not_taken'];
        }

        if ($userId === null || (int) $envelope->taken_by !== $userId) {
            return ['ok' => false, 'reason' => 'not_mine'];
        }

        $replyId = strtolower(trim($replyId));
        $caption = trim(str_replace(["\r\n", "\r"], "\n", $caption));

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $replyId) !== 1) {
            return ['ok' => false, 'reason' => 'invalid'];
        }

        if (mb_strlen($caption) > self::CAPTION_MAX) {
            return ['ok' => false, 'reason' => 'too_long'];
        }

        $lock = null;

        try {
            $lock = Cache::lock('crm-file:'.$replyId, 30);

            if (! $lock->get()) {
                return ['ok' => false, 'reason' => 'busy'];
            }
        } catch (Throwable) {
            $lock = null;
        }

        try {
            $existing = CrmHandoffMessage::query()->where('message_id', $replyId)->first();

            if ($existing !== null) {
                $same = (string) $existing->handoff_id === (string) $envelope->handoff_id
                    && $existing->direction === 'out'
                    && $existing->kind === 'document'
                    && self::isUpload($existing->meta);

                return $same ? ['ok' => true, 'already' => true] : ['ok' => false, 'reason' => 'invalid'];
            }

            $file = self::inspect($path, $originalName);

            if ($file['ok'] !== true) {
                return $file;
            }

            $disk = self::disk();
            $directory = trim((string) config('crm-inbox.outgoing_files.directory', 'crm/sent'), '/').'/'.now()->format('Y/m');
            $stored = $disk->putFileAs($directory, new File($path), $replyId.'.'.$file['ext']);

            if (! is_string($stored) || $stored === '') {
                return ['ok' => false, 'reason' => 'storage'];
            }

            try {
                CrmHandoffMessage::query()->create([
                    'message_id' => $replyId,
                    'handoff_id' => $envelope->handoff_id,
                    'phone' => $envelope->phone,
                    'body' => $caption !== '' ? $caption : $file['filename'],
                    'received_at' => now(),
                    'direction' => 'out',
                    'kind' => 'document',
                    'status' => 'pending',
                    'user_id' => $userId,
                    'meta' => [
                        'upload' => true,
                        'title' => $file['filename'],
                        'filename' => $file['filename'],
                        'caption' => $caption,
                        'mime' => $file['mime'],
                        'label' => $file['label'],
                        'media' => $file['media'],
                        'size' => $file['size'],
                        'sha256' => $file['sha256'],
                        'disk' => self::diskName(),
                        'path' => $stored,
                    ],
                ]);
            } catch (Throwable $exception) {
                $disk->delete($stored);

                throw $exception;
            }

            return ['ok' => true, 'already' => false];
        } finally {
            $lock?->release();
        }
    }

    /**
     * El archivo listo para enviar, verificado contra la huella con que se guardó.
     *
     * @return array{content: string, filename: string, mime: string, media: string, caption: string}|null
     */
    public static function read(CrmHandoffMessage $message): ?array
    {
        $meta = is_array($message->meta) ? $message->meta : [];
        $path = self::storedPath($meta);

        if ($path === null) {
            return null;
        }

        try {
            $content = Storage::disk((string) $meta['disk'])->get($path);
        } catch (Throwable) {
            return null;
        }

        if (! is_string($content) || $content === '' || hash('sha256', $content) !== (string) ($meta['sha256'] ?? '')) {
            if (is_string($content) && $content !== '') {
                Log::warning('CRM: el archivo enviado no coincide con su huella', ['message_id' => $message->message_id]);
            }

            return null;
        }

        return [
            'content' => $content,
            'filename' => (string) ($meta['filename'] ?? 'Documento'),
            'mime' => (string) ($meta['mime'] ?? 'application/octet-stream'),
            'media' => (string) ($meta['media'] ?? 'document'),
            'caption' => (string) ($meta['caption'] ?? ''),
        ];
    }

    /**
     * Ruta del archivo en el disco, solo si es de esta carpeta y no se borró por resguardo.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function storedPath(array $meta): ?string
    {
        if (! self::isUpload($meta) || isset($meta['purged_at'])) {
            return null;
        }

        $path = (string) ($meta['path'] ?? '');
        $directory = trim((string) config('crm-inbox.outgoing_files.directory', 'crm/sent'), '/').'/';

        if (! str_starts_with($path, $directory) || str_contains($path, '..') || ! is_string($meta['disk'] ?? null)) {
            return null;
        }

        return $path;
    }

    /**
     * Tarjeta del hilo (misma forma que los archivos del cliente, para usar la misma vista).
     *
     * @return array{id: int, type: string, type_label: string, name: string, size: string, previewable: bool, audio: bool, url: string, download_url: string, purged: bool, filed: null}
     */
    public static function item(CrmHandoffMessage $message): array
    {
        $meta = is_array($message->meta) ? $message->meta : [];
        $url = route('crm.sent-files.show', ['message' => $message->id]);
        $mime = (string) ($meta['mime'] ?? '');

        return [
            'id' => (int) $message->id,
            'type' => str_starts_with($mime, 'image/') ? 'image' : 'document',
            'type_label' => (string) ($meta['label'] ?? 'Archivo'),
            'name' => (string) ($meta['filename'] ?? 'Archivo'),
            'size' => self::sizeLabel((int) ($meta['size'] ?? 0)),
            'previewable' => in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true),
            'audio' => false,
            'url' => $url,
            'download_url' => $url.'?descargar=1',
            'purged' => isset($meta['purged_at']),
            'filed' => null,
        ];
    }

    public static function sizeLabel(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1, ',', '.').' MB';
        }

        return max(1, (int) round($bytes / 1024)).' KB';
    }

    /**
     * Borra del disco los archivos enviados hace más de $before. El mensaje queda en el hilo y en la bitácora.
     */
    public static function purge(CarbonInterface $before, bool $dryRun = false): int
    {
        $purged = 0;

        CrmHandoffMessage::query()
            ->where('kind', 'document')
            ->where('direction', 'out')
            ->where('received_at', '<', $before)
            ->where('meta', 'like', '%"upload":true%')
            ->where('meta', 'not like', '%"purged_at"%')
            ->chunkById(200, function ($messages) use ($dryRun, &$purged): void {
                foreach ($messages as $message) {
                    $meta = is_array($message->meta) ? $message->meta : [];
                    $path = self::storedPath($meta);

                    if ($path === null) {
                        continue;
                    }

                    $purged++;

                    if ($dryRun) {
                        continue;
                    }

                    try {
                        Storage::disk((string) $meta['disk'])->delete($path);
                        $message->forceFill(['meta' => [...$meta, 'purged_at' => now()->toIso8601String()]])->save();
                    } catch (Throwable $exception) {
                        $purged--;
                        Log::warning('CRM: no se pudo borrar un archivo enviado', ['message_id' => $message->message_id, 'error' => $exception->getMessage()]);
                    }
                }
            });

        return $purged;
    }

    public static function diskName(): string
    {
        return (string) config('crm-inbox.media.disk', 'local');
    }

    private static function disk(): Filesystem
    {
        return Storage::disk(self::diskName());
    }

    /**
     * Tipo real por la firma del archivo. La extensión solo desempata Word y Excel en el formato viejo (OLE).
     */
    private static function detect(string $path, string $ext): ?string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return null;
        }

        $head = (string) fread($handle, 16);
        fclose($handle);

        if (str_starts_with($head, '%PDF-')) {
            return 'pdf';
        }

        if (str_starts_with($head, "\xFF\xD8\xFF")) {
            return self::validImage($path, IMAGETYPE_JPEG) ? 'jpg' : null;
        }

        if (str_starts_with($head, "\x89PNG\r\n\x1A\n")) {
            return self::validImage($path, IMAGETYPE_PNG) ? 'png' : null;
        }

        if (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') {
            return 'webp';
        }

        if (str_starts_with($head, "PK\x03\x04")) {
            return self::office($path);
        }

        if (str_starts_with($head, self::OLE)) {
            $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);

            return match (true) {
                str_contains($mime, 'excel') || $ext === 'xls' => 'xls',
                str_contains($mime, 'word') || $ext === 'doc' => 'doc',
                default => null,
            };
        }

        return null;
    }

    private static function validImage(string $path, int $type): bool
    {
        $info = @getimagesize($path);

        return is_array($info) && ($info[2] ?? null) === $type && ($info[0] ?? 0) > 0 && ($info[1] ?? 0) > 0;
    }

    /**
     * Word o Excel moderno (un ZIP por dentro). Los que traen macros no se aceptan.
     */
    private static function office(string $path): ?string
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            $word = $zip->locateName('word/document.xml') !== false;
            $excel = $zip->locateName('xl/workbook.xml') !== false;
            $macros = $zip->locateName('word/vbaProject.bin') !== false || $zip->locateName('xl/vbaProject.bin') !== false;
        } finally {
            $zip->close();
        }

        if ($macros) {
            return null;
        }

        return match (true) {
            $word => 'docx',
            $excel => 'xlsx',
            default => null,
        };
    }

    /**
     * Nombre que ve el cliente: sin tildes ni símbolos (el bot solo deja letras, números, punto, guion y espacio)
     * y con la extensión del tipo real.
     */
    private static function filename(string $originalName, string $ext): string
    {
        $base = Str::ascii(pathinfo($originalName, PATHINFO_FILENAME));
        $base = preg_replace('/[^A-Za-z0-9._ -]+/', ' ', $base) ?? '';
        $base = trim(preg_replace('/\s+/', ' ', $base) ?? '', ' .-');
        $base = mb_substr($base !== '' ? $base : 'Documento', 0, 70);

        return rtrim($base, ' .').'.'.$ext;
    }
}
