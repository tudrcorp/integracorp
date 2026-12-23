<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CrmHandoffMessage;
use App\Models\User;
use App\Support\CrmInbox\CrmHandoffMedia;
use App\Support\CrmInbox\CrmOutgoingFile;
use App\Support\SecurityAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Abre o descarga un archivo que el analista le envió al cliente. Lo ve quien atiende la bandeja del área del
 * caso. Imagen y PDF se muestran en el navegador; Word y Excel se descargan. Nunca se sirve como página.
 */
class CrmSentFileController extends Controller
{
    private const INLINE = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    public function __invoke(Request $request, int $message): StreamedResponse
    {
        $user = $request->user();
        $sent = CrmHandoffMessage::query()->find($message);
        $meta = $sent !== null && is_array($sent->meta) ? $sent->meta : [];

        abort_if($sent === null || $sent->kind !== 'document' || ! CrmOutgoingFile::isUpload($meta), 404);
        abort_unless($user instanceof User && CrmHandoffMedia::canViewCase($user, $sent->handoff_id !== null ? (string) $sent->handoff_id : null, (string) $sent->phone), 403);
        abort_if(isset($meta['purged_at']), 410, 'Este archivo ya no está disponible: pasó el tiempo de resguardo.');

        $path = CrmOutgoingFile::storedPath($meta);
        $disk = Storage::disk((string) ($meta['disk'] ?? CrmOutgoingFile::diskName()));

        abort_if($path === null || ! $disk->exists($path), 404);

        $mime = (string) ($meta['mime'] ?? 'application/octet-stream');
        $name = (string) ($meta['filename'] ?? 'archivo');
        $download = $request->boolean('descargar') || ! in_array($mime, self::INLINE, true);

        SecurityAudit::log('AUDIT_CRM_SENT_FILE_OPENED', 'crm.sent-files.show', [
            'message_id' => $sent->id,
            'handoff_id' => $sent->handoff_id,
            'download' => $download,
        ], $user);

        $headers = [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox",
            'Cache-Control' => 'private, max-age=600',
        ];

        return $download ? $disk->download($path, $name, $headers) : $disk->response($path, $name, $headers);
    }
}
