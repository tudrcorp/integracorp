<?php

namespace App\Providers\Filament;

use App\Filament\AvatarProviders\BoringAvatarsProvider;
use App\Filament\Operations\Pages\Dashboard;
use App\Filament\Operations\Pages\DashboardOperaciones;
use App\Filament\Operations\Pages\DashboardProveedor;
use App\Filament\Operations\Widgets\AffiliationChart;
use App\Filament\Operations\Widgets\StatsOverview;
use App\Filament\Operations\Widgets\StatsOverviewPlan;
use App\Filament\Operations\Widgets\TotalAfiliacionesPorEstado;
use App\Filament\Shared\Auth\PanelAwareLogin;
use App\Filament\Shared\Telegram\Pages\ConnectTelegram;
use App\Filament\Widgets\WelcomeUserLiquidGlassWidget;
use App\Http\Middleware\DuplicatedSession;
use App\Support\Filament\OperationsPanelNavigationGroups;
use App\Support\Telegram\TelegramUserMenu;
use Filament\Actions\Action;
use Filament\Enums\GlobalSearchPosition;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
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

class OperationsPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('operations')
            ->path('operations')
            ->login(PanelAwareLogin::class)
            ->passwordReset()
            ->profile()
            ->spa()
            /** La bitácora de Inventario TDG precarga su página al pasar el mouse por «Ver» (wire:navigate.hover propio). */
            ->spaUrlExceptions(fn (): array => ['*/operations/inventario-tdg/bitacora*'])
            ->colors([
                'primary' => '#2d89ca',
            ])
            ->sidebarCollapsibleOnDesktop()
            ->brandLogo(asset('image/logoNewTDG.png'))
            ->darkModeBrandLogo(asset('image/logoTDG.png'))
            ->brandLogoHeight('3rem')
            ->databaseNotifications()
            /** Igual que Negocios y Telemedicina: la campanita se entera en segundos de un aviso nuevo (p. ej. «Expediente listo»). */
            ->databaseNotificationsPolling('10s')
            ->databaseTransactions()
            ->breadcrumbs(false)
            ->maxContentWidth(Width::Full)
            ->globalSearch(position: GlobalSearchPosition::Topbar)
            ->globalSearchDebounce('350ms')
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->globalSearchFieldKeyBindingSuffix()
            ->favicon(asset('image/ico_Android_IOS.png'))
            ->discoverResources(in: app_path('Filament/Operations/Resources'), for: 'App\Filament\Operations\Resources')
            ->discoverPages(in: app_path('Filament/Operations/Pages'), for: 'App\Filament\Operations\Pages')
            ->pages([
                Dashboard::class,
                ConnectTelegram::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Operations/Widgets'), for: 'App\Filament\Operations\Widgets')
            ->widgets([
                WelcomeUserLiquidGlassWidget::class,
                StatsOverview::class,
                StatsOverviewPlan::class,
                TotalAfiliacionesPorEstado::class,
                AffiliationChart::class,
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
            ->authMiddleware([
                Authenticate::class,
                DuplicatedSession::class,
            ])
            ->plugins([
                FilamentBackgroundsPlugin::make()
                    ->imageProvider(
                        MyImages::make()
                            ->directory('backgroundBusenissPanelLogin')
                    ),
            ])
            ->userMenuItems([
                TelegramUserMenu::action(),
                'profile' => fn (Action $action) => $action->label('PERFIL DE USUARIO'),
                'logout' => fn (Action $action) => $action
                    ->label('CERRAR SESIÓN')
                    ->color('danger')
                    ->url(route('internal')),
                Action::make('business')
                    ->label('NEGOCIOS')
                    ->icon('heroicon-o-building-office-2')
                    ->color('warning')
                    ->hidden(function () {
                        $user = Auth::user()->departament;
                        if (in_array('SUPERADMIN', $user)) {
                            return false;
                        }

                        return true;
                    })
                    ->action(fn () => redirect(route('filament.business.pages.dashboard'))),
            ])
            ->defaultAvatarProvider(BoringAvatarsProvider::class)
            ->navigationGroups(OperationsPanelNavigationGroups::definitions())
            /** Modal «llegó una conversación» del CRM de WhatsApp, con sonido, en todas las páginas. */
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.hooks.crm-incoming-alert')
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                fn () => view('filament.panels.internal-quick-nav')
            )
            ->renderHook(
                PanelsRenderHook::CONTENT_START,
                fn () => view('filament.hooks.business-helpdesk-tickets-ticker-wrapper', [
                    'fullWidth' => true,
                ])
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.operations.helpdesks.helpdesk-tour-script')
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.operations.hooks.case-follow-up-chat-panel')
            )
            /** Campanita: se sacude, brilla y vibra cuando llega una notificación nueva. */
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.operations.partials.database-notifications-alert')
            )
            /** Aviso con sonido: medicamentos NO CUBIERTOS en Plan Especial 30K/40K/50K (solo analistas TDG). */
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.operations.hooks.non-covered-medication-alert')
            )
            /** Aviso con sonido: Farmadoc aceptó un pedido (analistas TDG de Operaciones y superadmin). */
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.operations.hooks.farmadoc-acceptance-alert')
            )
            /** Dashboard de Operaciones: tokens de color, animaciones y modo presentación. */
            ->renderHook(
                PanelsRenderHook::PAGE_START,
                fn () => view('filament.operations.dashboard.page-start', ['branding' => true]),
                scopes: DashboardOperaciones::class,
            )
            /** Dashboard del Proveedor: mismo concepto, sin la barra de TDG en presentación. */
            ->renderHook(
                PanelsRenderHook::PAGE_START,
                fn () => view('filament.operations.dashboard.page-start', ['branding' => false]),
                scopes: DashboardProveedor::class,
            )
            /** Dashboard de proveedores: mismo concepto, con la barra de TDG en presentación. */
            ->renderHook(
                PanelsRenderHook::PAGE_START,
                fn () => view('filament.operations.dashboard.page-start', ['branding' => true, 'brandingLabel' => 'Red de proveedores']),
                scopes: \App\Filament\Operations\Pages\DashboardRedProveedores::class,
            )
            /** Facturas a pacientes, Ajustes de Inventario, Traslados TDG, Pedido de Medicamentos y Descuentos Inventario TDG: spinner en la pestaña pulsada mientras carga la tabla. */
            ->renderHook(
                PanelsRenderHook::PAGE_START,
                fn () => view('filament.hooks.tab-loading-indicator'),
                scopes: [
                    \App\Filament\Operations\Resources\OperationMedicationInvoices\Pages\ListOperationMedicationInvoices::class,
                    \App\Filament\Operations\Resources\FarmadocInventoryAdjustments\Pages\ListFarmadocInventoryAdjustments::class,
                    \App\Filament\Operations\Resources\FarmadocBranchTransfers\Pages\ListFarmadocBranchTransfers::class,
                    \App\Filament\Operations\Resources\FarmadocTransferOrders\Pages\ListFarmadocTransferOrders::class,
                    \App\Filament\Operations\Resources\FarmadocBranchDispatches\Pages\ListFarmadocBranchDispatches::class,
                ],
            )
            ->defaultThemeMode(ThemeMode::Light)
            ->viteTheme('resources/css/filament/admin/theme.css');
    }
}
