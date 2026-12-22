<?php

declare(strict_types=1);

namespace App\Filament\Business\Pages;

use App\Models\User;
use App\Support\CrmInbox\CrmChannelHealth;
use App\Support\CrmInbox\CrmEvolutionLines;
use App\Support\Filament\BusinessPanelNavigationGroups;
use App\Support\Filament\UserNavigationAccess;
use App\Support\SecurityAudit;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * Números WhatsApp del bot Sol (SUPERADMIN): estado de cada línea de Evolution, vincular por QR,
 * desvincular, reparar webhook y ajustes, mensaje de prueba y crear una línea nueva. Reemplaza los
 * scripts de terminal. Solo toca líneas de Sol; las de otros sistemas (MariamIA) quedan fuera.
 */
class NumerosWhatsapp extends Page
{
    protected static ?string $navigationLabel = 'Números WhatsApp';

    protected static ?string $title = 'Números WhatsApp';

    protected static ?string $slug = 'numeros-whatsapp';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-device-phone-mobile';

    protected static string|UnitEnum|null $navigationGroup = BusinessPanelNavigationGroups::ARM_CRM;

    protected static ?int $navigationSort = 5;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected string $view = 'filament.crm.pages.numeros-whatsapp';

    /** Segundos tras los que el QR se regenera solo (WhatsApp lo vence a los ~20-40 s). */
    private const QR_REFRESH_SECONDS = 25;

    public ?string $qrLine = null;

    public ?string $qrImage = null;

    public ?string $qrPairingCode = null;

