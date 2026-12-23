<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Models\CrmHandoffEnvelope;
use App\Models\User;
use App\Support\CrmInbox\Audit\CrmAlertAudit;
use App\Support\CrmInbox\CrmAnalystName;
use App\Support\CrmInbox\CrmHandoffRelay;
use App\Support\CrmInbox\CrmHandoffReply;
use App\Support\CrmInbox\CrmHandoffTakeover;
use App\Support\CrmInbox\CrmInboxPresence;
use App\Support\CrmInbox\CrmInboxWatch;
use App\Support\CrmInbox\CrmIncomingAlerts;
use App\Support\CrmInbox\CrmWaitingAlerts;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Modal roja «un cliente espera sin respuesta» del CRM de WhatsApp: clientes con más de
 * {@see CrmInboxWatch::relayMinutes()} minutos sin respuesta de nuestro equipo. Vive en todas las
 * páginas de los paneles internos, junto a la de «llegó una conversación», y se pone por encima.
 *
 * «Atender ahora» resuelve el caso en un clic según su estado:
 * - sin tomar: lo toma (silencia al bot y presenta al analista);
 * - de un compañero que no responde: lo releva ({@see CrmHandoffRelay}); al cliente le llega el aviso;
 * - propio: abre el chat para responder.
 *
 * Al atender o abrir un caso la modal se cierra antes de ir al chat (sigue viva entre páginas: si no
 * se vacía, reaparece encima del chat). «Recordar en 1 hora» pospone los casos que esperan ahora.
 * «No volver a mostrar este mensaje» pide una razón rápida y cierra la modal entera.
 * Solo muestra los casos que le corresponden al usuario ({@see CrmWaitingAlerts::concerns()}).
 *
 * La espera cruza el umbral con el paso del tiempo, sin que cambie nada en la base: por eso cada
 * sondeo consulta (dos consultas acotadas a casos abiertos del área).
 */
class CrmWaitingAlertModal extends Component
{
    public const POLL_SECONDS = 15;

    public const SOUND_EVENT = 'crm-waiting-alert';

    /**
     * @var list<array<string, mixed>>
     */
    #[Locked]
    public array $items = [];

    #[Locked]
    public int $total = 0;

    /**
     * Todos los casos que esperan para el usuario (no solo los que se pintan): «Recordar» los pospone todos.
     *
     * @var list<string>
     */
    #[Locked]
    public array $waitingIds = [];

    #[Locked]
    public string $hostPanel = '';

    /**
     * Casos que ya sonaron en esta pestaña.
     *
     * @var list<string>
     */
    #[Locked]
    public array $announced = [];

    /**
     * Caso que el analista tiene abierto en el chat (lo informa el navegador en cada sondeo): ahí no
     * se le muestra la modal de ese caso.
     */
    #[Locked]
    public string $viewing = '';

    public function mount(): void
    {
        $this->hostPanel = (string) Filament::getCurrentPanel()?->getId();
    }

    /**
     * Sondeo del navegador. `$pinned`: el caso en pantalla mientras el analista elige la razón para
     * ocultarlo; se mantiene primero para que la modal no cambie de caso ni borre lo que eligió.
     */
    public function refresh(mixed $viewing = null, mixed $pinned = null): void
    {
        $this->viewing = self::validId($viewing);
        $user = $this->user();

        if ($user === null) {
            $this->skipRender();

            return;
        }

        $before = $this->signature();
        $this->load($user, announce: true, pinned: self::validId($pinned));

        if ($before === $this->signature()) {
            $this->skipRender();
        }
    }

