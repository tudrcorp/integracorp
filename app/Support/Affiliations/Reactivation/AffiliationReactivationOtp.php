<?php

declare(strict_types=1);

namespace App\Support\Affiliations\Reactivation;

use App\Enums\SystemNotificationKey;
use App\Enums\SystemOtpCodeKind;
use App\Jobs\SendNotificacionWhatsApp;
use App\Mail\AffiliationReactivationOtpMail;
use App\Models\AffiliationCorporate;
use App\Models\AffiliationReactivationOtpChallenge;
use App\Models\User;
use App\Services\HelpdeskTicketAssigneeWhatsAppService;
use App\Support\InternalNotifications\InternalMessaging;
use App\Support\Otp\SystemOtpCodeRegistry;
use App\Support\SecurityAudit;
use App\Support\SystemNotificationRecipients;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Clave OTP para reactivar una afiliación excluida.
 *
 * La clave va a los destinatarios de «Clave OTP de reactivación de afiliaciones» en el centro de
 * notificaciones (nunca al analista que la pide): ellos se la dictan. Vence en minutos, es de un
 * solo uso y solo sirve para ese usuario, esa afiliación y esos afiliados (huella de la selección).
 * No admite clave propia.
 */
final class AffiliationReactivationOtp
{
    public const KEY = SystemNotificationKey::AffiliationReactivationOtp;

    /**
     * @param  array{affiliates: list<array{name: string}>, owner_dropped: bool, after: array{persons: int, fee_anual: float, total_amount: float}, restore: list<mixed>, selection_hash: string}  $preview
     * @return array{challenge: AffiliationReactivationOtpChallenge, emails: int, phones: int}
     */
    public static function issue(User $user, Model $owner, array $preview): array
    {
        [$emails, $phones] = self::recipients();

        AffiliationReactivationOtpChallenge::query()
            ->where('user_id', $user->getKey())
            ->where('affiliation_type', self::type($owner))
            ->where('affiliation_id', $owner->getKey())
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        $code = self::generateCode();

        $challenge = AffiliationReactivationOtpChallenge::query()->create([
            'public_id' => (string) Str::uuid(),
            'user_id' => $user->getKey(),
            'affiliation_type' => self::type($owner),
            'affiliation_id' => $owner->getKey(),
            'selection_hash' => $preview['selection_hash'],
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(self::ttl()),
            'attempt_count' => 0,
            'max_attempts' => (int) config('clinical-entitlements.otp.max_attempts', 3),
            'last_sent_at' => now(),
        ]);

        return self::deliver($challenge, $owner, $user, $code, $preview, $emails, $phones, 'AUDIT_AFFILIATION_REACTIVATION_OTP_SENT');
    }

    /**
     * @param  array{affiliates: list<array{name: string}>, owner_dropped: bool, after: array{persons: int, fee_anual: float, total_amount: float}, restore: list<mixed>, selection_hash: string}  $preview
     * @return array{challenge: AffiliationReactivationOtpChallenge, emails: int, phones: int}
     */
    public static function resend(AffiliationReactivationOtpChallenge $challenge, User $user, Model $owner, array $preview): array
    {
        if ((int) $challenge->user_id !== (int) $user->getKey() || $challenge->isConsumed() || ! hash_equals($challenge->selection_hash, $preview['selection_hash'])) {
            throw new RuntimeException('Esta clave ya no se puede reenviar. Solicite una nueva.');
        }

        $wait = $challenge->secondsUntilResend();
        if ($wait > 0) {
            throw new RuntimeException('Espere '.$wait.' segundos para reenviar la clave.');
        }

        [$emails, $phones] = self::recipients();
        $code = self::generateCode();

        $challenge->forceFill([
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(self::ttl()),
            'attempt_count' => 0,
            'last_sent_at' => now(),
        ])->save();

        return self::deliver($challenge, $owner, $user, $code, $preview, $emails, $phones, 'AUDIT_AFFILIATION_REACTIVATION_OTP_RESENT');
    }

    /**
     * Valida la clave y la consume. Falla si no es del usuario, de la afiliación o de la misma
     * selección de afiliados, si venció o si se agotaron los intentos.
     */
    public static function verifyAndConsume(AffiliationReactivationOtpChallenge $challenge, string $code, User $user, Model $owner, string $selectionHash): bool
    {
        if ((int) $challenge->user_id !== (int) $user->getKey()
            || $challenge->affiliation_type !== self::type($owner)
            || (int) $challenge->affiliation_id !== (int) $owner->getKey()
            || ! hash_equals($challenge->selection_hash, $selectionHash)
            || ! $challenge->isActive()) {
            return false;
        }

        $challenge->increment('attempt_count');
        $challenge->refresh();

        if (! Hash::check(preg_replace('/\D+/', '', $code) ?? '', (string) $challenge->code_hash)) {
            SecurityAudit::log('AUDIT_AFFILIATION_REACTIVATION_OTP_FAILED', 'business.affiliations.reactivate.otp', [
                'challenge_public_id' => $challenge->public_id,
                'type' => $challenge->affiliation_type,
                'affiliation_id' => $owner->getKey(),
                'attempts' => $challenge->attempt_count,
            ], $user);

            return false;
        }

        $challenge->forceFill(['consumed_at' => now()])->save();
        SystemOtpCodeRegistry::markUsed($challenge);

        SecurityAudit::log('AUDIT_AFFILIATION_REACTIVATION_OTP_USED', 'business.affiliations.reactivate.otp', [
            'challenge_public_id' => $challenge->public_id,
            'type' => $challenge->affiliation_type,
            'affiliation_id' => $owner->getKey(),
        ], $user);

        return true;
    }