    public int $qrGeneratedAt = 0;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && UserNavigationAccess::isSuperAdmin($user);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    /**
     * Se revalida en cada petición de Livewire, no solo al entrar.
     */
    public function boot(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function getSubheading(): string
    {
        return 'Vincula, desvincula y revisa las líneas de WhatsApp que atiende el bot Sol, sin usar la terminal.';
    }

    public function refreshLines(): void
    {
        CrmEvolutionLines::forget();

        Notification::make()->title('Estado actualizado')->success()->send();
    }

    public function linkAction(): Action
    {
        return Action::make('link')
            ->label(fn (array $arguments): string => $this->lineState($arguments['line'] ?? '') === CrmEvolutionLines::STATE_OPEN ? 'Vincular otro teléfono' : 'Vincular número')
            ->icon(Heroicon::QrCode)
            ->size('sm')
            ->requiresConfirmation(fn (array $arguments): bool => $this->lineState($arguments['line'] ?? '') === CrmEvolutionLines::STATE_OPEN)
            ->modalHeading('La línea ya tiene un teléfono vinculado')
            ->modalDescription('Para vincular otro teléfono primero se desvincula el actual. Mientras tanto el bot no responde por esta línea.')
            ->modalSubmitActionLabel('Desvincular y mostrar el QR')
            ->color(fn (array $arguments): string => $this->lineState($arguments['line'] ?? '') === CrmEvolutionLines::STATE_OPEN ? 'gray' : 'primary')
            ->action(function (array $arguments): void {
                $line = $this->authorizedLine($arguments['line'] ?? null);

                if ($line === null) {
                    return;
                }

                $this->startLinking($line, $this->lineState($line) === CrmEvolutionLines::STATE_OPEN);
            });
    }

    public function showQrAction(): Action
    {
        return Action::make('showQr')
            ->modalHeading(fn (): string => 'Vincular la línea «'.$this->qrLine.'»')
            ->modalDescription('En el teléfono que atenderá esta línea: WhatsApp → Dispositivos vinculados → Vincular un dispositivo, y escanea el código. El código se renueva solo y esta ventana se cierra al detectar la conexión.')
            ->modalWidth('md')
            ->modalContent(fn (): HtmlString => new HtmlString($this->qrHtml()))
            ->modalSubmitActionLabel('Ya lo escaneé')
            ->modalCancelActionLabel('Cerrar')
            ->extraModalFooterActions([
                Action::make('regenerateQr')
                    ->label('Generar otro código')
                    ->icon(Heroicon::ArrowPath)
                    ->color('gray')
                    ->action(function (): void {
                        if ($this->qrLine !== null && CrmEvolutionLines::isManageable($this->qrLine)) {
                            $this->loadQr($this->qrLine);
                        }
                    }),
            ])
            ->action(function (): void {
                $line = $this->qrLine;
                $this->resetQr();

                if ($line === null) {
                    return;
                }

                $state = CrmEvolutionLines::connectionState($line);
                CrmEvolutionLines::forget();

                Notification::make()
                    ->title($state['state'] === CrmEvolutionLines::STATE_OPEN ? 'Línea «'.$line.'» vinculada' : 'La línea «'.$line.'» todavía no está vinculada')
                    ->body($state['detail'])
                    ->status($state['state'] === CrmEvolutionLines::STATE_OPEN ? 'success' : 'warning')
                    ->send();
            });
    }

    /**
     * Lo llama el modal del QR cada pocos segundos: cierra al vincular y renueva el código vencido.
     */
    public function pollQr(): void
    {
        $line = $this->qrLine;

        if ($line === null || ! CrmEvolutionLines::isManageable($line)) {
            return;
        }

        if (CrmEvolutionLines::connectionState($line)['state'] === CrmEvolutionLines::STATE_OPEN) {
            $this->resetQr();
            CrmEvolutionLines::forget();
            $this->unmountAction();

            SecurityAudit::log('AUDIT_CRM_WHATSAPP_LINE_LINKED', 'business.numeros-whatsapp.link', ['line' => $line]);

            Notification::make()->title('Línea «'.$line.'» vinculada')->body('El bot Sol ya recibe los mensajes de este número.')->success()->send();

            return;
        }

        if (time() - $this->qrGeneratedAt >= self::QR_REFRESH_SECONDS) {
            $this->loadQr($line, notify: false);
        }
    }

    public function unlinkAction(): Action
    {
        return Action::make('unlink')
            ->label('Desvincular')
            ->icon(Heroicon::LinkSlash)
            ->color('danger')
            ->size('sm')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => 'Desvincular la línea «'.($arguments['line'] ?? '').'»')
            ->modalDescription('Se cierra la sesión de WhatsApp de este número: el bot Sol deja de recibir y responder sus mensajes hasta que vincules un teléfono de nuevo. La configuración de la línea se conserva.')
            ->modalSubmitActionLabel('Sí, desvincular')
            ->action(function (array $arguments): void {
                $line = $this->authorizedLine($arguments['line'] ?? null);

                if ($line === null) {
                    return;
                }

                $result = CrmEvolutionLines::logout($line);

                SecurityAudit::log($result['ok'] ? 'AUDIT_CRM_WHATSAPP_LINE_UNLINKED' : 'AUDIT_CRM_WHATSAPP_LINE_UNLINK_FAILED', 'business.numeros-whatsapp.unlink', [
                    'line' => $line,
                    'recreated' => $result['recreated'],
                    'note' => $result['note'],
                    'error' => $result['error'],
                ]);

                Notification::make()
                    ->title($result['ok'] ? 'Línea «'.$line.'» desvinculada' : 'No se pudo desvincular')
                    ->body($result['ok']
                        ? trim(($result['note'] ?? '').' Cuando quieras, pulsa «Vincular número» para escanear un QR nuevo.')
                        : $result['error'])
                    ->status($result['ok'] ? 'success' : 'danger')
                    ->persistent(! $result['ok'])
                    ->send();
            });
    }

    public function repairAction(): Action
    {
        return Action::make('repair')
            ->label('Reparar configuración')
            ->icon(Heroicon::WrenchScrewdriver)
            ->color('gray')
            ->size('sm')
            ->action(function (array $arguments): void {
                $line = $this->authorizedLine($arguments['line'] ?? null);

                if ($line === null) {
                    return;
                }

                $result = CrmEvolutionLines::repair($line);

                if ($result['ok']) {
                    SecurityAudit::log('AUDIT_CRM_WHATSAPP_LINE_REPAIRED', 'business.numeros-whatsapp.repair', ['line' => $line]);
                }

                Notification::make()
                    ->title($result['ok'] ? 'Configuración de «'.$line.'» reparada' : 'No se pudo reparar')
                    ->body($result['ok'] ? 'El webhook apunta al bot Sol, con mensajes y entregado/leído, y los grupos se ignoran.' : $result['error'])
                    ->status($result['ok'] ? 'success' : 'danger')
                    ->send();
            });
    }

