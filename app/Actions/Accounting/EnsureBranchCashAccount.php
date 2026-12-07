<?php

namespace App\Actions\Accounting;

use App\Models\Branch;
use App\Models\ChartOfAccount;
use DomainException;
use Illuminate\Support\Facades\DB;

class EnsureBranchCashAccount
{
    public function __construct(
        private EnsureDefaultChartOfAccounts $ensureDefaultChartOfAccounts,
    ) {}

    public function handle(Branch|int $branch): ChartOfAccount
    {
        return DB::transaction(function () use ($branch): ChartOfAccount {
            $branchId = $branch instanceof Branch ? $branch->getKey() : $branch;

            $lockedBranch = Branch::withoutGlobalScope('tenant')
                ->whereKey($branchId)
                ->lockForUpdate()
                ->firstOrFail();

            $tenantId = (int) $lockedBranch->tenant_id;

            $this->ensureDefaultChartOfAccounts->handle($tenantId);

            $existing = ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $lockedBranch->getKey())
                ->lockForUpdate()
                ->first();

            $parent = ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->where('code', 'G110')
                ->where('is_group', true)
                ->where('account_type', 'asset')
                ->first();

            if ($parent === null) {
                throw new DomainException('Kategori COA Kas (G110) tidak tersedia untuk tenant ini.');
            }

            if ($existing !== null) {
                if (
                    $existing->is_group
                    || $existing->account_type !== 'asset'
                    || (int) $existing->parent_id !== (int) $parent->getKey()
                ) {
                    throw new DomainException('Akun kas lokasi sudah ada tetapi konfigurasinya tidak sesuai.');
                }

                return $existing;
            }

            $code = 'CASH-'.$lockedBranch->getKey();

            DB::table('chart_of_accounts')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'branch_id' => $lockedBranch->getKey(),
                'parent_id' => $parent->getKey(),
                'code' => $code,
                'name' => 'Kas - '.$lockedBranch->name,
                'account_type' => 'asset',
                'is_group' => false,
                'is_system' => true,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $account = ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->where('branch_id', $lockedBranch->getKey())
                ->first();

            if (
                $account === null
                || $account->is_group
                || $account->account_type !== 'asset'
                || (int) $account->parent_id !== (int) $parent->getKey()
            ) {
                throw new DomainException('Akun kas untuk lokasi gagal diprovisikan dengan konfigurasi yang valid.');
            }

            return $account;
        }, 3);
    }
}
