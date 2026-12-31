<?php

namespace App\Actions\Accounting;

use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

class GenerateFinancialReports
{
    /**
     * @throws DomainException
     */
    public function generalJournal(
        int $tenantId,
        CarbonInterface $from,
        CarbonInterface $to,
        ?int $branchId = null,
    ): Collection {
        $this->assertTenantAccess($tenantId);
        $this->assertBranchAccess($tenantId, $branchId);
        $this->assertDateRange($from, $to);

        return Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereBetween('journal_date', [$from, $to])
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->with([
                'entries' => fn ($query) => $query
                    ->withoutGlobalScope('tenant')
                    ->orderBy('id')
                    ->with(['account' => fn ($accountQuery) => $accountQuery->withoutGlobalScope('tenant')]),
            ])
            ->orderBy('journal_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array{
     *   account: ChartOfAccount,
     *   from: string,
     *   to: string,
     *   opening_balance: string,
     *   total_debit: string,
     *   total_credit: string,
     *   closing_balance: string,
     *   entries: Collection<int, JournalEntry>
     * }
     *
     * @throws DomainException
     */
    public function generalLedger(
        int $tenantId,
        int $accountId,
        CarbonInterface $from,
        CarbonInterface $to,
        ?int $branchId = null,
    ): array {
        $this->assertTenantAccess($tenantId);
        $this->assertBranchAccess($tenantId, $branchId);
        $this->assertDateRange($from, $to);

        $account = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->find($accountId);

        if ($account === null) {
            throw new DomainException('Akun tidak ditemukan untuk tenant ini.');
        }

        if ($account->is_group) {
            throw new DomainException('Akun kategori tidak dapat memiliki buku besar. Pilih akun detail.');
        }

        if ($branchId !== null && $account->branch_id !== null && (int) $account->branch_id !== $branchId) {
            throw new DomainException('Akun kas tersebut bukan milik cabang laporan yang dipilih.');
        }

        $baseQuery = $this->scopedEntries($tenantId, $branchId);

        $openingEntries = (clone $baseQuery)
            ->where('coa_id', $accountId)
            ->whereHas('journal', fn (Builder $query) => $query->where('journal_date', '<', $from))
            ->get(['debit', 'credit']);

        $openingBalance = $this->accountBalance($account, $openingEntries);
        $entries = (clone $baseQuery)
            ->where('coa_id', $accountId)
            ->whereHas('journal', fn (Builder $query) => $query->whereBetween('journal_date', [$from, $to]))
            ->with('journal')
            ->get()
            ->sortBy(fn (JournalEntry $entry): string => sprintf(
                '%s-%020d',
                $entry->journal?->journal_date?->format('Y-m-d H:i:s') ?? '',
                $entry->id,
            ))
            ->values();

        $runningBalance = $openingBalance;
        $totalDebit = BigDecimal::zero();
        $totalCredit = BigDecimal::zero();

        foreach ($entries as $entry) {
            $debit = BigDecimal::of((string) $entry->debit);
            $credit = BigDecimal::of((string) $entry->credit);
            $totalDebit = $totalDebit->plus($debit);
            $totalCredit = $totalCredit->plus($credit);
            $runningBalance = $this->applyMovement($account, $runningBalance, $debit, $credit);
            $entry->setAttribute('running_balance', $this->money($runningBalance));
        }

        return [
            'account' => $account,
            'from' => $from->toDateTimeString(),
            'to' => $to->toDateTimeString(),
            'opening_balance' => $this->money($openingBalance),
            'total_debit' => $this->money($totalDebit),
            'total_credit' => $this->money($totalCredit),
            'closing_balance' => $this->money($runningBalance),
            'entries' => $entries,
        ];
    }

    /**
     * @return array{
     *   from: string,
     *   to: string,
     *   revenue_accounts: Collection<int, array{account: ChartOfAccount, amount: string, depth: int}>,
     *   expense_accounts: Collection<int, array{account: ChartOfAccount, amount: string, depth: int}>,
     *   gross_revenue: string,
     *   sales_discount_total: string,
     *   sales_return_total: string,
     *   total_revenue: string,
     *   total_expenses: string,
     *   net_income: string
     * }
     *
     * @throws DomainException
     */
    public function incomeStatement(
        int $tenantId,
        CarbonInterface $from,
        CarbonInterface $to,
        ?int $branchId = null,
    ): array {
        $this->assertTenantAccess($tenantId);
        $this->assertBranchAccess($tenantId, $branchId);
        $this->assertDateRange($from, $to);

        $totals = $this->totalsByAccount(
            $this->scopedEntries($tenantId, $branchId)
                ->whereHas('journal', fn (Builder $query) => $query->whereBetween('journal_date', [$from, $to])),
        );

        $revenueData = $this->hierarchicalAccountRows($tenantId, 'revenue', $totals);
        $expenseData = $this->hierarchicalAccountRows($tenantId, 'expense', $totals);

        $revenueAccounts = $revenueData['rows'];
        $expenseAccounts = $expenseData['rows'];
        // Totals include posting accounts only. Group rows are display aggregates
        // and must never be added again to the financial statement total.
        $totalRevenue = $revenueData['total'];
        $totalExpenses = $expenseData['total'];

        // Accounts 4050 (Diskon Penjualan) and 4060 (Retur Penjualan) are
        // contra-revenue accounts. Their debit-normal balances are negative
        // under the revenue sign convention, so add them back to net revenue
        // to derive gross revenue, keeping discounts and refunds visible as
        // separate lines.
        $salesDiscountTotal = $this->contraRevenueTotal($tenantId, '4050', $totals);
        $salesReturnTotal = $this->contraRevenueTotal($tenantId, '4060', $totals);
        $grossRevenue = $totalRevenue->plus($salesDiscountTotal)->plus($salesReturnTotal);

        return [
            'from' => $from->toDateTimeString(),
            'to' => $to->toDateTimeString(),
            'revenue_accounts' => $revenueAccounts,
            'expense_accounts' => $expenseAccounts,
            'gross_revenue' => $this->money($grossRevenue),
            'sales_discount_total' => $this->money($salesDiscountTotal),
            'sales_return_total' => $this->money($salesReturnTotal),
            'total_revenue' => $this->money($totalRevenue),
            'total_expenses' => $this->money($totalExpenses),
            'net_income' => $this->money($totalRevenue->minus($totalExpenses)),
        ];
    }

    /**
     * @return array{
     *   as_of: string,
     *   asset_accounts: Collection<int, array{account: ChartOfAccount, amount: string, depth: int}>,
     *   liability_accounts: Collection<int, array{account: ChartOfAccount, amount: string, depth: int}>,
     *   equity_accounts: Collection<int, array{account: ChartOfAccount, amount: string, depth: int}>,
     *   current_year_earnings: string,
     *   total_assets: string,
     *   total_liabilities: string,
     *   total_equity: string,
     *   total_liabilities_and_equity: string,
     *   difference: string,
     *   is_balanced: bool
     * }
     *
     * @throws DomainException
     */
    public function balanceSheet(
        int $tenantId,
        CarbonInterface $asOf,
        ?int $branchId = null,
    ): array {
        $this->assertTenantAccess($tenantId);
        $this->assertBranchAccess($tenantId, $branchId);

        $totals = $this->totalsByAccount(
            $this->scopedEntries($tenantId, $branchId)
                ->whereHas('journal', fn (Builder $query) => $query->where('journal_date', '<=', $asOf)),
        );

        $assetData = $this->hierarchicalAccountRows($tenantId, 'asset', $totals);
        $liabilityData = $this->hierarchicalAccountRows($tenantId, 'liability', $totals);
        $equityData = $this->hierarchicalAccountRows($tenantId, 'equity', $totals);

        $assetAccounts = $assetData['rows'];
        $liabilityAccounts = $liabilityData['rows'];
        $equityAccounts = $equityData['rows'];
        $totalAssets = $assetData['total'];
        $totalLiabilities = $liabilityData['total'];
        $postedEquity = $equityData['total'];

        // Revenue and expense accounts are temporary accounts. Include the current
        // fiscal year's result as an unposted "current earnings" equity component;
        // this does not create a journal or replace a formal year-end closing entry.
        $yearStart = Carbon::parse($asOf->format('Y-01-01 00:00:00'), $asOf->getTimezone());
        $currentYearResult = BigDecimal::of($this->incomeStatement(
            $tenantId,
            $yearStart,
            $asOf,
            $branchId,
        )['net_income']);

        $totalEquity = $postedEquity->plus($currentYearResult);
        $totalLiabilitiesAndEquity = $totalLiabilities->plus($totalEquity);
        $difference = $totalAssets->minus($totalLiabilitiesAndEquity);

        return [
            'as_of' => $asOf->toDateTimeString(),
            'asset_accounts' => $assetAccounts,
            'liability_accounts' => $liabilityAccounts,
            'equity_accounts' => $equityAccounts,
            'current_year_earnings' => $this->money($currentYearResult),
            'total_assets' => $this->money($totalAssets),
            'total_liabilities' => $this->money($totalLiabilities),
            'total_equity' => $this->money($totalEquity),
            'total_liabilities_and_equity' => $this->money($totalLiabilitiesAndEquity),
            'difference' => $this->money($difference),
            'is_balanced' => $difference->isZero(),
        ];
    }

    /**
     * @return array{
     *   from: string,
     *   to: string,
     *   opening_equity: string,
     *   net_income: string,
     *   equity_movements: Collection<int, array{account: ChartOfAccount, amount: string, depth: int}>,
     *   total_equity_movements: string,
     *   total_changes: string,
     *   closing_equity: string,
     *   reconciliation_difference: string,
     *   is_reconciled: bool
     * }
     *
     * @throws DomainException
     */
    public function statementOfChangesInEquity(
        int $tenantId,
        CarbonInterface $from,
        CarbonInterface $to,
        ?int $branchId = null,
    ): array {
        $this->assertTenantAccess($tenantId);
        $this->assertBranchAccess($tenantId, $branchId);
        $this->assertDateRange($from, $to);

        $openingAsOf = Carbon::instance($from->toDateTime())->subSecond();
        $openingEquity = $this->equityPosition($tenantId, $openingAsOf, $branchId);
        $closingEquity = $this->equityPosition($tenantId, $to, $branchId);
        $incomeStatement = $this->incomeStatement($tenantId, $from, $to, $branchId);

        $movementTotals = $this->totalsByAccount(
            $this->scopedEntries($tenantId, $branchId)
                ->whereHas('journal', fn (Builder $query) => $query->whereBetween('journal_date', [$from, $to]))
                ->whereHas('account', fn (Builder $query) => $query
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $tenantId)
                    ->where('account_type', 'equity')),
        );

        $equityData = $this->hierarchicalAccountRows($tenantId, 'equity', $movementTotals);
        $equityMovements = $equityData['rows']
            ->filter(fn (array $movement): bool => ! BigDecimal::of($movement['amount'])->isZero())
            ->values();
        // The helper total is the sum of posting accounts only, not group rows.
        $totalEquityMovements = $equityData['total'];
        $netIncome = BigDecimal::of($incomeStatement['net_income']);
        $totalChanges = $netIncome->plus($totalEquityMovements);
        $calculatedClosingEquity = $openingEquity->plus($totalChanges);
        $reconciliationDifference = $closingEquity->minus($calculatedClosingEquity);

        return [
            'from' => $from->toDateTimeString(),
            'to' => $to->toDateTimeString(),
            'opening_equity' => $this->money($openingEquity),
            'net_income' => $this->money($netIncome),
            'equity_movements' => $equityMovements,
            'total_equity_movements' => $this->money($totalEquityMovements),
            'total_changes' => $this->money($totalChanges),
            'closing_equity' => $this->money($closingEquity),
            'reconciliation_difference' => $this->money($reconciliationDifference),
            'is_reconciled' => $reconciliationDifference->isZero(),
        ];
    }