    /**
     * «Atender ahora»: toma, releva o abre el caso según su estado, y abre el chat.
     */
    public function attend(string $handoffId): void
    {
        $user = $this->user();
        $envelope = $user !== null ? $this->envelope($handoffId) : null;

        if ($user === null || $envelope === null || ! CrmIncomingAlerts::canSee($user, $envelope)) {
            $this->gone('Esta conversación ya no está disponible.');

            return;
        }

        if ($envelope->released_at !== null || $envelope->closed_at !== null) {
            $this->gone('Esta conversación ya se cerró o volvió al bot.');

            return;
        }

        if (! CrmWaitingAlerts::concernsUser($user, $envelope)) {
            $this->gone('Este caso lo atiende o lo tiene asignado otro compañero.', 'info');

            return;
        }

        $userId = (int) $user->getKey();

        if ($envelope->taken_at !== null && (int) $envelope->taken_by === $userId) {
            $this->closeAndOpen($envelope);

            return;
        }

        if (! CrmWaitingAlerts::stillWaiting($envelope)) {
            $this->gone('Ya le respondieron a este cliente.', 'info');

            return;
        }

        if ($envelope->taken_at === null) {
            $this->claim($envelope, $user);

            return;
        }

        $result = app(CrmHandoffRelay::class)->relay($envelope, $userId, $userId, false);

        if ($result['ok'] !== true) {
            $this->relayFailed($result['reason'], $envelope);

            return;
        }

        Notification::make()
            ->title('Ahora atiendes a este cliente')
            ->body('Le llegó un aviso del cambio de persona. El bot sigue en pausa: respóndele ya.')
            ->success()
            ->send();

        $this->closeAndOpen($envelope);
    }

    /**
     * «Ver la conversación»: abre el chat sin tomarlo; vuelve a avisar en dos minutos si sigue sin respuesta.
     */
    public function open(string $handoffId): void
    {
        $user = $this->user();
        $envelope = $user !== null ? $this->envelope($handoffId) : null;

        if ($user === null || $envelope === null || ! CrmIncomingAlerts::canSee($user, $envelope)) {
            $this->gone('Esta conversación ya no está disponible.');

            return;
        }

        $this->closeAndOpen($envelope);
    }

    /**
     * «No volver a mostrar este mensaje»: el analista deja de ver este caso con una razón rápida
     * («Otro» pide una línea). La modal se cierra entera y calla un minuto, aunque esperen más casos.
     */
    public function dismiss(string $handoffId, mixed $choice = null, mixed $text = null): void
    {
        $this->resetErrorBag('dismissReason');
        $user = $this->user();
        $envelope = $user !== null ? $this->envelope($handoffId) : null;

        if ($user === null || $envelope === null || ! CrmIncomingAlerts::canSee($user, $envelope)) {
            $this->gone('Esta conversación ya no está disponible.');

            return;
        }

        $reason = CrmWaitingAlerts::reasonText(is_string($choice) ? $choice : '', is_string($text) ? $text : '');

        if ($reason === null) {
            $this->addError('dismissReason', ($choice ?? '') === CrmWaitingAlerts::REASON_OTHER
                ? 'Escribe en una línea por qué no lo atiendes.'
                : 'Elige una razón.');

            return;
        }

        try {
            $result = CrmWaitingAlerts::dismiss($user, $envelope, $reason);
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('dismissReason', 'No se pudo guardar. Intenta de nuevo en un momento.');

            return;
        }

        if ($result['ok'] !== true) {
            match ($result['reason']) {
                'mine' => $this->gone('Este caso ya es tuyo: respóndelo o devuélvelo a la cola.'),
                'gone' => $this->gone('Esta conversación ya se cerró o volvió al bot.', 'info'),
                default => $this->addError('dismissReason', 'Elige una razón.'),
            };

            return;
        }

        $left = count(array_diff($this->waitingIds, [(string) $envelope->handoff_id]));
        $this->silence((int) $user->getKey());

        Notification::make()
            ->title('No volverás a ver este caso en el aviso')
            ->body($left > 0
                ? 'Tu razón quedó registrada. '.($left === 1 ? 'Queda 1 cliente esperando' : 'Quedan '.$left.' clientes esperando').': el aviso vuelve en un minuto.'
                : 'Tu razón quedó registrada. Sigue en la cola para tus compañeros.')
            ->success()
            ->send();
    }

