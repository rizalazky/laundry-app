<?php

namespace App\Filament\App\Widgets;

use App\Actions\Dashboard\GetDashboardFinancialSummary;
use App\Models\User;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

class CompanyFinancialSummary extends StatsOverviewWidget
{
    protected ?string $heading = 'Ringkasan Keuangan';

    protected ?string $description = 'Omzet kotor, diskon, omzet bersih, pembayaran, dan sisa tagihan bulan berjalan.';

    protected static ?int $sort = 0;

    protected GetDashboardFinancialSummary $financialSummary;

    public function boot(GetDashboardFinancialSummary $financialSummary): void
    {
        $this->financialSummary = $financialSummary;
    }

    public static function canView(): bool
    {
        $user = static::authenticatedActor();

        return $user !== null
            && $user->is_active
            && $user->tenant_id !== null
            && $user->role === 'tenant_owner';
    }

    public function hydrate(): void
    {
        abort_unless(static::canView(), 403);
    }

    private static function authenticatedActor(): ?User
    {
        $authenticatedUserId = Auth::id();

        return $authenticatedUserId === null
            ? null
            : User::query()->find($authenticatedUserId);
    }

    protected function getStats(): array
    {
        $user = static::authenticatedActor();

        if ($user === null || ! $user->is_active || $user->role !== 'tenant_owner') {
            return [];
        }

        $summary = $this->financialSummary->handle($user);

        return [
            Stat::make('Omzet Kotor Bulan Ini', $this->formatCurrency($summary['monthly_gross_turnover']))
                ->description('Subtotal order non-batal sebelum diskon')
                ->descriptionIcon('heroicon-m-chart-bar'),

            Stat::make('Diskon Bulan Ini', $this->formatCurrency($summary['monthly_discount_total']))
                ->description('Membership, promo, voucher, dan diskon manual')
                ->descriptionIcon('heroicon-m-receipt-percent'),

            Stat::make('Omzet Bersih Bulan Ini', $this->formatCurrency($summary['monthly_turnover']))
                ->description('Omzet kotor dikurangi seluruh diskon')
                ->descriptionIcon('heroicon-m-banknotes'),

            Stat::make('Pembayaran Bersih Bulan Ini', $this->formatCurrency($summary['monthly_net_payments']))
                ->description('Pembayaran masuk dikurangi refund')
                ->descriptionIcon('heroicon-m-banknotes'),

            Stat::make('Sisa Tagihan', $this->formatCurrency($summary['outstanding_balance']))
                ->description('Total tagihan order aktif yang belum lunas')
                ->descriptionIcon('heroicon-m-receipt-percent'),
        ];
    }

    private function formatCurrency(string $amount): string
    {
        $value = (float) $amount;
        $prefix = $value < 0 ? '-Rp ' : 'Rp ';

        return $prefix.number_format(abs($value), 2, ',', '.');
    }
}
