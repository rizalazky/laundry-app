<?php

namespace App\Filament\App\Support;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\User;

class EmployeeLoanPostingAccountOptions
{
    /**
     * @return array<int, string>
     */
    public static function forActor(?User $actor): array
    {
        if ($actor === null || $actor->tenant_id === null) {
            return [];
        }

        $options = [];
        $managedBranchIds = $actor->role === 'branch_manager'
            ? $actor->branches()
                ->where('branches.tenant_id', $actor->tenant_id)
                ->where('branches.is_active', true)
                ->pluck('branches.id')
            : null;

        if ($actor->role !== 'branch_manager') {
            $tenantCash = ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->whereNull('branch_id')
                ->where('code', '1000')
                ->where('account_type', 'asset')
                ->where('is_group', false)
                ->where('is_active', true)
                ->first();

            if ($tenantCash !== null) {
                $options[$tenantCash->getKey()] = 'Kas Perusahaan — '.$tenantCash->code;
            }
        }

        $cashAccounts = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $actor->tenant_id)
            ->whereNotNull('branch_id')
            ->where('account_type', 'asset')
            ->where('is_group', false)
            ->where('is_system', true)
            ->where('is_active', true)
            ->whereHas('parent', fn ($query) => $query->where('code', 'G110')->where('is_group', true))
            ->when(
                $managedBranchIds !== null,
                fn ($query) => $query->whereIn('branch_id', $managedBranchIds),
            )
            ->with('branch')
            ->orderBy('code')
            ->get();

        foreach ($cashAccounts as $account) {
            $options[$account->getKey()] = 'Kas '.($account->branch?->name ?? 'Cabang').' — '.$account->code;
        }

        if ($actor->role !== 'branch_manager') {
            $bankAccounts = BankAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->where('is_active', true)
                ->with(['account.parent'])
                ->orderBy('bank_name')
                ->get();

            foreach ($bankAccounts as $bankAccount) {
                $account = $bankAccount->account;

                if (
                    $account === null
                    || ! $account->is_active
                    || $account->is_group
                    || $account->account_type !== 'asset'
                    || $account->branch_id !== null
                    || $account->parent?->code !== 'G120'
                ) {
                    continue;
                }

                $options[$account->getKey()] = sprintf(
                    '%s — %s (****%s)',
                    $bankAccount->bank_name,
                    $account->code,
                    substr($bankAccount->account_number, -4),
                );
            }
        }

        return $options;
    }
}
