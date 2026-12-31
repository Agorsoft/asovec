<?php

namespace App\Providers\Filament;

use App\Filament\Pages\HelpPage;
use App\Filament\Pages\UpdatePage;
use App\Http\Middleware\RedirectToAssociationSetup;
use App\Http\Middleware\RequireValidLicense;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->profile()
            ->login()
            ->userMenuItems([
                Action::make('update')
                    ->label('Actualizar')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->url(fn (): string => UpdatePage::getUrl())
                    ->visible(fn (): bool => Auth::user()?->is_admin ?? false),
                Action::make('help')
                    ->label('Ayuda')
                    ->icon(Heroicon::OutlinedQuestionMarkCircle)
                    ->url(fn (): string => HelpPage::getUrl()),
            ])
            ->colors([
                'primary' => Color::Sky,
            ])
            ->font('Poppins')
            ->brandLogo(asset('images/logo.svg'))
            ->favicon(asset('images/favicon.svg'))
            ->sidebarWidth('19rem')
            ->sidebarCollapsibleOnDesktop()
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): string => view('filament.components.sidebar-accordion')->render(),
            )
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\Filament\Clusters')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                RedirectToAssociationSetup::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                RequireValidLicense::class,
            ], isPersistent: true)
            ->navigationGroups([
                NavigationGroup::make()
                    ->label('Socios y cuotas')
                    ->icon(Heroicon::OutlinedUsers),
                NavigationGroup::make()
                    ->label('Eventos y ventas')
                    ->icon(Heroicon::OutlinedCalendar)
                    ->collapsed(),
                NavigationGroup::make()
                    ->label('Contabilidad')
                    ->icon(Heroicon::OutlinedCurrencyEuro)
                    ->collapsed(),
                NavigationGroup::make()
                    ->label('Comunicaciones')
                    ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                    ->collapsed(),
                NavigationGroup::make()
                    ->label('Documentación')
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->collapsed(),
                NavigationGroup::make()
                    ->label('Configuración')
                    ->icon(Heroicon::OutlinedCog6Tooth)
                    ->collapsed(),
                NavigationGroup::make()
                    ->label('Administración del sistema')
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->collapsed(),
            ]);
    }
}
