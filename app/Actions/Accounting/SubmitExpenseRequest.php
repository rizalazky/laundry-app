<?php

namespace App\Actions\Accounting;

use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\User;
use App\Models\Tenant;
use App\Services\EntitlementService;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;
use Brick\Math\Exception\RoundingNecessaryException;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class SubmitExpenseRequest
{
    public function handle(
        int $tenantId,
        int $branchId,
        int $expenseAccountId,
        string|int $amount,
        string $description,
        CarbonInterface $spentAt,
    ): Expense {
        $actor = Auth::user();

        if (! $actor instanceof User || ! $actor->is_active
            || (int) $actor->tenant_id !== $tenantId
            || ! in_array($actor->role, ['cashier', 'branch_manager'], true)) {
            throw new DomainException('Hanya kasir atau kepala cabang aktif yang dapat mengajukan pengeluaran.');
        }

        if (! $actor->hasPermissionTo('expenses.create')) {
            throw new DomainException('Anda tidak memiliki izin untuk mengajukan pengeluaran.');
        }

        $tenant = Tenant::query()->find($tenantId);
        if ($tenant === null) {
            throw new DomainException('Tenant pengeluaran tidak ditemukan.');
        }
        app(EntitlementService::class)->assertCanWrite($tenant);

        try {
            $value = BigDecimal::of((string) $amount)->toScale(2);
        } catch (NumberFormatException|RoundingNecessaryException) {
            throw new DomainException('Nominal pengeluaran harus berupa angka dengan maksimal 2 desimal.');
        }

        if ($value->isLessThanOrEqualTo(0)) {
            throw new DomainException('Nominal pengeluaran harus lebih besar dari nol.');
        }

        $description = trim($description);
        if ($description === '' || mb_strlen($description) > 2000) {
            throw new DomainException('Keterangan pengeluaran wajib diisi dan maksimal 2.000 karakter.');
        }

        return DB::transaction(function () use ($actor, $tenantId, $branchId, $expenseAccountId, $value, $description, $spentAt): Expense {
            $branch = Branch::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->whereKey($branchId)
                ->first();

            if ($branch === null || ! $actor->branches()->whereKey($branchId)->exists()) {
                throw new DomainException('Anda tidak memiliki akses ke cabang ini.');
            }

            $account = ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->where('account_type', 'expense')
                ->where('is_group', false)
                ->whereKey($expenseAccountId)
                ->first();

            if ($account === null) {
                throw new DomainException('Kategori biaya tidak valid atau bukan akun beban aktif milik tenant ini.');
            }

            return Expense::query()->create([
                'tenant_id' => $tenantId,
                'location_type' => $branch->is_workshop ? 'workshop' : 'outlet',
                'location_id' => $branch->getKey(),
                'coa_id' => $account->getKey(),
                'payment_source_type' => Expense::SOURCE_CASH,
                'bank_account_id' => null,
                'amount' => (string) $value,
                'status' => Expense::STATUS_PENDING,
                'description' => $description,
                'spent_at' => $spentAt,
                'created_by' => $actor->getKey(),
            ]);
        });
    }
}
