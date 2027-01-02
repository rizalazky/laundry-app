<?php

namespace App\Providers\Filament;

use App\Filament\App\Pages\Billing;
use App\Filament\App\Pages\GeneralSettings;
use App\Filament\App\Pages\PaymentGatewaySettings;
use App\Filament\App\Pages\TukarPoin;
use App\Filament\App\Resources\ActivityLogs\ActivityLogResource;
use App\Filament\App\Resources\AffiliateReferrals\AffiliateReferralResource;
use App\Filament\App\Resources\CourierTasks\CourierTaskResource;
use App\Filament\App\Resources\MassInvoices\MassInvoiceResource;
use App\Filament\App\Resources\MassInvoiceSchedules\MassInvoiceScheduleResource;
use App\Filament\App\Resources\PaymentMethods\PaymentMethodResource;
use App\Filament\App\Resources\Promos\PromoResource;
use App\Filament\App\Resources\Raffles\RaffleResource;
use App\Filament\App\Resources\RaffleTickets\RaffleTicketResource;
use App\Filament\App\Resources\Services\ServiceResource;
use App\Filament\App\Resources\Vouchers\VoucherResource;
use App\Filament\App\Widgets\CompanyFinancialSummary;
use App\Filament\App\Widgets\RecentOrderActivity;
use App\Filament\App\Widgets\TodayAttendanceSummary;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Filament\Auth\SharedTenantLogin;
use App\Filament\Owner\Pages\AccountingReports;
use App\Filament\Owner\Pages\BusinessPerformance;
use App\Filament\Owner\Pages\Dashboard;
use App\Filament\Owner\Pages\ManualJournal;
use App\Filament\Owner\Pages\RolePermissions;
use App\Filament\Owner\Pages\TenantDataReset;
use App\Filament\Owner\Resources\Orders\OrderResource as OwnerOrderResource;
use App\Filament\Owner\Widgets\OnboardingChecklist;
use App\Filament\Owner\Widgets\OutletAccountSummary;
use App\Filament\Owner\Widgets\OutletCashDrawerSummary;
use App\Http\Middleware\EnsureActiveSubscription;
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
            ->tenantMiddleware([EnsureActiveSubscription::class], isPersistent: true)
            ->login(SharedTenantLogin::class)
            ->passwordReset(RequestPasswordReset::class, ResetPassword::class)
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
            ->resources([
                ActivityLogResource::class,
                AffiliateReferralResource::class,
                CourierTaskResource::class,
                MassInvoiceScheduleResource::class,
                MassInvoiceResource::class,
                OwnerOrderResource::class,
                PaymentMethodResource::class,
                PromoResource::class,
                RaffleTicketResource::class,
                RaffleResource::class,
                ServiceResource::class,
                VoucherResource::class,
            ])
            ->pages([
                Dashboard::class,
                RolePermissions::class,
                AccountingReports::class,
                BusinessPerformance::class,
                ManualJournal::class,
                Billing::class,
                GeneralSettings::class,
                PaymentGatewaySettings::class,
                TenantDataReset::class,
                TukarPoin::class,
            ])
            ->widgets([
                OnboardingChecklist::class,
                CompanyFinancialSummary::class,
                TodayAttendanceSummary::class,
                RecentOrderActivity::class,
                OutletCashDrawerSummary::class,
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
