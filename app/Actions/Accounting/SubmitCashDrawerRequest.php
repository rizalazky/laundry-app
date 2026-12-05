<?php

namespace App\Actions\Accounting;

use App\Models\Branch;
use App\Models\CashDrawerRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;
use Brick\Math\Exception\RoundingNecessaryException;
use DomainException;
use Illuminate\Support\Facades\Auth;

class SubmitCashDrawerRequest
{
    public function handle(int $tenantId, int $branchId, string|int $amount, string $purpose): CashDrawerRequest
    {
        $actor = Auth::id() !== null ? User::query()->find(Auth::id()) : null;

        if ($actor === null || ! $actor->is_active
            || (int) $actor->tenant_id !== $tenantId
            || ! in_array($actor->role, ['branch_manager', 'cashier'], true)
            || ! $actor->hasPermissionTo('cash_drawer_requests.create')) {
            throw new DomainException('Akun ini tidak memiliki izin untuk mengajukan permintaan kas laci.');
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

        try {
            $normalizedAmount = BigDecimal::of((string) $amount)->toScale(2);
        } catch (NumberFormatException|RoundingNecessaryException) {
            throw new DomainException('Nominal harus berupa angka dengan maksimal 2 desimal.');
        }

        if (! $normalizedAmount->isGreaterThan(0)) {
            throw new DomainException('Nominal permintaan harus lebih besar dari nol.');
        }

        $purpose = trim($purpose);

        if ($purpose === '' || mb_strlen($purpose) > 2000) {
            throw new DomainException('Alasan permintaan wajib diisi dan maksimal 2.000 karakter.');
        }

        return CashDrawerRequest::query()->create([
            'tenant_id' => $tenantId,
            'branch_id' => $branchId,
            'requested_by' => $actor->getKey(),
            'amount' => (string) $normalizedAmount,
            'purpose' => $purpose,
            'status' => CashDrawerRequest::STATUS_PENDING,
            'requested_at' => now(),
        ]);
    }
}
