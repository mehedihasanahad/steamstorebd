<?php

namespace App\Providers\Filament;

use App\Filament\Pages\InventoryOverview;
use App\Http\Middleware\EnsureUserIsNotBlocked;
use App\Http\Middleware\RequireTwoFactorChallenge;
use App\Filament\Pages\SiteSettings;
use App\Filament\Widgets\MonthlyProfitChartWidget;
use App\Filament\Widgets\RecentOrdersWidget;
use App\Filament\Widgets\StatsOverviewWidget;
use App\Filament\Widgets\StockAlertWidget;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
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
            ->colors([
                'primary' => Color::Sky,
            ])
            ->brandName('Steam Store BD')
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Pages\Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                StatsOverviewWidget::class,
                MonthlyProfitChartWidget::class,
                StockAlertWidget::class,
                RecentOrdersWidget::class,
            ])
            ->navigationGroups([
                NavigationGroup::make('Catalog'),
                NavigationGroup::make('Orders'),
                NavigationGroup::make('Marketing'),
                NavigationGroup::make('Customers'),
                NavigationGroup::make('Settings'),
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
                // The panel builds its own stack and never passes through the
                // `web` group, so the block has to be named here too.
                EnsureUserIsNotBlocked::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                // After Authenticate, so there is a user to ask about, and
                // across every authenticated panel route rather than a chosen
                // few: a gate with a page behind it is not a gate.
                RequireTwoFactorChallenge::class,
            ]);
    }
}
