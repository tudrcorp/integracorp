<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Mail\TelemedicineReceiptLinkMail;
use App\Models\TelemedicineReceiptUploadLink;
use App\Support\NotificationCenter\OutboundWhatsApp;
use App\Support\Operations\PatientWhatsApp\UltraMsgClient;
use App\Support\Telemedicine\TelemedicineReceiptUploadLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Envía el link de carga del comprobante por WhatsApp y/o correo. Un canal que falla no impide
 * el otro; el error queda en el link para que Operaciones lo vea y lo reenvíe.
 */
class SendTelemedicineReceiptLinkJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const CATALOG_KEY = 'ext.telemedicine_receipt_link';

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        public int $linkId,
        public string $url,
    ) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(): void
    {
        $link = TelemedicineReceiptUploadLink::query()->find($this->linkId);

        if (! $link instanceof TelemedicineReceiptUploadLink || TelemedicineReceiptUploadLinks::state($link) !== TelemedicineReceiptUploadLinks::STATE_ACTIVE) {
            return;
        }

        $view = TelemedicineReceiptUploadLinks::viewModel($link);
        $errors = [];

        // Cada canal sale una vez por link; al reenviar el link se reinician las marcas.
        if (filled($link->recipient_phone) && $link->whatsapp_sent_at === null) {
            $error = $this->sendWhatsApp($link, $view);

            if ($error === null) {
                $link->forceFill(['whatsapp_sent_at' => now()])->save();
            } else {
                $errors[] = 'WhatsApp: '.$error;
            }
        }

        if (filled($link->recipient_email) && $link->email_sent_at === null) {
            try {
                Mail::to((string) $link->recipient_email)->send(new TelemedicineReceiptLinkMail(
                    recipientName: (string) ($link->recipient_name ?: ''),
                    doctorName: $view['doctor'],
                    patientName: $view['patient'],
                    medicines: array_map(fn (array $item): string => $item['name'].' × '.$item['quantity'], $view['items']),
                    url: $this->url,
                    expiresAt: (string) $link->expires_at?->format('d/m/Y h:i A'),
                ));
                $link->forceFill(['email_sent_at' => now()])->save();
            } catch (Throwable $exception) {
                $errors[] = 'Correo: '.$exception->getMessage();
            }
        }

        $link->forceFill(['send_error' => $errors !== [] ? mb_substr(implode(' · ', $errors), 0, 1000) : null])->save();

        if ($errors !== [] && $this->attempts() < $this->tries) {
            $this->release($this->backoff()[$this->attempts() - 1] ?? 120);
        }
    }

    /**
     * @param  array{patient: string, doctor: string, items: list<array{name: string, quantity: int}>, expires_at: mixed}  $view
     */
    private function sendWhatsApp(TelemedicineReceiptUploadLink $link, array $view): ?string
    {
        $phone = (string) $link->recipient_phone;
        $body = implode("\n", array_filter([
            'Hola'.(filled($link->recipient_name) ? ' '.$link->recipient_name : '').' 👋',
            '',
            'El '.$view['doctor'].' le pide cargar la *foto del comprobante de entrega* de medicamentos de '.$view['patient'].':',
            implode("\n", array_map(fn (array $item): string => '• '.$item['name'].' × '.$item['quantity'], $view['items'])),
            '',
            'Abra este link desde el teléfono, toque *Tomar foto* y envíe:',
            $this->url,
            '',
            'El link vence el '.$link->expires_at?->format('d/m/Y h:i A').'. Tu Doctor en Casa.',
        ], static fn (?string $line): bool => $line !== null));

        try {
            $decision = OutboundWhatsApp::decide($phone, ['catalog' => self::CATALOG_KEY, 'origin' => self::class.'::handle', 'recipient_name' => $link->recipient_name]);
            $params = ['to' => $phone, 'body' => $body];

            if ($decision->blocked()) {
                OutboundWhatsApp::recordBlocked($decision, $params);

                return 'bloqueado por el centro de notificaciones';
            }

            $result = UltraMsgClient::sendText($phone, $body);
            OutboundWhatsApp::record($decision, $result['ok'], $params, $result['error']);

            return $result['ok'] ? null : (string) ($result['error'] ?: 'no se pudo enviar');
        } catch (Throwable $exception) {
            return $exception->getMessage();
        }
    }
}
