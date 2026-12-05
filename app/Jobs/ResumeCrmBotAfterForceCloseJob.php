<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\CrmHandoffEnvelope;
use App\Support\CrmInbox\CrmHandoffRelease;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Tras un cierre forzado de un caso tomado, pide a n8n que el bot vuelva a responder a ese número.
 * Va en cola y con reintentos porque el cierre forzado se usa justo cuando algo del canal falla.
 *
 * No despierta al bot si el cliente ya tiene otra conversación abierta y tomada por un analista:
 * ese silencio es intencional y pertenece al caso nuevo.
 */
class ResumeCrmBotAfterForceCloseJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 6;

    public int $timeout = 20;

    public function __construct(public string $handoffId)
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
        return [30, 60, 120, 300, 600];
    }

    public function handle(CrmHandoffRelease $release): void
    {
        $envelope = CrmHandoffEnvelope::query()->where('handoff_id', $this->handoffId)->first();

        if ($envelope === null || $envelope->closed_at === null || $envelope->taken_at === null || $envelope->released_at !== null) {
            return;
        }

        $busy = CrmHandoffEnvelope::query()
            ->where('phone', $envelope->phone)
            ->whereKeyNot($envelope->getKey())
            ->whereNotNull('taken_at')
            ->whereNull('closed_at')
            ->whereNull('released_at')
            ->exists();

        if ($busy) {
            return;
        }

        $failure = $release->askBotToResume($envelope);

        if ($failure === 'unconfigured') {
            Log::warning('CRM: cierre forzado sin URL de n8n configurada; el bot no se reactivó', ['handoff_id' => $this->handoffId]);

            return;
        }

        if ($failure !== null) {
            throw new RuntimeException('n8n no reactivó el bot tras el cierre forzado ('.$failure.').');
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('CRM: el bot no se reactivó tras el cierre forzado; quedará en pausa para ese número hasta que n8n lo libere', [
            'handoff_id' => $this->handoffId,
            'error' => $exception?->getMessage(),
        ]);
    }
}
