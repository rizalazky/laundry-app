<?php

namespace App\Filament\Owner\Widgets;

use App\Models\Branch;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class OutletCashDrawerSummary extends StatsOverviewWidget
{
    protected ?string $heading = 'Kas Laci Outlet';

    protected ?string $description = 'Saldo kas tunai per outlet berdasarkan jurnal, termasuk mutasi masuk dan keluar hari ini.';

    protected ?string $pollingInterval = '60s';

    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 'full';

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

    protected function getStats(): array
    {
        $user = static::authenticatedActor();

        if ($user === null || ! $user->is_active || $user->role !== 'tenant_owner' || $user->tenant_id === null) {
            return [];
        }

        $branches = Branch::withoutGlobalScope('tenant')
            ->where('tenant_id', $user->tenant_id)
            ->where('is_active', true)
            ->where('is_workshop', false)
            ->orderBy('name')
            ->get(['id', 'name']);

        if ($branches->isEmpty()) {
            return [];
        }

        $todayStart = now()->startOfDay();
        $todayEnd = now()->endOfDay();
        $branchIds = $branches->modelKeys();

        $balances = DB::table('journal_entries as entries')
            ->join('journals as journal', function ($join): void {
                $join->on('journal.id', '=', 'entries.journal_id')
                    ->on('journal.tenant_id', '=', 'entries.tenant_id');
            })
            ->join('chart_of_accounts as account', function ($join): void {
                $join->on('account.id', '=', 'entries.coa_id')
                    ->on('account.tenant_id', '=', 'entries.tenant_id');
            })
            ->join('chart_of_accounts as cash_group', function ($join): void {
                $join->on('cash_group.id', '=', 'account.parent_id')
                    ->on('cash_group.tenant_id', '=', 'account.tenant_id');
            })
            ->where('entries.tenant_id', $user->tenant_id)
            ->where('journal.tenant_id', $user->tenant_id)
            ->where('account.tenant_id', $user->tenant_id)
            ->where('cash_group.tenant_id', $user->tenant_id)
            ->whereIn('account.branch_id', $branchIds)
            ->where('account.is_system', true)
            ->where('account.is_group', false)
            ->where('account.account_type', 'asset')
            ->where('cash_group.code', 'G110')
            ->where('cash_group.is_group', true)
            ->whereColumn('journal.branch_id', 'account.branch_id')
            ->selectRaw('
                account.branch_id,
                COALESCE(SUM(entries.debit - entries.credit), 0) as balance,
                COALESCE(SUM(CASE WHEN journal.journal_date BETWEEN ? AND ? THEN entries.debit ELSE 0 END), 0) as incoming_today,
                COALESCE(SUM(CASE WHEN journal.journal_date BETWEEN ? AND ? THEN entries.credit ELSE 0 END), 0) as outgoing_today
            ', [$todayStart, $todayEnd, $todayStart, $todayEnd])
            ->groupBy('account.branch_id')
            ->get()
            ->keyBy('branch_id');

        return $branches
            ->map(function (Branch $branch) use ($balances): Stat {
                $balance = $balances->get($branch->getKey());

                $currentBalance = (string) ($balance?->balance ?? '0');
                $incomingToday = (string) ($balance?->incoming_today ?? '0');
                $outgoingToday = (string) ($balance?->outgoing_today ?? '0');

                return Stat::make($branch->name, $this->formatCurrency($currentBalance))
                    ->description(
                        'Masuk hari ini '.$this->formatCurrency($incomingToday)
                        .' · Keluar hari ini '.$this->formatCurrency($outgoingToday),
                    )
                    ->descriptionIcon('heroicon-m-wallet')
                    ->color(BigDecimal::of($currentBalance)->isLessThan(0) ? 'danger' : 'success');
            })
            ->all();
    }

    private static function authenticatedActor(): ?User
    {
        $authenticatedUserId = Auth::id();

        return $authenticatedUserId === null
            ? null
            : User::query()->find($authenticatedUserId);
    }

    private function formatCurrency(string|int|float|null $amount): string
    {
        $rounded = (string) BigDecimal::of((string) ($amount ?? '0'))
            ->toScale(2, RoundingMode::HalfUp);
        $negative = str_starts_with($rounded, '-');
        $digits = ltrim($rounded, '-');
        [$whole, $fraction] = array_pad(explode('.', $digits, 2), 2, '00');
        $formattedWhole = preg_replace('/\\B(?=(\\d{3})+(?!\\d))/', '.', $whole) ?? $whole;

        return ($negative ? '-Rp ' : 'Rp ').$formattedWhole.','.str_pad($fraction, 2, '0');
    }
}
