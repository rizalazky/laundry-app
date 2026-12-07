<?php

namespace App\\Actions\\Accounting;

use App\\Models\\Branch;
use App\\Models\\ChartOfAccount;
use DomainException;

class AccountingAccountResolver
{
    /**
     * Resolve the cash detail account owned by a specific outlet/workshop.
     *
     * A supplied branch ID is strict: it must resolve to that branch's active,
     * tenant-owned system cash account. The legacy tenant cash account is only
     * used for historical/system operations that have no branch context.
     *
     * @throws DomainException
     */
    public function cash(int $tenantId, ?int $branchId): ChartOfAccount
    {
        if ($branchId === null) {
            $account = ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->whereNull('branch_id')
                ->where('code', '1000')
                ->where('account_type', 'asset')
                ->where('is_group', false)
                ->where('is_active', true)
                ->first();

            if ($account === null) {
                throw new DomainException('Akun Kas tenant (1000) tidak tersedia, aktif, atau bukan akun detail.');
            }

            return $account;
        }

        $branch = Branch::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereKey($branchId)
            ->first();

        if ($branch === null) {
            throw new DomainException('Cabang kas tidak ditemukan, nonaktif, atau bukan milik tenant ini.');
        }

        $account = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('branch_id', $branch->getKey())
            ->where('account_type', 'asset')
            ->where('is_group', false)
            ->where('is_active', true)
            ->first();

        $parentIsCashGroup = $account !== null && ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereKey($account->parent_id)
            ->where('code', 'G110')
            ->where('is_group', true)
            ->exists();

        if ($account === null || ! $account->is_system || ! $parentIsCashGroup) {
            throw new DomainException('Akun kas untuk cabang ini tidak tersedia, nonaktif, atau tidak valid. Periksa konfigurasi COA cabang.');
        }

        return $account;
    }
}
