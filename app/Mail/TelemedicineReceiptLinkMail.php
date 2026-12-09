<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Link para cargar la foto del comprobante de entrega de medicamentos (gestión directa).
 */
class TelemedicineReceiptLinkMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  list<string>  $medicines
     */
    public function __construct(
        public string $recipientName,
        public string $doctorName,
        public string $patientName,
        public array $medicines,
        public string $url,
        public string $expiresAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Cargue la foto del comprobante de entrega · '.$this->patientName);
    }

    public function content(): Content
    {
        return new Content(view: 'mails.telemedicine-receipt-link');
    }
}
