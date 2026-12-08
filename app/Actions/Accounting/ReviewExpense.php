<?php

namespace App\Actions\Accounting;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\Journal;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ReviewExpense
{
    public function approve(int $expenseId): Expense
    {
        $actor = $this->authorizeOwner();

        return DB::transaction(function () use ($expenseId, $actor): Expense {
            $expense = Expense::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->whereKey($expenseId)
                ->lockForUpdate()
                ->first();

            if ($expense === null || $expense->status !== Expense::STATUS_PENDING) {
                throw new DomainException('Pengajuan pengeluaran tidak ditemukan atau sudah diproses.');
            }

            $branch = app(FinanceActionAuthorization::class)->authorizeBranch(
                (int) $actor->tenant_id,
                (int) $expense->location_id,
            );

            $expenseAccount = ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->where('is_active', true)
                ->where('account_type', 'expense')
                ->where('is_group', false)
                ->whereKey($expense->coa_id)
                ->first();

            if ($expenseAccount === null) {
                throw new DomainException('Akun biaya pengajuan sudah tidak aktif atau tidak valid.');
            }

            if ($expense->payment_source_type === Expense::SOURCE_CASH) {
                $sourceAccount = app(AccountingAccountResolver::class)
                    ->cash((int) $actor->tenant_id, (int) $branch->getKey());
            } elseif ($expense->payment_source_type === Expense::SOURCE_BANK) {
                $bank = BankAccount::withoutGlobalScope('tenant')
                    ->where('tenant_id', $actor->tenant_id)
                    ->where('is_active', true)
                    ->whereKey($expense->bank_account_id)
                    ->first();

                $sourceAccount = $bank ? ChartOfAccount::withoutGlobalScope('tenant')
                    ->where('tenant_id', $actor->tenant_id)
                    ->where('is_active', true)
                    ->where('account_type', 'asset')
                    ->where('is_group', false)
                    ->whereKey($bank->coa_id)
                    ->first() : null;

                if ($sourceAccount === null) {
                    throw new DomainException('Rekening sumber pengeluaran sudah tidak aktif atau tidak valid.');
                }
            } else {
                throw new DomainException('Sumber pembayaran pengeluaran tidak valid.');
            }

            $existingJournal = Journal::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->where('reference_type', 'expense')
                ->where('reference_id', $expense->getKey())
                ->exists();

            if ($existingJournal) {
                throw new DomainException('Jurnal pengeluaran sudah pernah dibuat. Periksa status transaksi sebelum melanjutkan.');
            }

            app(CreateJournal::class)->handle(
                tenantId: (int) $actor->tenant_id,
                branchId: (int) $branch->getKey(),
                journalDate: $expense->spent_at,
                referenceType: 'expense',
                referenceId: (int) $expense->getKey(),
                description: 'Pengeluaran: '.$expense->description,
                entries: [
                    ['account_code' => $expenseAccount->code, 'debit' => (string) $expense->amount, 'credit' => '0.00'],
                    ['account_code' => $sourceAccount->code, 'debit' => '0.00', 'credit' => (string) $expense->amount],
                ],
                createdBy: (int) $actor->getKey(),
            );

            $expense->forceFill([
                'status' => Expense::STATUS_APPROVED,
                'approved_by' => $actor->getKey(),
                'approved_at' => now(),
                'rejection_note' => null,
            ])->save();

            return $expense->refresh()->load(['branch', 'expenseAccount', 'creator', 'approver']);
        });
    }

    public function reject(int $expenseId, string $note): Expense
    {
        $actor = $this->authorizeOwner();
        $note = trim($note);

        if ($note === '' || mb_strlen($note) > 2000) {
            throw new DomainException('Alasan penolakan wajib diisi dan maksimal 2.000 karakter.');
        }

        return DB::transaction(function () use ($expenseId, $actor, $note): Expense {
            $expense = Expense::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->whereKey($expenseId)
                ->lockForUpdate()
                ->first();

            if ($expense === null || $expense->status !== Expense::STATUS_PENDING) {
                throw new DomainException('Pengajuan pengeluaran tidak ditemukan atau sudah diproses.');
            }

            $expense->forceFill([
                'status' => Expense::STATUS_REJECTED,
                'approved_by' => $actor->getKey(),
                'approved_at' => now(),
                'rejection_note' => $note,
            ])->save();

            return $expense->refresh()->load(['branch', 'expenseAccount', 'creator', 'approver']);
        });
    }

    private function authorizeOwner(): User
    {
        $actor = Auth::id() !== null ? User::query()->find(Auth::id()) : null;

        if ($actor === null || ! $actor->is_active || $actor->role !== 'tenant_owner'
            || $actor->tenant_id === null || ! $actor->hasPermissionTo('finance.manage')) {
            throw new DomainException('Hanya owner aktif dengan izin pengelolaan keuangan yang dapat memproses pengajuan pengeluaran.');
        }

        $tenant = Tenant::query()->find($actor->tenant_id);
        if ($tenant === null) {
            throw new DomainException('Tenant tidak ditemukan.');
        }

        app(EntitlementService::class)->assertCanWrite($tenant);

        return $actor;
    }
}