    public function testAction(): Action
    {
        return Action::make('test')
            ->label('Mensaje de prueba')
            ->icon(Heroicon::PaperAirplane)
            ->color('gray')
            ->size('sm')
            ->modalHeading(fn (array $arguments): string => 'Mensaje de prueba desde «'.($arguments['line'] ?? '').'»')
            ->modalSubmitActionLabel('Enviar')
            ->schema([
                TextInput::make('phone')
                    ->label('Teléfono que recibe la prueba')
                    ->placeholder('04121234567')
                    ->helperText('Con WhatsApp. Acepta 0412…, 58412… o un número internacional.')
                    ->required()
                    ->maxLength(25),
            ])
            ->action(function (array $data, array $arguments): void {
                $line = $this->authorizedLine($arguments['line'] ?? null);

                if ($line === null) {
                    return;
                }

                $result = CrmEvolutionLines::sendTest(
                    $line,
                    (string) $data['phone'],
                    'Mensaje de prueba de la línea «'.$line.'» de Tu Dr. En Casa. Si lo recibiste, el número está bien conectado.',
                );

                SecurityAudit::log('AUDIT_CRM_WHATSAPP_LINE_TEST', 'business.numeros-whatsapp.test', ['line' => $line, 'sent' => $result['ok']]);

                Notification::make()
                    ->title($result['ok'] ? 'Mensaje enviado' : 'No se pudo enviar')
                    ->body($result['ok'] ? 'Revisa el WhatsApp de '.$data['phone'].'.' : $result['error'])
                    ->status($result['ok'] ? 'success' : 'danger')
                    ->send();
            });
    }

