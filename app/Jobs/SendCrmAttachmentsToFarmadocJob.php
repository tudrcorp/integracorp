<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\CrmHandoffAttachment;
use App\Support\CrmInbox\CrmFarmadocReferral;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Lleva al expediente de Farmadoc los archivos del cliente de un caso derivado desde IntegraCorp
 * (POST /api/external/whatsapp-handoffs/{referencia}/files). Cada archivo va con su id fijo «ic-att-{id}»:
 * Farmadoc no lo duplica si el job se reintenta. Un archivo rechazado por tipo o tamaño se salta; una caída
 * de Farmadoc se reintenta.
 */
class SendCrmAttachmentsToFarmadocJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 180;

    /**
     * @param  list<int>  $attachmentIds
     */
    public function __construct(public string $reference, public string $handoffId, public array $attachmentIds)
    {
        $this->onConnection(StoreCrmHandoffEnvelopeJob::resolveConnection(
            config('crm-inbox.queue_connection'),
            app()->runningUnitTests() || app()->environment('local'),
        ));
        $this->onQueue((string) config('crm-inbox.queue', 'inbox'));
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 120, 300, 900];
    }

    public function handle(): void
    {
        if (! CrmFarmadocReferral::configured() || preg_match('/^SOL2-[A-Za-z0-9][A-Za-z0-9-]{0,59}$/', $this->reference) !== 1) {
            Log::warning('CRM: no se enviaron archivos a Farmadoc (sin configuración o referencia inválida)', ['handoff_id' => $this->handoffId]);

            return;
        }

        $url = CrmFarmadocReferral::url().'/'.$this->reference.'/files';
        $pending = 0;

        $attachments = CrmHandoffAttachment::query()
            ->whereKey($this->attachmentIds)
            ->whereNull('purged_at')
            ->whereIn('mime_type', CrmFarmadocReferral::FILE_MIMES)
            ->orderBy('id')
            ->get();

        foreach ($attachments as $attachment) {
            if ($attachment->handoff_id !== null && (string) $attachment->handoff_id !== $this->handoffId) {
                continue;
            }

            try {
                $content = Storage::disk((string) $attachment->disk)->get((string) $attachment->path);
            } catch (Throwable) {
                $content = null;
            }

            if (! is_string($content) || $content === '' || strlen($content) > CrmFarmadocReferral::maxFileBytes()) {
                Log::warning('CRM: archivo no disponible para Farmadoc', ['attachment_id' => $attachment->id]);

                continue;
            }

            try {
                $response = Http::timeout(45)
                    ->connectTimeout(5)
                    ->acceptJson()
                    ->withToken(trim((string) config('crm-inbox.farmadoc.token', '')))
                    ->post($url, [
                        'message_id' => 'ic-att-'.$attachment->id,
                        'mime_type' => (string) $attachment->mime_type,
                        'file_name' => mb_substr((string) $attachment->original_name, 0, 150),
                        'caption' => $attachment->caption !== null ? mb_substr((string) $attachment->caption, 0, 1000) : null,
                        'content_base64' => base64_encode($content),
                    ]);
            } catch (Throwable $exception) {
                $pending++;
                Log::warning('CRM: Farmadoc no respondió al enviar un archivo', ['attachment_id' => $attachment->id, 'error' => $exception->getMessage()]);

                continue;
            }

            if ($response->successful()) {
                continue;
            }

            if ($response->serverError() || $response->status() === 429 || $response->status() === 404) {
                $pending++;
            }

            Log::warning('CRM: Farmadoc rechazó un archivo del caso derivado', ['attachment_id' => $attachment->id, 'status' => $response->status()]);
        }

        if ($pending > 0) {
            throw new RuntimeException('Farmadoc no recibió '.$pending.' archivo(s) del caso '.$this->handoffId.'; se reintenta.');
        }
    }
}
