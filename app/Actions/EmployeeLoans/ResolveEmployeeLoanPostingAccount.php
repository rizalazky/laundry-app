<?php

namespace App\Actions\EmployeeLoans;

use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\User;
use DomainException;

class ResolveEmployeeLoanPostingAccount
{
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

        $parent = $account->parent_id === null
            ? null
            : ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->whereKey($account->parent_id)
                ->first();

        if ($account->branch_id !== null) {
            $branch = Branch::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->where('is_active', true)
                ->whereKey($account->branch_id)
                ->first();

            if (
                $branch === null
                || ! $account->is_system
                || $parent?->code !== 'G110'
                || ($actor->role === 'branch_manager' && ! $actor->branches()
                    ->where('branches.tenant_id', $actor->tenant_id)
                    ->where('branches.is_active', true)
                    ->whereKey($branch->getKey())
                    ->exists())
            ) {
                throw new DomainException('Akun kas cabang tidak valid atau berada di luar cakupan cabang yang Anda kelola.');
            }

            return $account;
        }

        if ($account->code === '1000' && $parent?->code === 'G110') {
            if ($actor->role === 'branch_manager') {
                throw new DomainException('Manager cabang harus menggunakan akun kas dari cabang yang dikelolanya atau rekening bank terdaftar.');
            }

            return $account;
        }

        $bankAccountExists = BankAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $actor->tenant_id)
            ->where('coa_id', $account->getKey())
            ->where('is_active', true)
            ->exists();

        if (! $bankAccountExists || $parent?->code !== 'G120' || $actor->role === 'branch_manager') {
            throw new DomainException('Akun harus berupa kas aktif atau rekening bank aktif yang terhubung ke COA grup Bank.');
        }

        return $account;
    }
}