    /**
     * «Recordar en 1 hora»: cierra la modal y pospone una hora todos los casos que esperan ahora.
     * Si llega otro cliente esperando, sí avisa.
     */
    public function remind(): void
    {
        $user = $this->user();

        if ($user === null) {
            return;
        }

        CrmWaitingAlerts::snooze((int) $user->getKey(), $this->waitingIds !== [] ? $this->waitingIds : array_column($this->items, 'id'), CrmWaitingAlerts::REMIND_SECONDS);
        CrmAlertAudit::snoozed((int) $user->getKey(), array_map('strval', $this->waitingIds !== [] ? $this->waitingIds : array_column($this->items, 'id')), CrmAlertAudit::MODAL_WAITING);
        $this->items = [];
        $this->total = 0;
        $this->waitingIds = [];
        $this->dispatch('crm-waiting-alert-closed');

        Notification::make()
            ->title('Te lo recordamos en 1 hora')
            ->body('Si llega otro cliente esperando, te avisamos.')
            ->info()
            ->send();
    }

    public function render(): View
    {
        return view('livewire.crm-waiting-alert-modal', [
            'current' => $this->items[0] ?? null,
            'others' => array_slice($this->items, 1),
            'more' => max(0, $this->total - count($this->items)),
            'pollSeconds' => self::POLL_SECONDS,
            'soundEvent' => self::SOUND_EVENT,
            'relayMinutes' => CrmInboxWatch::relayMinutes(),
            'reasonMin' => CrmWaitingAlerts::REASON_MIN,
            'otherMax' => CrmWaitingAlerts::OTHER_MAX,
            'reasons' => CrmWaitingAlerts::REASONS,
            'reasonOther' => CrmWaitingAlerts::REASON_OTHER,
        ]);
    }

    private function claim(CrmHandoffEnvelope $envelope, User $user): void
    {
        $userId = (int) $user->getKey();
        $result = app(CrmHandoffTakeover::class)->claim($envelope, $userId);

        if ($result['ok'] !== true) {
            Notification::make()
                ->title($result['reason'] === 'cap' ? 'Tienes '.CrmHandoffTakeover::capacity().' casos en atención' : 'No se pudo tomar el caso')
                ->body($result['reason'] === 'cap'
                    ? 'Es el tope por analista. Cierra o devuelve alguno, o pide a un compañero que lo tome.'
                    : 'El bot sigue respondiendo. Intenta de nuevo en un momento.')
                ->status($result['reason'] === 'cap' ? 'warning' : 'danger')
                ->send();

            return;
        }

        $envelope->refresh();

        if ((int) $envelope->taken_by !== $userId) {
            $this->takenByOther($envelope);

            return;
        }

        $introduced = app(CrmHandoffReply::class)->introduce($envelope, $userId, (string) $user->name);

        Notification::make()
            ->title('Caso tomado')
            ->body($introduced['ok'] === true
                ? 'El cliente ya sabe que lo atiendes. Respóndele ya: lleva rato esperando.'
                : 'No se pudo decir tu nombre por WhatsApp. Reintenta la presentación en el hilo. El bot ya no responde.')
            ->status($introduced['ok'] === true ? 'success' : 'warning')
            ->send();

        $this->closeAndOpen($envelope);
    }

    private function relayFailed(string $reason, CrmHandoffEnvelope $envelope): void
    {
        if ($reason === 'changed' || $reason === 'not_taken') {
            $envelope->refresh();

            if ($envelope->taken_at !== null && $envelope->taken_by !== null) {
                $this->takenByOther($envelope);

                return;
            }

            $this->gone('El caso cambió en este momento. Revísalo de nuevo.');

            return;
        }

        Notification::make()
            ->title('No se pudo atender el caso')
            ->body(match ($reason) {
                'cap' => 'Llegaste al tope de casos en atención. Cierra o devuelve alguno primero.',
                'forbidden' => 'Ya le respondieron o quien lo atiende volvió a responder.',
                'invalid' => 'Solo lo puede atender alguien de su departamento.',
                default => 'Intenta de nuevo en un momento.',
            })
            ->warning()
            ->send();

        $user = $this->user();

        if ($user !== null) {
            $this->load($user, announce: false);
        }
    }