    public function createLineAction(): Action
    {
        return Action::make('createLine')
            ->label('Agregar línea')
            ->icon(Heroicon::Plus)
            ->color('primary')
            ->modalHeading('Agregar una línea de WhatsApp para el bot Sol')
            ->modalDescription('Se crea en Evolution con la configuración del bot y se muestra el QR para vincular el teléfono.')
            ->modalSubmitActionLabel('Crear y mostrar el QR')
            ->schema([
                TextInput::make('name')
                    ->label('Nombre de la línea')
                    ->placeholder('sol3')
                    ->helperText('Minúsculas, números, guion o guion bajo. Debe empezar con «'.config('crm-inbox.evolution.manageable_prefix', 'sol').'».')
                    ->required()
                    ->maxLength(40)
                    ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                        if (! CrmEvolutionLines::isManageable(mb_strtolower(trim((string) $value)))) {
                            $fail('Usa un nombre que empiece con «'.config('crm-inbox.evolution.manageable_prefix', 'sol').'», sin espacios ni mayúsculas (por ejemplo sol3).');
                        }
                    }),
            ])
            ->action(function (array $data): void {
                $line = $this->authorizedLine(mb_strtolower(trim((string) $data['name'])));

                if ($line === null) {
                    return;
                }

                $this->startLinking($line, false);
            });
    }

    /**
     * Prepara la línea (la crea si falta, webhook y ajustes del bot) y abre el QR.
     */
    private function startLinking(string $line, bool $logoutFirst): void
    {
        if ($logoutFirst) {
            $logout = CrmEvolutionLines::logout($line);

            if (! $logout['ok']) {
                Notification::make()->title('No se pudo desvincular el teléfono actual')->body($logout['error'])->danger()->send();

                return;
            }

            SecurityAudit::log('AUDIT_CRM_WHATSAPP_LINE_UNLINKED', 'business.numeros-whatsapp.unlink', ['line' => $line, 'relink' => true, 'recreated' => $logout['recreated'], 'note' => $logout['note']]);
        }

        $prepared = CrmEvolutionLines::prepare($line);

        if (! $prepared['ok']) {
            Notification::make()->title('No se pudo preparar la línea')->body($prepared['error'])->danger()->send();

            return;
        }

        if ($prepared['created']) {
            SecurityAudit::log('AUDIT_CRM_WHATSAPP_LINE_CREATED', 'business.numeros-whatsapp.create', ['line' => $line]);
        }

        if (! $this->loadQr($line)) {
            return;
        }

        $this->replaceMountedAction('showQr');
    }

    private function loadQr(string $line, bool $notify = true): bool
    {
        $result = CrmEvolutionLines::qrCode($line);

        if ($result['qr'] === null) {
            $state = CrmEvolutionLines::connectionState($line);

            if ($notify) {
                Notification::make()
                    ->title($state['state'] === CrmEvolutionLines::STATE_OPEN ? 'La línea ya está vinculada' : 'No se pudo generar el código QR')
                    ->body($state['state'] === CrmEvolutionLines::STATE_OPEN ? $state['detail'] : ($result['error'] ?? 'Evolution no devolvió el código. Intenta de nuevo en unos segundos.'))
                    ->status($state['state'] === CrmEvolutionLines::STATE_OPEN ? 'success' : 'danger')
                    ->send();
            }

            return false;
        }

        $this->qrLine = $line;
        $this->qrImage = $result['qr'];
        $this->qrPairingCode = $result['pairing_code'];
        $this->qrGeneratedAt = time();

        return true;
    }

    private function resetQr(): void
    {
        $this->qrLine = null;
        $this->qrImage = null;
        $this->qrPairingCode = null;
        $this->qrGeneratedAt = 0;
    }

    private function qrHtml(): string
    {
        if ($this->qrImage === null || ! str_starts_with($this->qrImage, 'data:image/png;base64,')) {
            return '<p class="text-sm text-gray-600 dark:text-gray-300">No hay código para mostrar. Pulsa «Generar otro código».</p>';
        }

        $pairing = $this->qrPairingCode !== null
            ? '<p class="mt-3 text-center text-sm text-gray-600 dark:text-gray-300">O vincula con el código: <strong class="font-mono tracking-widest">'.e($this->qrPairingCode).'</strong></p>'
            : '';

        return '<div wire:poll.4s="pollQr" class="flex flex-col items-center">'
            .'<img src="'.e($this->qrImage).'" alt="Código QR para vincular WhatsApp" class="h-64 w-64 rounded-lg bg-white p-2" />'
            .$pairing
            .'<p class="mt-3 flex items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400"><span class="inline-block h-2 w-2 animate-pulse rounded-full bg-amber-500"></span>Esperando que escaneen el código…</p>'
            .'</div>';
    }

    /**
     * Revalida el nombre en el servidor: solo líneas de Sol, nunca las de otros sistemas.
     */
    private function authorizedLine(mixed $line): ?string
    {
        abort_unless(static::canAccess(), 403);

        $name = is_string($line) ? mb_strtolower(trim($line)) : '';

        if (! CrmEvolutionLines::isManageable($name)) {
            Notification::make()->title('Línea no permitida')->body('Desde aquí solo se manejan las líneas del bot Sol.')->danger()->send();

            return null;
        }

        return $name;
    }

    private function lineState(string $line): ?string
    {
        foreach (CrmEvolutionLines::snapshot()['lines'] as $row) {
            if ($row['name'] === $line) {
                return $row['state'];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $health = CrmChannelHealth::current();
        $botInstances = CrmEvolutionLines::botInstances();

        return [
            'snapshot' => CrmEvolutionLines::snapshot(),
            'n8n' => $health['checks']['n8n'] ?? null,
            'evolutionUrl' => CrmEvolutionLines::baseUrl(),
            'keyConfigured' => CrmEvolutionLines::isConfigured(),
            'botWebhookUrl' => CrmEvolutionLines::botWebhookUrl(),
            'botEvents' => CrmEvolutionLines::botWebhookEvents(),
            'botInstances' => $botInstances,
            'medicamentosInstances' => CrmEvolutionLines::medicamentosInstances(),
            'secretConfigured' => CrmEvolutionLines::webhookSecret() !== '',
            'drift' => CrmEvolutionLines::configurationDrift(),
            'botReport' => CrmEvolutionLines::botReportedLines(),
            'deployPath' => (string) config('crm-inbox.evolution.bot_deploy_path'),
        ];
    }
}