    public static function ttl(): int
    {
        return (int) config('clinical-entitlements.otp.ttl_minutes', 5);
    }

    public static function type(Model $owner): string
    {
        return $owner instanceof AffiliationCorporate ? 'corporativa' : 'individual';
    }

    /**
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function recipients(): array
    {
        if (! SystemNotificationRecipients::isActive(self::KEY)) {
            throw new RuntimeException('La clave OTP de reactivación de afiliaciones está pausada en el centro de notificaciones. Pida a un SUPERADMIN que la active.');
        }

        $emails = SystemNotificationRecipients::emails(self::KEY);
        $phones = SystemNotificationRecipients::phones(self::KEY);

        if ($emails === [] && $phones === []) {
            throw new RuntimeException('No hay destinatarios para la clave OTP de reactivación de afiliaciones. Configúrelos en el centro de notificaciones.');
        }

        return [$emails, $phones];
    }

    private static function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $preview
     * @param  list<string>  $emails
     * @param  list<string>  $phones
     * @return array{challenge: AffiliationReactivationOtpChallenge, emails: int, phones: int}
     */
    private static function deliver(AffiliationReactivationOtpChallenge $challenge, Model $owner, User $user, string $code, array $preview, array $emails, array $phones, string $auditEvent): array
    {
        $isCorporate = $owner instanceof AffiliationCorporate;
        $holder = $isCorporate ? (string) $owner->getAttribute('name_corporate') : (string) $owner->getAttribute('full_name_ti');
        $count = count($preview['affiliates']);
        $money = static fn (float $value): string => 'US$ '.number_format($value, 2, ',', '.');

        $facts = [
            'Afiliación' => (string) $owner->getAttribute('code').' · '.($isCorporate ? 'Corporativa' : 'Individual'),
            $isCorporate ? 'Empresa' : 'Titular' => $holder !== '' ? $holder : '—',
            'Analista' => (string) $user->name,
            'Qué se reactiva' => ($preview['owner_dropped'] ? 'La afiliación y ' : '').$count.' afiliado(s)',
            'Queda en' => $preview['after']['persons'].' persona(s) · anual '.$money((float) $preview['after']['fee_anual']).' · cuota '.$money((float) $preview['after']['total_amount']),
            'Cuotas que vuelven a cobro' => (string) count($preview['restore']),
        ];

        $payload = [
            'otp_code' => $code,
            'ttl_minutes' => self::ttl(),
            'generatedAt' => now()->timezone((string) config('app.timezone'))->format('d/m/Y H:i'),
            'purpose_label' => 'Reactivar una afiliación excluida',
            'facts' => $facts,
        ];

        $subject = 'Clave para REACTIVAR afiliación · '.$owner->getAttribute('code');
        $whatsapp = "*INTEGRACORP · Reactivar afiliación*\n\n"
            .'Clave: *'.$code."*\n"
            .'Vence en '.self::ttl()." minutos. Un solo uso.\n\n"
            .implode("\n", array_map(static fn (string $label, string $value): string => $label.': '.$value, array_keys($facts), $facts))
            ."\n\nDicte la clave solo al analista. No la reenvíe.";

        $emailsSent = 0;
        $phonesSent = 0;

        foreach ($emails as $email) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            try {
                Mail::to($email)->send(new AffiliationReactivationOtpMail($payload, $email, $subject));
                $emailsSent++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $route = InternalMessaging::route(self::KEY, $subject, $whatsapp, $phones, $emails, immediate: true, critical: true);
        $phonesSent += $route['delivered'];

        foreach ($route['whatsapp'] as $rawPhone) {
            $phone = HelpdeskTicketAssigneeWhatsAppService::normalizePhoneForWhatsApp($rawPhone);
            if ($phone === null) {
                continue;
            }

            try {
                SendNotificacionWhatsApp::dispatchSync(null, $whatsapp, $phone, null, [
                    'panel' => 'business',
                    'source' => 'business.affiliations.reactivate.otp',
                    'affiliation_id' => $owner->getKey(),
                ]);
                $phonesSent++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $challenge->forceFill(['emails_sent' => $emailsSent, 'phones_sent' => $phonesSent])->save();

        SystemOtpCodeRegistry::record(
            SystemOtpCodeKind::AffiliationReactivation,
            $challenge,
            $code,
            (int) $user->getKey(),
            (string) $user->name,
            (string) $owner->getAttribute('code').' · '.$holder,
            $facts,
            $emailsSent,
            $phonesSent,
            $challenge->expires_at,
        );

        SecurityAudit::log($auditEvent, 'business.affiliations.reactivate.otp', [
            'challenge_public_id' => $challenge->public_id,
            'type' => self::type($owner),
            'affiliation_id' => $owner->getKey(),
            'emails_sent' => $emailsSent,
            'phones_sent' => $phonesSent,
        ], $user);

        if ($emailsSent === 0 && $phonesSent === 0) {
            $challenge->forceFill(['consumed_at' => now()])->save();

            throw new RuntimeException('No se pudo entregar la clave por correo ni por WhatsApp. Revise los destinatarios en el centro de notificaciones.');
        }

        return ['challenge' => $challenge->fresh() ?? $challenge, 'emails' => $emailsSent, 'phones' => $phonesSent];
    }
}
