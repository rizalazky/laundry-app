<?php

namespace App\Actions\Accounting;

use App\Models\BankAccount;
use App\Models\CashDepositRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ReviewCashDepositRequest
{
    public function post(int $requestId, string|int $verifiedAmount, int $targetBankId, string $referenceNumber, ?string $note = null): CashDepositRequest
    {
        $actor = $this->authorizeOwner();
        $referenceNumber = trim($referenceNumber);
        $note = $note !== null ? trim($note) : null;

        if ($referenceNumber === '' || mb_strlen($referenceNumber) > 100) {
            throw new DomainException('Nomor bukti setoran wajib diisi dan maksimal 100 karakter.');
        }

        if ($note !== null && mb_strlen($note) > 1000) {
            throw new DomainException('Catatan owner maksimal 1.000 karakter.');
        }

        return DB::transaction(function () use ($requestId, $verifiedAmount, $targetBankId, $referenceNumber, $note, $actor): CashDepositRequest {
            $request = CashDepositRequest::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->whereKey($requestId)
                ->lockForUpdate()
                ->first();

            if ($request === null || $request->status !== CashDepositRequest::STATUS_PENDING) {
                throw new DomainException('Pengajuan tidak ditemukan atau sudah diproses.');
            }

            $bank = BankAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->where('is_active', true)
                ->whereKey($targetBankId)
                ->first();

            if ($bank === null) {
                throw new DomainException('Rekening bank tujuan tidak ditemukan, nonaktif, atau bukan milik tenant ini.');
            }

            $branch = $request->branch()
                ->where('branches.tenant_id', $actor->tenant_id)
                ->where('branches.is_active', true)
                ->first();

            if ($branch === null) {
                throw new DomainException('Cabang pengajuan sudah tidak aktif atau tidak tersedia.');
            }

            $sourceType = $branch->is_workshop
                ? \App\Models\CashSettlement::SOURCE_WORKSHOP_CASH
                : \App\Models\CashSettlement::SOURCE_OUTLET_CASH;

            $settlement = app(RecordFinancialSettlement::class)->handle(
                tenantId: (int) $actor->tenant_id,
                branchId: (int) $branch->getKey(),
                sourceType: $sourceType,
                targetBankId: (int) $bank->getKey(),
                grossAmount: (string) $verifiedAmount,
                mdrAmount: '0.00',
                netAmount: (string) $verifiedAmount,
                settledAt: now(),
                referenceNumber: $referenceNumber,
                createdBy: (int) $actor->getKey(),
                idempotencyKey: 'cash-deposit-request-'.$request->getKey(),
            );

            $request->forceFill([
                'status' => CashDepositRequest::STATUS_POSTED,
                'verified_amount' => $settlement->gross_amount,
                'target_bank_id' => $bank->getKey(),
                'settlement_id' => $settlement->getKey(),
                'reference_number' => $referenceNumber,
                'reviewed_by' => $actor->getKey(),
                'reviewed_at' => now(),
                'review_note' => $note,
            ])->save();

            return $request->refresh()->load(['branch', 'requester', 'reviewer', 'targetBank', 'settlement']);
        });
    }

    public function reject(int $requestId, string $reason): CashDepositRequest
    {
        $actor = $this->authorizeOwner();
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw new DomainException('Alasan penolakan wajib diisi dan maksimal 1.000 karakter.');
        }

        return DB::transaction(function () use ($requestId, $reason, $actor): CashDepositRequest {
            $request = CashDepositRequest::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->whereKey($requestId)
                ->lockForUpdate()
                ->first();

            if ($request === null || $request->status !== CashDepositRequest::STATUS_PENDING) {
                throw new DomainException('Pengajuan tidak ditemukan atau sudah diproses.');
            }

            $request->forceFill([
                'status' => CashDepositRequest::STATUS_REJECTED,
                'reviewed_by' => $actor->getKey(),
                'reviewed_at' => now(),
                'review_note' => $reason,
            ])->save();

            return $request->refresh()->load(['branch', 'requester', 'reviewer']);
        });
    }

    private function authorizeOwner(): User
    {
        $actor = Auth::id() !== null ? User::query()->find(Auth::id()) : null;

        if ($actor === null || ! $actor->is_active || $actor->role !== 'tenant_owner'
            || $actor->tenant_id === null || ! $actor->hasPermissionTo('finance.manage')) {
            throw new DomainException('Hanya owner aktif dengan izin kelola keuangan yang dapat memproses setoran kas.');
        }

        $tenant = Tenant::query()->find($actor->tenant_id);

        if ($tenant === null) {
            throw new DomainException('Tenant tidak ditemukan.');
        }

        app(EntitlementService::class)->assertCanWrite($tenant);

        return $actor;
    }
}
