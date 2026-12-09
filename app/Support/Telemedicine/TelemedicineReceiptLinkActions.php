<?php

declare(strict_types=1);

namespace App\Support\Telemedicine;

use App\Models\TelemedicineReceiptUploadLink;
use App\Models\User;
use App\Support\Operations\PatientWhatsApp\ServiceOrderPatientNotifier;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * «Reenviar link del comprobante»: nuevo link (el anterior deja de servir) a la misma persona o a
 * otra. Lo usan el médico (consulta) y Operaciones (orden de servicio).
 */
final class TelemedicineReceiptLinkActions
{
    /**
     * @param  Closure(mixed): ?TelemedicineReceiptUploadLink  $resolveLink  recibe el registro de la página
     */
    public static function resend(string $name, Closure $resolveLink): Action
    {
        return Action::make($name)
            ->label('Reenviar link del comprobante')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('warning')
            ->modalHeading('Reenviar link del comprobante de entrega')
            ->modalDescription(fn (mixed $record): HtmlString => self::description($resolveLink($record)))
            ->modalIcon(Heroicon::OutlinedPaperAirplane)
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Generar y enviar')
            ->schema([
                Text::make('Deje los campos vacíos para enviarlo a la misma persona.')->color('gray'),
                TextInput::make('name')->label('Nombre (opcional)')->maxLength(150),
                TextInput::make('phone')->label('WhatsApp (opcional)')->tel()->maxLength(30)->placeholder('0414-1234567'),
                TextInput::make('email')->label('Correo (opcional)')->email()->maxLength(150),
            ])
            ->visible(fn (mixed $record): bool => $resolveLink($record) instanceof TelemedicineReceiptUploadLink)
            ->action(function (mixed $record, array $data, Action $action) use ($resolveLink): void {
                $link = $resolveLink($record);
                $user = Auth::user();

                if (! $link instanceof TelemedicineReceiptUploadLink || ! $user instanceof User) {
                    Notification::make()->warning()->title('No hay un link pendiente')->body('El comprobante ya fue gestionado.')->send();

                    return;
                }

                try {
                    $recipient = self::recipient($data);
                    $result = TelemedicineReceiptUploadLinks::regenerate($link, $user, $recipient);
                    TelemedicineReceiptUploadLinks::rememberContact($user, [
                        'name' => $result['link']->recipient_name,
                        'phone' => $result['link']->recipient_phone,
                        'email' => $result['link']->recipient_email,
                    ]);
                } catch (ValidationException $exception) {
                    Notification::make()->warning()->title('No se reenvió el link')->body((string) collect($exception->errors())->flatten()->first())->send();
                    $action->halt();

                    return;
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->danger()->title('No se reenvió el link')->body('Ocurrió un error; el link anterior sigue igual. Intente de nuevo.')->send();
                    $action->halt();

                    return;
                }

                TelemedicineReceiptUploadLinks::linkNotification($result['url'], $result['link'])->send();
            });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string|null, phone: string|null, email: string|null}
     *
     * @throws ValidationException
     */
    private static function recipient(array $data): array
    {
        $phoneInput = trim((string) ($data['phone'] ?? ''));
        $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
        $phone = $phoneInput !== '' ? ServiceOrderPatientNotifier::normalizePhone($phoneInput) : null;

        if ($phoneInput !== '' && $phone === null) {
            throw ValidationException::withMessages(['phone' => 'El WhatsApp no es válido (use un celular, por ejemplo 0414-1234567).']);
        }

        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['email' => 'El correo no es válido.']);
        }

        $name = trim((string) ($data['name'] ?? ''));

        return ['name' => $name !== '' ? $name : null, 'phone' => $phone, 'email' => $email !== '' ? $email : null];
    }

    private static function description(?TelemedicineReceiptUploadLink $link): HtmlString
    {
        if (! $link instanceof TelemedicineReceiptUploadLink) {
            return new HtmlString('');
        }

        $state = TelemedicineReceiptUploadLinks::state($link);

        return new HtmlString(
            '<p class="text-sm text-gray-600 dark:text-gray-300">Se genera un link nuevo, válido por '.TelemedicineReceiptUploadLinks::VALIDITY_HOURS.' horas, y el anterior deja de servir. '
            .'Envío actual: <strong>'.e(TelemedicineReceiptUploadLinks::recipientLabel($link)).'</strong> · '
            .($state === TelemedicineReceiptUploadLinks::STATE_EXPIRED ? 'venció el ' : 'vence el ').e((string) $link->expires_at?->format('d/m/Y h:i A')).'.'
            .(filled($link->send_error) ? '<br><span class="text-danger-600">Último envío con error: '.e((string) $link->send_error).'</span>' : '')
            .'</p>'
        );
    }
}
