<?php

declare(strict_types=1);

namespace App\Filament\Operations\Resources\TelemedicinePatients\Actions;

use App\Filament\Operations\Pages\AtencionWhatsapp;
use App\Models\TelemedicinePatient;
use App\Models\User;
use App\Support\CrmInbox\CrmEvolutionLines;
use App\Support\CrmInbox\CrmInboxAreas;
use App\Support\CrmInbox\CrmPatientChat;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * «Chatear»: lleva al analista de Operaciones a la conversación de WhatsApp con el paciente en Atención
 * WhatsApp. Si el paciente ya tiene un caso abierto lo abre directo; si no, confirma el número, abre el caso
 * a su nombre (siempre por la línea de pacientes, sol2) y lo deja en el chat para escribir el primer mensaje ({@see CrmPatientChat}).
 */
final class ChatWithPatientAction
{
    public static function make(): Action
    {
        return Action::make('chat_with_patient')
            ->label('Chatear')
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->color('success')
            ->visible(fn (): bool => AtencionWhatsapp::canAccess())
            ->modalHidden(fn (TelemedicinePatient $record): bool => CrmPatientChat::openCaseFor($record) !== null)
            ->modalIcon(Heroicon::OutlinedChatBubbleLeftRight)
            ->modalHeading('Chatear con el paciente por WhatsApp')
            ->modalDescription(fn (): string => 'Se abre una conversación en Atención WhatsApp a tu nombre. Le escribes desde la línea '.(CrmPatientChat::line() ?? 'de pacientes').' y su respuesta llega a esa misma línea, a tu chat. El bot no le contesta mientras lo atiendes; el primer mensaje lo escribes tú.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Abrir chat')
            ->fillForm(fn (TelemedicinePatient $record): array => [
                'phone' => CrmPatientChat::phonesFor($record)[0] ?? '',
            ])
            ->schema(fn (TelemedicinePatient $record): array => [
                TextInput::make('phone')
                    ->label('WhatsApp del paciente')
                    ->tel()
                    ->required()
                    ->maxLength(20)
                    ->placeholder('04121234567')
                    ->helperText(self::phonesHelp($record))
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (! is_scalar($value) || CrmEvolutionLines::normalizePhone((string) $value) === null) {
                            $fail('Escribe un número válido, por ejemplo 04121234567 o 584121234567.');
                        }
                    }),
            ])
            ->action(function (Action $action, TelemedicinePatient $record, array $data): void {
                $user = Auth::user();

                if (! $user instanceof User || ! AtencionWhatsapp::canAccess()) {
                    Notification::make()->title('No tienes acceso a Atención WhatsApp')->danger()->send();

                    return;
                }

                $open = CrmPatientChat::openCaseFor($record);

                if ($open !== null) {
                    $result = CrmPatientChat::existing($open);
                } elseif (isset($data['phone'])) {
                    $result = CrmPatientChat::start($record, $user, (string) $data['phone']);
                } else {
                    return;
                }

                if ($result['ok'] !== true) {
                    Notification::make()
                        ->title('No se abrió el chat')
                        ->body($result['message'])
                        ->danger()
                        ->persistent()
                        ->send();

                    $result['reason'] === 'phone' ? $action->halt() : $action->cancel();

                    return;
                }

                if ($result['existing'] === true && $result['visible'] !== true) {
                    Notification::make()
                        ->title('El paciente ya tiene una conversación abierta')
                        ->body('Está en la bandeja de '.CrmInboxAreas::label($result['area']).($result['taken_by'] !== null ? ' y la atiende '.$result['taken_by'] : '').'. Pide que te la pasen a Operaciones desde Atención WhatsApp.')
                        ->warning()
                        ->persistent()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title($result['existing'] === true ? 'El paciente ya tenía una conversación abierta' : 'Chat abierto')
                    ->body(match (true) {
                        $result['existing'] !== true => 'Escribe el primer mensaje al paciente.',
                        $result['taken_by'] !== null && $result['taken_by'] !== $user->name => 'La atiende '.$result['taken_by'].'. Te llevamos a ese chat.',
                        default => 'Te llevamos a ese chat.',
                    })
                    ->success()
                    ->send();

                $action->redirect(AtencionWhatsapp::getUrl(['caso' => $result['handoff_id']], panel: 'operations'));
            });
    }

    private static function phonesHelp(TelemedicinePatient $record): string
    {
        $phones = CrmPatientChat::phonesFor($record);

        if ($phones === []) {
            return 'La ficha no tiene un teléfono válido: escribe el número de WhatsApp del paciente.';
        }

        return 'En la ficha: '.implode(' · ', $phones).'. Puedes corregirlo si su WhatsApp es otro.';
    }
}