    /**
     * Positive total of a contra-revenue account (debit-normal) for the period.
     *
     * @param  Collection<int, array{debit: BigDecimal, credit: BigDecimal}>  $totals
     */
    private function contraRevenueTotal(int $tenantId, string $code, Collection $totals): BigDecimal
    {
        $account = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('code', $code)
            ->where('account_type', 'revenue')
            ->where('is_group', false)
            ->first();

        if ($account === null) {
            return BigDecimal::zero();
        }

        $amounts = $totals->get($account->getKey(), [
            'debit' => BigDecimal::zero(),
            'credit' => BigDecimal::zero(),
        ]);

        $balance = $this->accountBalanceFromTotals('revenue', $amounts['debit'], $amounts['credit']);

        return BigDecimal::zero()->minus($balance);
    }

    /**
     * Build a flattened account hierarchy for one account class.
     *
     * Detail accounts provide the source balances. Group balances are calculated
     * recursively from their descendants and are display-only aggregates.
     *
     * @return array{
     *   rows: Collection<int, array{account: ChartOfAccount, amount: string, depth: int}>,
     *   total: BigDecimal
     * }
     */
    private function hierarchicalAccountRows(int $tenantId, string $accountType, Collection $totals): array
    {
        $accounts = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('account_type', $accountType)
            ->orderBy('code')
            ->get();

        $children = $accounts->groupBy(fn (ChartOfAccount $account): int => (int) ($account->parent_id ?? 0));
        $balances = [];
        $calculating = [];

        $calculateBalance = function (ChartOfAccount $account) use (
            &$calculateBalance,
            &$balances,
            &$calculating,
            $children,
            $totals,
            $accountType,
        ): BigDecimal {
            $accountId = (int) $account->getKey();

            if (isset($balances[$accountId])) {
                return $balances[$accountId];
            }

            // Protect report generation from malformed legacy hierarchy data.
            if (isset($calculating[$accountId])) {
                return BigDecimal::zero();
            }

            $calculating[$accountId] = true;

            if ($account->is_group) {
                $balance = ($children->get($accountId, collect()))
                    ->reduce(
                        fn (BigDecimal $sum, ChartOfAccount $child): BigDecimal => $sum->plus($calculateBalance($child)),
                        BigDecimal::zero(),
                    );
            } else {
                $amounts = $totals->get($accountId, [
                    'debit' => BigDecimal::zero(),
                    'credit' => BigDecimal::zero(),
                ]);

                $balance = $this->accountBalanceFromTotals(
                    $accountType,
                    $amounts['debit'],
                    $amounts['credit'],
                );
            }

            unset($calculating[$accountId]);

            return $balances[$accountId] = $balance;
        };

        $rows = collect();
        $visited = [];

        $append = function (ChartOfAccount $account, int $depth) use (
            &$append,
            &$visited,
            &$rows,
            $children,
            $calculateBalance,
        ): void {
            $accountId = (int) $account->getKey();

            if (isset($visited[$accountId])) {
                return;
            }

            $visited[$accountId] = true;
            $rows->push([
                'account' => $account,
                'amount' => $this->money($calculateBalance($account)),
                'depth' => $depth,
            ]);

            foreach ($children->get($accountId, collect()) as $child) {
                $append($child, $depth + 1);
            }
        };

        foreach ($accounts->whereNull('parent_id') as $root) {
            $append($root, 0);
        }

        // Keep malformed/orphaned legacy rows visible rather than silently hiding them.
        foreach ($accounts as $account) {
            $append($account, 0);
        }

        $postingTotal = $accounts
            ->where('is_group', false)
            ->reduce(
                fn (BigDecimal $sum, ChartOfAccount $account): BigDecimal => $sum->plus($calculateBalance($account)),
                BigDecimal::zero(),
            );

        return [
            'rows' => $rows,
            'total' => $postingTotal,
        ];
    }