    private function load(User $user, bool $announce, string $pinned = ''): void
    {
        $userId = (int) $user->getKey();

        if (! CrmIncomingAlerts::showsModals($user)
            || ! in_array(CrmInboxPresence::chosen($userId), [CrmInboxPresence::AVAILABLE, CrmInboxPresence::BUSY], true)
            || CrmWaitingAlerts::isQuiet($userId)) {
            $this->items = [];
            $this->total = 0;
            $this->waitingIds = [];

            return;
        }

        $pending = CrmWaitingAlerts::pendingFor($user, null, $this->viewing !== '' ? $this->viewing : null, $pinned !== '' ? $pinned : null);
        $this->items = $pending['items'];
        $this->total = $pending['total'];
        $this->waitingIds = $pending['ids'];

        $fresh = array_values(array_diff(array_column($this->items, 'id'), $this->announced));

        if ($fresh !== []) {
            $this->announced = array_slice([...$this->announced, ...$fresh], -200);

            if ($announce) {
                $this->dispatch(self::SOUND_EVENT, ids: $fresh);
            }
        }
    }

    private function takenByOther(CrmHandoffEnvelope $envelope): void
    {
        $taker = trim((string) User::query()->whereKey($envelope->taken_by)->value('name'));

        Notification::make()
            ->title(($taker !== '' ? CrmAnalystName::given($taker) : 'Un compañero').' ya atiende este caso')
            ->body('Se adelantó por segundos. Sigue con el siguiente cliente que espera.')
            ->info()
            ->send();

        $user = $this->user();

        if ($user !== null) {
            $this->load($user, announce: false);
        }
    }

    private function gone(string $message, string $status = 'warning'): void
    {
        Notification::make()->title($message)->status($status)->send();
        $user = $this->user();

        if ($user !== null) {
            $this->load($user, announce: false);
        }
    }

    /**
     * Cierra la modal y abre el chat del caso: ese caso no vuelve en dos minutos (ni mientras esté
     * abierto en el chat) y la modal calla un minuto para que el analista pueda responder.
     */
    private function closeAndOpen(CrmHandoffEnvelope $envelope): void
    {
        $user = $this->user();

        if ($user !== null) {
            $userId = (int) $user->getKey();
            CrmWaitingAlerts::snooze($userId, [(string) $envelope->handoff_id]);
            CrmWaitingAlerts::quiet($userId);
        }

        $this->items = [];
        $this->total = 0;
        $this->waitingIds = [];
        $this->viewing = (string) $envelope->handoff_id;
        // Livewire no repinta un componente que redirige y esta modal persiste entre páginas (@persist):
        // el navegador la oculta con este evento y la vuelve a pintar ya vacía al terminar la navegación.
        $this->dispatch('crm-waiting-alert-closed');
        $this->openInbox($envelope);
    }

    private function openInbox(CrmHandoffEnvelope $envelope): void
    {
        $user = $this->user();
        $panel = CrmIncomingAlerts::panelForUser($envelope->area, $user !== null ? CrmIncomingAlerts::panelsFor($user) : [], $this->hostPanel);

        $this->redirect(CrmIncomingAlerts::inboxUrl($panel, (string) $envelope->handoff_id), navigate: $panel === $this->hostPanel);
    }

    private function envelope(string $handoffId): ?CrmHandoffEnvelope
    {
        if (preg_match('/^\d{1,18}$/', $handoffId) !== 1) {
            return null;
        }

        return CrmHandoffEnvelope::query()->where('handoff_id', $handoffId)->first();
    }

    /**
     * Cierra la modal y la calla un minuto en todas las pestañas del usuario.
     */
    private function silence(int $userId): void
    {
        CrmWaitingAlerts::quiet($userId);
        $this->items = [];
        $this->total = 0;
        $this->waitingIds = [];
        $this->dispatch('crm-waiting-alert-closed');
    }

    private static function validId(mixed $value): string
    {
        return is_string($value) && preg_match('/^\d{1,18}$/', $value) === 1 ? $value : '';
    }

    private function signature(): string
    {
        return md5((string) json_encode([$this->items, $this->total]));
    }

    private function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
