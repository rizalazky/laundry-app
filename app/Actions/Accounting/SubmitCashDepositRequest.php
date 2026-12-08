<?php

namespace App\Actions\Accounting;

use App\Models\Branch;
use App\Models\CashDepositRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;
use Brick\Math\Exception\RoundingNecessaryException;
use DomainException;
use Illuminate\Support\Facades\Auth;

class SubmitCashDepositRequest
{
    public function handle(int $tenantId, int $branchId, int $targetCoaId, string|int $amount, ?string $notes = null, ?string $referenceNumber = null): CashDepositRequest
    {
        $actor = Auth::id() !== null ? User::query()->find(Auth::id()) : null;

        if ($actor === null || ! $actor->is_active
            || (int) $actor->tenant_id !== $tenantId
            || ! in_array($actor->role, ['branch_manager', 'cashier'], true)
            || ! $actor->hasPermissionTo('cash_settlements.request')) {
            throw new DomainException('Akun ini tidak memiliki izin untuk mengajukan setoran kas.');
        }

        $tenant = Tenant::query()->find($tenantId);

        if ($tenant === null) {
            throw new DomainException('Tenant tidak ditemukan.');
        }

        app(EntitlementService::class)->assertCanWrite($tenant);

        $branch = Branch::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereKey($branchId)
            ->first();

        if ($branch === null || ! $actor->branches()->whereKey($branchId)->exists()) {
            throw new DomainException('Cabang tidak ditemukan, nonaktif, atau bukan cabang yang ditugaskan kepada Anda.');
        }

        $targetAccount = \App\Models\ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where('is_group', false)
            ->where('account_type', 'asset')
            ->whereNull('branch_id')
            ->whereKey($targetCoaId)
            ->where(function ($query) {
                $query->where('code', '1000')
                    ->orWhereHas('bankAccounts', fn ($bankQuery) => $bankQuery
                        ->where('tenant_id', Auth::user()?->tenant_id)
                        ->where('is_active', true));
            })
            ->first();

        if ($targetAccount === null) {
            throw new DomainException('Akun tujuan harus berupa Kas Besar Tenant atau COA rekening bank aktif milik tenant ini.');
        }

        $targetAccount = \App\Models\ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where('is_group', false)
            ->where('account_type', 'asset')
            ->whereNull('branch_id')
            ->whereKey($targetCoaId)
            ->where(function ($query) use ($tenantId) {
                $query->where('code', '1000')
                    ->orWhereHas('bankAccounts', fn ($bankQuery) => $bankQuery
                        ->where('tenant_id', $tenantId)
                        ->where('is_active', true));
            })
            ->first();

        if ($targetAccount === null) {
            throw new DomainException('Akun tujuan harus berupa Kas Besar Tenant atau COA rekening bank aktif milik tenant ini.');
        }

        try {
            $normalizedAmount = BigDecimal::of((string) $amount)->toScale(2);
        } catch (NumberFormatException|RoundingNecessaryException) {
            throw new DomainException('Nominal setoran harus berupa angka dengan maksimal 2 desimal.');
        }

        if (! $normalizedAmount->isGreaterThan(0)) {
            throw new DomainException('Nominal setoran harus lebih besar dari nol.');
        }

        $notes = $notes !== null ? trim($notes) : null;
        $referenceNumber = $referenceNumber !== null ? trim($referenceNumber) : null;

        if ($referenceNumber !== null && mb_strlen($referenceNumber) > 100) {
            throw new DomainException('Nomor referensi setoran maksimal 100 karakter.');
        }

        if ($notes !== null && mb_strlen($notes) > 2000) {
            throw new DomainException('Catatan setoran maksimal 2.000 karakter.');
        }

        return CashDepositRequest::query()->create([
            'tenant_id' => $tenantId,
            'branch_id' => $branchId,
            'requested_by' => $actor->getKey(),
            'target_coa_id' => $targetAccount->getKey(),
            'amount' => (string) $normalizedAmount,
            'notes' => $notes === '' ? null : $notes,
            'reference_number' => $referenceNumber === '' ? null : $referenceNumber,
            'status' => CashDepositRequest::STATUS_PENDING,
            'requested_at' => now(),
        ]);
    }
}