    private function equityPosition(int $tenantId, CarbonInterface $asOf, ?int $branchId): BigDecimal
    {
        $totals = $this->totalsByAccount(
            $this->scopedEntries($tenantId, $branchId)
                ->whereHas('journal', fn (Builder $query) => $query->where('journal_date', '<=', $asOf)),
        );

        $accounts = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('is_group', false)
            ->whereIn('account_type', ['equity', 'revenue', 'expense'])
            ->get();

        $equity = BigDecimal::zero();
        $accumulatedEarnings = BigDecimal::zero();

        foreach ($accounts as $account) {
            $amounts = $totals->get($account->id, [
                'debit' => BigDecimal::zero(),
                'credit' => BigDecimal::zero(),
            ]);
            $balance = $this->accountBalanceFromTotals($account->account_type, $amounts['debit'], $amounts['credit']);

            if ($account->account_type === 'equity') {
                $equity = $equity->plus($balance);
            } elseif ($account->account_type === 'revenue') {
                $accumulatedEarnings = $accumulatedEarnings->plus($balance);
            } else {
                $accumulatedEarnings = $accumulatedEarnings->minus($balance);
            }
        }

        return $equity->plus($accumulatedEarnings);
    }

    private function scopedEntries(int $tenantId, ?int $branchId): Builder
    {
        return JournalEntry::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereHas('journal', fn (Builder $query) => $query
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->when($branchId !== null, fn (Builder $journalQuery) => $journalQuery->where('branch_id', $branchId)));
    }

