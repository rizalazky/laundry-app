<?php

namespace App\Actions\EmployeeLoans;

use App\Actions\Accounting\AccountingAccountResolver;
use App\Models\ChartOfAccount;
use App\Models\User;
use DomainException;

class ResolveEmployeeLoanPostingAccount
{
    public function __construct(private AccountingAccountResolver $accounts) {}

    public function handle(User $actor, int $accountId): ChartOfAccount
    {
        $account = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $actor->tenant_id)
            ->whereKey($accountId)
            ->where('account_type', 'asset')
            ->where('is_group', false)
            ->where('is_active', true)
            ->first();

        if ($account === null) {
            throw new DomainException('Akun kas/bank tidak ditemukan, nonaktif, atau bukan akun aset detail milik tenant ini.');
        }

        if ($account->branch_id !== null) {
            $resolved = $this->accounts->cash((int) $actor->tenant_id, (int) $account->branch_id);

            if ((int) $resolved->getKey() !== (int) $account->getKey()) {
                throw new DomainException('Akun kas yang dipilih bukan akun kas resmi untuk cabang tersebut.');
            }

            if (
                $actor->role === 'branch_manager'
                && ! $actor->branches()
                    ->where('branches.tenant_id', $actor->tenant_id)
                    ->where('branches.is_active', true)
                    ->whereKey($account->branch_id)
                    ->exists()
            ) {
                throw new DomainException('Akun kas cabang berada di luar cakupan cabang yang Anda kelola.');
            }

            return $resolved;
        }

        if ($actor->role === 'branch_manager') {
            throw new DomainException('Manager cabang harus menggunakan akun kas dari cabang yang dikelolanya.');
        }

        $tenantCash = $this->accounts->cash((int) $actor->tenant_id, null);

        if ((int) $tenantCash->getKey() === (int) $account->getKey()) {
            return $tenantCash;
        }

        return $this->accounts->bankAccount((int) $actor->tenant_id, (int) $account->getKey());
    }
}
