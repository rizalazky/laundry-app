<?php

namespace App\Actions\Accounting;

use App\Models\Branch;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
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
    /**
     * Resolve an active tenant bank account and its linked COA posting account.
     *
     * @throws DomainException
     */
    public function bankAccount(int $tenantId, int $coaId): ChartOfAccount
    {
        $account = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereKey($coaId)
            ->whereNull('branch_id')
            ->where('account_type', 'asset')
            ->where('is_group', false)
            ->where('is_active', true)
            ->first();

        $parentIsBankGroup = $account !== null && ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereKey($account->parent_id)
            ->where('code', 'G120')
            ->where('is_group', true)
            ->exists();

        $bankAccountIsActive = $account !== null && BankAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('coa_id', $account->getKey())
            ->where('is_active', true)
            ->exists();

        if (! $parentIsBankGroup || ! $bankAccountIsActive) {
            throw new DomainException('Rekening bank tidak aktif, tidak terhubung ke COA grup Bank, atau bukan milik tenant ini.');
        }

        return $account;
    }

    /**
     * Resolve either the tenant cash account or a registered tenant bank COA.
     *
     * @throws DomainException
     */
    public function cashOrBank(int $tenantId, int $coaId): ChartOfAccount
    {
        try {
            return $this->bankAccount($tenantId, $coaId);
        } catch (DomainException $bankAccountException) {
            try {
                $cashAccount = $this->cash($tenantId, null);
            } catch (DomainException) {
                throw $bankAccountException;
            }

            if ((int) $cashAccount->getKey() === $coaId) {
                return $cashAccount;
            }

            throw $bankAccountException;
        }
    }

    /**
     * Resolve a tenant-level system posting account by business purpose.
     *
     * @throws DomainException
     */
    public function system(int $tenantId, string $purpose): ChartOfAccount
    {
        $definitions = [
            'bank_transfer_clearing' => ['1010', 'asset'],
            'qris_clearing' => ['1020', 'asset'],
            'edc_clearing' => ['1030', 'asset'],
            'trade_receivable' => ['1100', 'asset'],
            'laundry_service_revenue' => ['4000', 'revenue'],
            'sales_discount' => ['4050', 'revenue'],
            'payment_mdr_expense' => ['5500', 'expense'],
            'employee_loan_receivable' => ['1110', 'asset'],
            'inventory' => ['1200', 'asset'],
            'trade_payable' => ['2000', 'liability'],
            'salary_expense' => ['5100', 'expense'],
        ];

        $definition = $definitions[$purpose] ?? null;

        if ($definition === null) {
            throw new DomainException('Tujuan akun akuntansi tidak dikenal: '.$purpose);
        }

        [$code, $accountType] = $definition;

        $account = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereNull('branch_id')
            ->where('code', $code)
            ->where('account_type', $accountType)
            ->where('is_group', false)
            ->where('is_system', true)
            ->where('is_active', true)
            ->first();

        if ($account === null) {
            $message = match ($purpose) {
                'edc_clearing' => 'Kode akun 1030 sudah digunakan oleh akun lain. Perbaiki konflik kode akun EDC Clearing sebelum mencatat settlement.',
                'qris_clearing' => 'Kode akun 1020 sudah digunakan oleh akun lain. Perbaiki konflik kode akun QRIS / Payment Gateway sebelum mencatat settlement.',
                default => 'Akun sistem untuk tujuan '.$purpose.' tidak tersedia, nonaktif, atau tidak valid.',
            };

            throw new DomainException($message);
        }

        return $account;
    }

}