    /**
     * @return Collection<int, array{debit: BigDecimal, credit: BigDecimal}>
     */
    private function totalsByAccount(Builder $query): Collection
    {
        return $query
            ->selectRaw('coa_id, SUM(debit) as total_debit, SUM(credit) as total_credit')
            ->groupBy('coa_id')
            ->get()
            ->mapWithKeys(fn (JournalEntry $entry): array => [
                $entry->coa_id => [
                    'debit' => BigDecimal::of((string) $entry->total_debit),
                    'credit' => BigDecimal::of((string) $entry->total_credit),
                ],
            ]);
    }

    /**
     * @param  Collection<int, JournalEntry>  $entries
     */
    private function accountBalance(ChartOfAccount $account, Collection $entries): BigDecimal
    {
        $debit = BigDecimal::zero();
        $credit = BigDecimal::zero();

        foreach ($entries as $entry) {
            $debit = $debit->plus(BigDecimal::of((string) $entry->debit));
            $credit = $credit->plus(BigDecimal::of((string) $entry->credit));
        }

        return $this->accountBalanceFromTotals($account->account_type, $debit, $credit);
    }

    private function accountBalanceFromTotals(string $accountType, BigDecimal $debit, BigDecimal $credit): BigDecimal
    {
        return in_array($accountType, ['asset', 'expense'], true)
            ? $debit->minus($credit)
            : $credit->minus($debit);
    }

