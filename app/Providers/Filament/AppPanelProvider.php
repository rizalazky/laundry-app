<?php

namespace App\Providers\Filament;

use App\Filament\App\Pages\BranchManagerDashboard;
use App\Filament\App\Pages\CashierDashboard;
use App\Filament\App\Pages\CourierDashboard;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\GeneralSettings;
use App\Filament\App\Pages\PointOfSale;
use App\Filament\App\Pages\ProductionDashboard;
use App\Filament\App\Pages\Tenancy\EditBranchProfile;
use App\Filament\App\Pages\Tenancy\RegisterBranch;
use App\Filament\App\Resources\Customers\CustomerResource;
use App\Filament\App\Resources\Orders\OrderResource;
use App\Filament\Auth\EditUserProfile;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Filament\Auth\SharedTenantLogin;
use App\Http\Middleware\EnsureActiveSubscription;
use App\Http\Middleware\EnsureTenantOwnerEmailIsVerified;
use App\Models\Branch;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Hammadzafar05\MobileBottomNav\MobileBottomNav;
use Hammadzafar05\MobileBottomNav\MobileBottomNavItem;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AppPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('app')
            ->path('app')
            ->brandName('Laundry App')
            ->tenant(Branch::class, slugAttribute: 'code')
            ->tenantRegistration(RegisterBranch::class)
            ->tenantProfile(EditBranchProfile::class)
            ->profile(EditUserProfile::class)
            ->multiFactorAuthentication([
                AppAuthentication::make()->recoverable(),
            ])
            ->databaseNotifications()
            ->tenantMenuItems([
                'profile' => fn (Action $action): Action => $action
                    ->label('Pengaturan Cabang')
                    ->icon('heroicon-m-building-office-2'),
                'register' => fn (Action $action): Action => $action
                    ->label('Tambah Cabang')
                    ->icon('heroicon-m-plus'),
                Action::make('singleBranchNotice')
                    ->label('Akses satu cabang saja.')
                    ->tooltip('Anda hanya memiliki akses ke satu cabang.')
                    ->icon('heroicon-m-building-office-2')
                    ->disabled()
                    ->visible(function (): bool {
                        $user = auth()->user();
                        $panel = Filament::getCurrentPanel()
                            ?? Filament::getPanel('app');

                        return $user !== null
                            && method_exists($user, 'getTenants')
                            && count($user->getTenants($panel)) === 1;
                    }),
            ])
            ->searchableTenantMenu()
            ->tenantMiddleware([
                EnsureActiveSubscription::class,
            ], isPersistent: true)
            ->plugins([
                MobileBottomNav::make()
                    ->items([
                        MobileBottomNavItem::make('Beranda')
                            ->icon('heroicon-o-home')
                            ->activeIcon('heroicon-s-home')
                            ->url(fn (): string => CashierDashboard::getUrl())
                            ->isActive(fn (): bool => url()->current() === url(CashierDashboard::getUrl()))
                            ->visible(fn (): bool => auth()->user()?->is_active === true && auth()->user()?->role === 'cashier'),
                        MobileBottomNavItem::make('Pelanggan')
                            ->icon('heroicon-o-users')
                            ->activeIcon('heroicon-s-users')
                            ->url(fn (): string => CustomerResource::getUrl('index'))
                            ->isActive(fn (): bool => url()->current() === url(CustomerResource::getUrl('index')))
                            ->visible(fn (): bool => auth()->user()?->is_active === true && auth()->user()?->role === 'cashier'),
                        MobileBottomNavItem::make('Kasir')
                            ->icon('heroicon-o-plus-circle')
                            ->activeIcon('heroicon-s-plus-circle')
                            ->url(fn (): string => PointOfSale::getUrl())
                            ->isActive(fn (): bool => url()->current() === url(PointOfSale::getUrl()))
                            ->visible(fn (): bool => auth()->user()?->is_active === true && auth()->user()?->role === 'cashier'),
                        MobileBottomNavItem::make('Order')
                            ->icon('heroicon-o-clipboard-document-list')
                            ->activeIcon('heroicon-s-clipboard-document-list')
                            ->url(fn (): string => OrderResource::getUrl('index'))
                            ->isActive(fn (): bool => url()->current() === url(OrderResource::getUrl('index')))
                            ->visible(fn (): bool => auth()->user()?->is_active === true && auth()->user()?->role === 'cashier'),
                    ])
                    ->moreButtonLabel('Lainnya'),
            ])
            ->navigationGroups([
                'Operasional',
                'Pelanggan & CRM',
                'Karyawan & SDM',
                'Inventori & Distribusi',
                'Keuangan & Laporan',
                'Pengaturan',
            ])
            ->colors([
                'primary' => Color::Amber,
            ])
            ->viteTheme('resources/css/filament/app/theme.css')
            ->discoverResources(in: app_path('Filament/App/Resources'), for: 'App\\Filament\\App\\Resources')
            ->discoverPages(in: app_path('Filament/App/Pages'), for: 'App\\Filament\\App\\Pages')
            ->pages([
                Dashboard::class,
                BranchManagerDashboard::class,
                CashierDashboard::class,
                ProductionDashboard::class,
                CourierDashboard::class,
                GeneralSettings::class,
            ])
            ->discoverWidgets(in: app_path('Filament/App/Widgets'), for: 'App\\Filament\\App\\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->login(SharedTenantLogin::class)
            ->passwordReset(RequestPasswordReset::class, ResetPassword::class)
            ->authMiddleware([
                Authenticate::class,
                EnsureTenantOwnerEmailIsVerified::class,
            ])
            ->sidebarWidth('17rem');
    }
}
