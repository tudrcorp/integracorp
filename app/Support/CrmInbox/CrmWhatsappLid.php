<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use App\Models\CrmHandoffMessage;

/**
 * Identificador privado de WhatsApp (LID). WhatsApp oculta el número de algunos contactos y los
 * entrega como «xxxxxxxxxxxxxxx@lid». Si el bot guarda esos dígitos como teléfono, Evolution no
 * puede responderles y n8n devuelve 502: el analista escribe y solo ve «No se envió».
 *
 * Un número E.164 real casi nunca pasa de 13 dígitos (Venezuela: 12); los LID tienen 14-15.
 */
final class CrmWhatsappLid
{
    public const MIN_DIGITS = 14;

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function is(?string $phone, array $payload = []): bool
    {
        $raw = (string) $phone;

        if (str_contains(strtolower($raw), '@lid')) {
            return true;
        }

        $session = is_array($payload['sesion'] ?? null) ? $payload['sesion'] : [];

        foreach ([$payload['jid'] ?? null, $payload['remote_jid'] ?? null, $session['jid'] ?? null, $session['remote_jid'] ?? null] as $jid) {
            if (is_string($jid) && str_ends_with(strtolower(trim($jid)), '@lid')) {
                return true;
            }
        }

        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        return strlen($digits) >= self::MIN_DIGITS;
    }

    /**
     * Es LID y todavía no salió ningún mensaje a ese cliente: lo que escriba el analista no le va a llegar.
     * Si algún envío ya funcionó (n8n aprendió a responder a LID), no se avisa.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function blocks(string $handoffId, ?string $phone, array $payload = []): bool
    {
        if (! self::is($phone, $payload)) {
            return false;
        }

        return ! CrmHandoffMessage::query()
            ->where('handoff_id', $handoffId)
            ->where('direction', 'out')
            ->where('status', 'sent')
            ->exists();
    }

    public static function label(): string
    {
        return 'ID privado de WhatsApp';
    }
}