    private function applyMovement(
        ChartOfAccount $account,
        BigDecimal $balance,
        BigDecimal $debit,
        BigDecimal $credit,
    ): BigDecimal {
        return in_array($account->account_type, ['asset', 'expense'], true)
            ? $balance->plus($debit)->minus($credit)
            : $balance->plus($credit)->minus($debit);
    }

    private function money(BigDecimal $amount): string
    {
        return (string) $amount->toScale(2);
    }

    private function assertTenantAccess(int $tenantId): void
    {
        $user = $this->authenticatedActor();

        if ($user === null || ! $user->is_active || ! $user->hasPermissionTo('reports.view')) {
            throw new DomainException('Anda tidak memiliki izin untuk melihat laporan keuangan.');
        }

        if (
            $user->role !== 'super_admin'
            && ($user->tenant_id === null || (int) $user->tenant_id !== $tenantId)
        ) {
            throw new DomainException('Tenant laporan tidak sesuai dengan tenant pengguna.');
        }
    }

    private function assertBranchAccess(int $tenantId, ?int $branchId): void
    {
        $user = $this->authenticatedActor();

        if ($user === null) {
            throw new DomainException('Anda tidak memiliki izin untuk melihat laporan keuangan.');
        }

        if ($branchId === null) {
            if (! in_array($user->role, ['tenant_owner', 'super_admin'], true)) {
                throw new DomainException('Pengguna cabang hanya dapat melihat laporan untuk cabang yang ditugaskan.');
            }

            return;
        }

        $branchExists = Branch::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereKey($branchId)
            ->exists();

        if (! $branchExists) {
            throw new DomainException('Cabang laporan tidak ditemukan atau bukan milik tenant ini.');
        }

        if (
            ! in_array($user->role, ['tenant_owner', 'super_admin'], true)
            && ! $user->branches()
                ->whereKey($branchId)
                ->where('branches.tenant_id', $tenantId)
                ->where('branches.is_active', true)
                ->exists()
        ) {
            throw new DomainException('Pengguna tidak memiliki akses ke cabang laporan ini.');
        }
    }

    private function authenticatedActor(): ?User
    {
        $authenticatedUserId = Auth::id();

        return $authenticatedUserId === null
            ? null
            : User::query()->find($authenticatedUserId);
    }

    private function assertDateRange(CarbonInterface $from, CarbonInterface $to): void
    {
        if ($from->greaterThan($to)) {
            throw new DomainException('Tanggal awal laporan tidak boleh melewati tanggal akhir.');
        }
    }
}
