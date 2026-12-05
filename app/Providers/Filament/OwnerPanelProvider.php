<?php

namespace App\Providers\Filament;

use App\Filament\Auth\SharedTenantLogin;
use App\Filament\App\Widgets\CompanyFinancialSummary;
use App\Filament\App\Widgets\RecentOrderActivity;
use App\Filament\App\Widgets\TodayAttendanceSummary;
use App\Filament\Owner\Pages\AccountingReports;
use App\Filament\Owner\Pages\BusinessPerformance;
use App\Filament\Owner\Pages\Dashboard;
use App\Filament\Owner\Pages\ManualJournal;
use App\Filament\Owner\Pages\RolePermissions;
use App\Filament\Owner\Widgets\OutletAccountSummary;
use App\Http\Middleware\EnsureTenantOwnerEmailIsVerified;
use App\Models\Tenant;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class OwnerPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('owner')
            ->path('owner')
            ->brandName('Laundry App · Owner')
            ->tenant(Tenant::class, slugAttribute: 'slug')
            ->login(SharedTenantLogin::class)
            ->profile()
            ->multiFactorAuthentication([
                AppAuthentication::make()->recoverable(),
            ])
            ->databaseNotifications()
            ->navigationGroups([
                'Manajemen Perusahaan',
                'Outlet & Workshop',
                'Karyawan & SDM',
                'Pelanggan & CRM',
                'Inventori & Distribusi',
                'Keuangan & Laporan',
                'Pengaturan',
            ])
            ->colors([
                'primary' => Color::Amber,
            ])
            ->viteTheme('resources/css/filament/app/theme.css')
            ->discoverResources(in: app_path('Filament/Owner/Resources'), for: 'App\\Filament\\Owner\\Resources')
            ->pages([
                Dashboard::class,
                RolePermissions::class,
                AccountingReports::class,
                BusinessPerformance::class,
                ManualJournal::class,
            ])
            ->widgets([
                CompanyFinancialSummary::class,
                TodayAttendanceSummary::class,
                RecentOrderActivity::class,
                OutletAccountSummary::class,
            ])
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
            ->authMiddleware([
                Authenticate::class,
                EnsureTenantOwnerEmailIsVerified::class,
            ])
            ->sidebarWidth('17rem');
    }
}
