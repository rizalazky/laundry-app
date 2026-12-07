<?php

namespace App\Actions\Accounting;

use App\Models\Branch;
use App\Models\CashSettlement;
use App\Models\ChartOfAccount;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Support\Facades\DB;

class GetFinancialClearingBalance
{
    /**
     * Return the current branch-level book balance available for cash deposit,
     * EDC settlement, or payment gateway settlement. Asset balances are debit minus credit.
     */
    public function handle(int $tenantId, int $branchId, string $sourceType, bool $forUpdate = false): string
    {
        $accountCode = match ($sourceType) {
            CashSettlement::SOURCE_OUTLET_CASH,
            CashSettlement::SOURCE_WORKSHOP_CASH => '1000',
            CashSettlement::SOURCE_EDC => '1030',
            CashSettlement::SOURCE_PAYMENT_GATEWAY => '1020',
            default => throw new DomainException('Jenis sumber settlement tidak valid.'),
        };

        $branchExists = Branch::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereKey($branchId)
            ->exists();

        if (! $branchExists) {
            throw new DomainException('Cabang tidak ditemukan, nonaktif, atau bukan milik tenant ini.');
        }

        $account = in_array($sourceType, [
            CashSettlement::SOURCE_OUTLET_CASH,
            CashSettlement::SOURCE_WORKSHOP_CASH,
        ], true)
            ? app(AccountingAccountResolver::class)->cash($tenantId, $branchId)
            : ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->whereNull('branch_id')
                ->where('code', $accountCode)
                ->where('is_active', true)
                ->where('account_type', 'asset')
                ->where('is_group', false)
                ->first();

        if ($account === null) {
            throw new DomainException(
                match ($accountCode) {
                    '1030' => 'Akun EDC Clearing (1030) tidak tersedia atau tidak aktif.',
                    '1020' => 'Akun QRIS / Payment Gateway (1020) tidak tersedia atau tidak aktif.',
                    default => 'Akun Kas (1000) tidak tersedia atau tidak aktif.',
                }
            );
        }

        $balanceQuery = DB::table('journal_entries as entries')
            ->join('journals', 'journals.id', '=', 'entries.journal_id')
            ->where('entries.tenant_id', $tenantId)
            ->where('journals.tenant_id', $tenantId)
            ->where('journals.branch_id', $branchId)
            ->where('entries.coa_id', $account->getKey());

        if ($forUpdate) {
            // Settlement runs after locking the branch row. Read and lock the
            // matching ledger rows individually so MySQL performs a current read
            // instead of reusing an earlier REPEATABLE READ aggregate snapshot.
            $entries = $balanceQuery
                ->select(['entries.debit', 'entries.credit'])
                ->lockForUpdate()
                ->get();

            $balance = $entries->reduce(
                fn (BigDecimal $total, object $entry): BigDecimal => $total
                    ->plus((string) $entry->debit)
                    ->minus((string) $entry->credit),
                BigDecimal::zero(),
            );
        } else {
            $balance = $balanceQuery
                ->selectRaw('COALESCE(SUM(entries.debit - entries.credit), 0) as balance')
                ->value('balance');
        }

        return BigDecimal::of((string) ($balance ?? '0'))
            ->toScale(2)
            ->__toString();
    }
}
