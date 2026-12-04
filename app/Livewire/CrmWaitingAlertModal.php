<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Models\CrmHandoffEnvelope;
use App\Models\User;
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
 * se vacía, reaparece encima del chat). «No volver a mostrar este mensaje» pide una razón obligatoria.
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

    public function refresh(mixed $viewing = null): void
    {
        $this->viewing = is_string($viewing) && preg_match('/^\d{1,18}$/', $viewing) === 1 ? $viewing : '';
        $user = $this->user();

        if ($user === null) {
            $this->skipRender();

            return;
        }

        $before = $this->signature();
        $this->load($user, announce: true);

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
     * «No volver a mostrar este mensaje»: el analista deja de ver este caso en la modal, con su razón.
     */
    public function dismiss(string $handoffId, mixed $reason = null): void
    {
        $this->resetErrorBag('dismissReason');
        $user = $this->user();
        $envelope = $user !== null ? $this->envelope($handoffId) : null;

        if ($user === null || $envelope === null || ! CrmIncomingAlerts::canSee($user, $envelope)) {
            $this->gone('Esta conversación ya no está disponible.');

            return;
        }

        $text = is_string($reason) ? trim($reason) : '';
        $length = mb_strlen($text);

        if ($length < CrmWaitingAlerts::REASON_MIN || $length > CrmWaitingAlerts::REASON_MAX) {
            $this->addError('dismissReason', $length < CrmWaitingAlerts::REASON_MIN
                ? 'Escribe la razón (al menos '.CrmWaitingAlerts::REASON_MIN.' caracteres).'
                : 'La razón puede tener hasta '.CrmWaitingAlerts::REASON_MAX.' caracteres.');

            return;
        }

        try {
            $result = CrmWaitingAlerts::dismiss($user, $envelope, $text);
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('dismissReason', 'No se pudo guardar. Intenta de nuevo en un momento.');

            return;
        }

        if ($result['ok'] !== true) {
            match ($result['reason']) {
                'mine' => $this->gone('Este caso ya es tuyo: respóndelo o devuélvelo a la cola.'),
                'gone' => $this->gone('Esta conversación ya se cerró o volvió al bot.', 'info'),
                default => $this->addError('dismissReason', 'Escribe la razón (al menos '.CrmWaitingAlerts::REASON_MIN.' caracteres).'),
            };

            return;
        }

        Notification::make()
            ->title('No volverás a ver este caso en el aviso')
            ->body('Sigue en la cola para tus compañeros. Tu razón quedó registrada.')
            ->success()
            ->send();

        $this->load($user, announce: false);
    }

    /**
     * «Recordar en 2 min»: cierra la modal; vuelve si en dos minutos siguen sin respuesta.
     */
    public function remind(): void
    {
        $user = $this->user();

        if ($user === null) {
            return;
        }

        CrmWaitingAlerts::snooze((int) $user->getKey(), array_column($this->items, 'id'));
        $this->load($user, announce: false);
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
            'reasonMax' => CrmWaitingAlerts::REASON_MAX,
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

    private function load(User $user, bool $announce): void
    {
        $userId = (int) $user->getKey();

        if (! in_array(CrmInboxPresence::chosen($userId), [CrmInboxPresence::AVAILABLE, CrmInboxPresence::BUSY], true)) {
            $this->items = [];
            $this->total = 0;

            return;
        }

        if (CrmWaitingAlerts::isQuiet($userId)) {
            $this->items = [];
            $this->total = 0;

            return;
        }

        $pending = CrmWaitingAlerts::pendingFor($user, null, $this->viewing !== '' ? $this->viewing : null);
        $this->items = $pending['items'];
        $this->total = $pending['total'];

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
        $this->viewing = (string) $envelope->handoff_id;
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
