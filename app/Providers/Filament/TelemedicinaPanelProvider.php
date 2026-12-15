<?php

namespace App\Providers\Filament;

use App\Filament\AvatarProviders\BoringAvatarsProvider;
use App\Filament\Shared\Auth\PanelAwareLogin;
use App\Filament\Shared\Telegram\Pages\ConnectTelegram;
use App\Filament\Telemedicina\Resources\TelemedicineDoctors\TelemedicineDoctorResource;
use App\Filament\Telemedicina\Widgets\WelcomeDoctorWidget;
use App\Http\Middleware\DuplicatedSession;
use App\Support\Telegram\TelegramUserMenu;
use Filament\Actions\Action;
use Filament\Enums\GlobalSearchPosition;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Swis\Filament\Backgrounds\FilamentBackgroundsPlugin;
use Swis\Filament\Backgrounds\ImageProviders\MyImages;

class TelemedicinaPanelProvider extends PanelProvider
{
    public const GLOBAL_SEARCH_PLACEHOLDER = 'Buscar caso, cédula, paciente o diagnóstico…';

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('telemedicina')
            ->path('telemedicina')
            ->login(PanelAwareLogin::class)
            ->registration()
            ->passwordReset()
            ->profile()
            ->spa()
            ->brandLogo(asset('image/logoNewTDG.png'))
            ->darkModeBrandLogo(asset('image/logoTDG.png'))
            ->brandLogoHeight('3rem')
            ->favicon(asset('image/ico_Android_IOS.png'))
            ->sidebarCollapsibleOnDesktop()
            ->globalSearch(position: GlobalSearchPosition::Topbar)
            ->globalSearchDebounce('300ms')
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->globalSearchFieldKeyBindingSuffix()
            ->bootUsing(fn (): mixed => self::registerGlobalSearchPlaceholder())
            ->colors([
                'primary' => '#005ca9',
            ])
            ->navigationGroups([
                NavigationGroup::make()
                    ->label('GESTIÓN TELEMÉDICA')
                    ->icon('healthicons-f-call-centre'),
            ])
            ->discoverResources(in: app_path('Filament/Telemedicina/Resources'), for: 'App\Filament\Telemedicina\Resources')
            ->discoverPages(in: app_path('Filament/Telemedicina/Pages'), for: 'App\Filament\Telemedicina\Pages')
            ->pages([
                Dashboard::class,
                ConnectTelegram::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Telemedicina/Widgets'), for: 'App\Filament\Telemedicina\Widgets')
            ->widgets([
                WelcomeDoctorWidget::class,
                // FilamentInfoWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->databaseNotifications(livewireComponent: null, isLazy: false)
            ->databaseNotificationsPolling('10s')
            ->databaseTransactions()
            ->breadcrumbs(false)
            ->maxContentWidth(Width::Full)
            ->authMiddleware([
                Authenticate::class,
                DuplicatedSession::class,
            ])
            ->registerErrorNotification(
                title: 'ERROR DE EJECUCIÓN',
                body: 'Se produjo un error de ejecución, por favor contacte con el administrador.',
                statusCode: 404,
            )
            ->userMenuItems([
                TelegramUserMenu::action(),
                'profile' => fn (Action $action) => $action->label('PERFIL DEL DOCTOR')
                    ->icon('healthicons-f-doctor-male')
                    ->color('no-urgente')
                    ->url(function () {
                        if (Auth::user()->doctor_id != null) {
                            return TelemedicineDoctorResource::getUrl('view', ['record' => Auth::user()->doctor_id], panel: 'telemedicina');
                        }

                        return TelemedicineDoctorResource::getUrl('create', panel: 'telemedicina');
                    }),
                'logout' => fn (Action $action) => $action
                    ->label('CERRAR SESIÓN')
                    ->color('critico')
                    ->url(route('internal')),
            ])
            ->plugins([
                FilamentBackgroundsPlugin::make()
                    ->imageProvider(
                        MyImages::make()
                            ->directory('backgroundTelemedicinaPanelLogin')
                    ),
            ])
            ->defaultThemeMode(ThemeMode::Light)
            ->defaultAvatarProvider(BoringAvatarsProvider::class)
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.telemedicina.partials.database-notifications-alert')
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                fn () => view('filament.panels.internal-quick-nav')
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.telemedicina.hooks.case-follow-up-chat-panel')
            )
            /** «Crear/Asignar Paciente» (óvalo de la barra superior): solo médicos. */
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): string => \App\Support\Telemedicine\DoctorCaseIntake::doctorFor(auth()->user()) !== null
                    ? \Livewire\Livewire::mount('telemedicina.doctor-case-intake')
                    : ''
            )
            /** Bitácora del panel: fallos que solo ve el navegador (Operaciones → Bitácora del panel). */
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.telemedicina.hooks.panel-log')
            );
    }

    /**
     * El texto del buscador sale de una traducción compartida por todos los
     * paneles; se sobrescribe solo mientras se sirve este panel. Se fuerza la
     * carga del grupo antes de añadir la línea: si no, `addLines` lo marca como
     * cargado y el resto de sus textos quedaría sin traducir.
     */
    public static function registerGlobalSearchPlaceholder(): void
    {
        $locale = app()->getLocale();
        $translator = app('translator');

        $translator->get('filament-panels::global-search.field.placeholder', [], $locale);
        $translator->addLines(
            ['global-search.field.placeholder' => self::GLOBAL_SEARCH_PLACEHOLDER],
            $locale,
            'filament-panels',
        );
    }
}
