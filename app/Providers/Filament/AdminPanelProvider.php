<?php

namespace App\Providers\Filament;

use App\Http\Middleware\SetAdminLocale;
use Filament\FontProviders\GoogleFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\View;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->brandName('Mega Elite')
            // Tinta para las acciones; el ámbar queda para avisos. Grises cálidos de papel.
            ->colors([
                'primary' => Color::Stone,
                'gray' => Color::Stone,
                'warning' => Color::Amber,
                'success' => Color::Green,
                'danger' => Color::Red,
                'info' => Color::Sky,
            ])
            ->font('Barlow', provider: GoogleFontProvider::class)
            ->favicon(asset('favicon.ico'))
            ->spa()
            ->sidebarCollapsibleOnDesktop()
            // Etiquetas en closure: se traducen al mostrar el menú, ya con el idioma del panel.
            ->navigationGroups(collect(\App\Filament\Support\AdminNavigationGroup::cases())
                ->mapWithKeys(fn (\App\Filament\Support\AdminNavigationGroup $group): array => [
                    $group->name => \Filament\Navigation\NavigationGroup::make(fn (): string => $group->getLabel()),
                ])
                ->all())
            ->unsavedChangesAlerts()
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
                \App\Filament\Pages\BotFlows::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([])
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
                SetAdminLocale::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->persistentMiddleware([
                SetAdminLocale::class,
            ])
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => '<link rel="stylesheet" href="'.asset('css/rifax-admin.css').'?v='.@filemtime(public_path('css/rifax-admin.css')).'">',
            );
    }
}
