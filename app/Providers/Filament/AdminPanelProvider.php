<?php

namespace App\Providers\Filament;

use Althinect\FilamentSpatieRolesPermissions\FilamentSpatieRolesPermissionsPlugin;
use App\Filament\Admin\Pages\HealthCheckResults;
use App\Filament\Admin\Resources\Roles\Pages\EditRole;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Auth\SettingsAppAuthentication;
use App\Filament\PanelSpotlightPlugin;
use App\Http\Middleware\CheckWhitelist;
use App\Http\Middleware\EnsureRequiredTwoFactorAuthentication;
use App\Http\Middleware\UserIsLocked;
use App\Settings\GeneralSettings;
use App\Settings\ThemeSettings;
use Awcodes\Versions\VersionsPlugin;
use CharrafiMed\GlobalSearchModal\GlobalSearchModalPlugin;
use CraftForge\FilamentLanguageSwitcher\FilamentLanguageSwitcherPlugin;
use Exception;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Dashboard as FilamentDashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use LaraZeus\SpatieTranslatable\SpatieTranslatablePlugin;
use Njxqlus\FilamentProgressbar\FilamentProgressbarPlugin;
use ShuvroRoy\FilamentSpatieLaravelHealth\FilamentSpatieLaravelHealthPlugin;
use TomatoPHP\FilamentDeveloperGate\FilamentDeveloperGatePlugin;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('admin')
            ->path('admin')
            ->brandName(fn (): string => app(GeneralSettings::class)->displayName())
            ->favicon(fn (): string => app(ThemeSettings::class)->faviconUrl())
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => view('components.site-meta', ['allowIndexing' => false]))
            ->renderHook(PanelsRenderHook::STYLES_AFTER, fn (): View => view('filament.admin.pages.role-permissions-styles'), scopes: EditRole::class)
            // ->viteTheme('resources/css/filament/admin/theme.css')
            ->colors(function (): array {
                try {
                    $primaryColor = app(ThemeSettings::class)->primary_color;
                } catch (Exception $e) {
                    $primaryColor = '#007bff';
                }

                return ['primary' => $primaryColor];
            })
            ->discoverResources(in: app_path('Filament/Admin/Resources'), for: 'App\\Filament\\Admin\\Resources')
            ->discoverPages(in: app_path('Filament/Admin/Pages'), for: 'App\\Filament\\Admin\\Pages')
            ->pages([
                FilamentDashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Admin/Widgets'), for: 'App\\Filament\\Admin\\Widgets')
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\\Filament\\Clusters')
            ->widgets([
                AccountWidget::class,
            ])
            ->login(Login::class)
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER, fn (): View => view('components.passkey-login'), scopes: Login::class)
            ->multiFactorAuthentication([SettingsAppAuthentication::make()->recoverable()], isRequired: true)
            ->multiFactorAuthenticationRequiredMiddlewareName(EnsureRequiredTwoFactorAuthentication::class)
            ->passwordReset()
            ->profile(EditProfile::class, false)
            // ->emailVerification()
            ->unsavedChangesAlerts()
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            ->sidebarCollapsibleOnDesktop()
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
            ->plugins([
                VersionsPlugin::make()
                    ->widgetSort(1),
                FilamentLanguageSwitcherPlugin::make()
                    ->rememberLocale(days: 30)
                    ->locales(array_keys(config('app.available_locales'))),
                FilamentProgressbarPlugin::make()->color('#29b'),
                SpatieTranslatablePlugin::make()
                    ->defaultLocales(['en', 'de']),
                FilamentSpatieLaravelHealthPlugin::make()
                    ->usingPage(HealthCheckResults::class),
                // FilamentUserActivityPlugin::make(),
                PanelSpotlightPlugin::make(),
                GlobalSearchModalPlugin::make(),
                FilamentDeveloperGatePlugin::make(),
            ])
            ->navigationItems([
                NavigationItem::make('app')
                    ->label(__('general.app'))
                    ->url('/app', shouldOpenInNewTab: false)
                    ->icon('heroicon-o-chevron-double-left')
                    ->sort(0),
            ])
            ->plugin(FilamentSpatieRolesPermissionsPlugin::make())
            ->authMiddleware([
                Authenticate::class,
                UserIsLocked::class,
                CheckWhitelist::class,
            ]);
    }
}
