<?php

namespace App\\Actions\\Accounting;

use App\\Models\\CashDrawerRequest;
use App\\Models\\ChartOfAccount;
use App\\Models\\Tenant;
use App\\Models\\User;
use App\\Services\\EntitlementService;
use DomainException;
use Illuminate\\Support\\Facades\\Auth;
use Illuminate\\Support\\Facades\\DB;

class ReviewCashDrawerRequest
{
    public function approve(int $requestId, ?string $note = null): CashDrawerRequest
    {
        return $this->review($requestId, CashDrawerRequest::STATUS_APPROVED, $note);
    }

    public function reject(int $requestId, string $note): CashDrawerRequest
    {
        $note = trim($note);

        if ($note === '') {
            throw new DomainException('Alasan penolakan wajib diisi.');
        }

        return $this->review($requestId, CashDrawerRequest::STATUS_REJECTED, $note);
    }

    private function review(int $requestId, string $status, ?string $note): CashDrawerRequest
    {
        $actor = $this->authorizeOwner();

        return DB::transaction(function () use ($requestId, $status, $note, $actor): CashDrawerRequest {
            $request = CashDrawerRequest::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->whereKey($requestId)
                ->lockForUpdate()
                ->first();

            if ($request === null || $request->status !== CashDrawerRequest::STATUS_PENDING) {
                throw new DomainException('Permintaan tidak ditemukan atau sudah diproses.');
            }

            $request->forceFill([
                'status' => $status,
                'approved_by' => $actor->getKey(),
                'approved_at' => now(),
                'review_note' => $note !== null ? trim($note) : null,
            ])->save();

            return $request->refresh()->load(['branch', 'requester', 'approver']);
        });
    }

    public function fulfill(int $requestId, int $sourceCoaId, string $referenceNumber): CashDrawerRequest
    {
        $actor = $this->authorizeOwner();
        $referenceNumber = trim($referenceNumber);

        if ($referenceNumber === '' || mb_strlen($referenceNumber) > 100) {
            throw new DomainException('Nomor referensi bukti penyerahan wajib diisi dan maksimal 100 karakter.');
        }

        return DB::transaction(function () use ($requestId, $sourceCoaId, $referenceNumber, $actor): CashDrawerRequest {
            $request = CashDrawerRequest::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->whereKey($requestId)
                ->lockForUpdate()
                ->first();

            if ($request === null || $request->status !== CashDrawerRequest::STATUS_APPROVED) {
                throw new DomainException('Hanya permintaan yang telah disetujui yang dapat direalisasikan.');
            }

            $branch = $request->branch()
                ->where('branches.tenant_id', $actor->tenant_id)
                ->where('branches.is_active', true)
                ->first();

            if ($branch === null) {
                throw new DomainException('Cabang permintaan sudah tidak aktif atau tidak tersedia.');
            }

            // Match the eligible destination accounts used by cash deposit requests:
            // tenant-level Cash Besar (COA 1000) or an active bank-linked asset COA.
            $sourceAccount = ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->where('is_active', true)
                ->where('is_group', false)
                ->where('account_type', 'asset')
                ->whereNull('branch_id')
                ->whereKey($sourceCoaId)
                ->where(function ($query) use ($actor) {
                    $query->where('code', '1000')
                        ->orWhereHas('bankAccounts', fn ($bankQuery) => $bankQuery
                            ->where('tenant_id', $actor->tenant_id)
                            ->where('is_active', true));
                })
                ->first();

            $drawerCoa = app(AccountingAccountResolver::class)
                ->cash((int) $actor->tenant_id, (int) $branch->getKey());

            if ($sourceAccount === null || $sourceAccount->getKey() === $drawerCoa->getKey()) {
                throw new DomainException('Akun sumber harus berupa Kas Besar Tenant atau COA rekening bank aktif milik tenant ini, dan berbeda dari akun kas laci cabang.');
            }

            app(CreateJournal::class)->handle(
                tenantId: (int) $actor->tenant_id,
                branchId: (int) $request->branch_id,
                journalDate: now(),
                referenceType: 'cash_drawer_request',
                referenceId: (int) $request->getKey(),
                description: 'Realisasi permintaan kas laci '.$branch->name,
                entries: [
                    ['account_code' => $drawerCoa->code, 'debit' => (string) $request->amount, 'credit' => '0.00'],
                    ['account_code' => $sourceAccount->code, 'debit' => '0.00', 'credit' => (string) $request->amount],
                ],
                createdBy: (int) $actor->getKey(),
            );

            $request->forceFill([
                'status' => CashDrawerRequest::STATUS_FULFILLED,
                'source_coa_id' => $sourceAccount->getKey(),
                'source_bank_id' => null,
                'reference_number' => $referenceNumber,
                'fulfilled_by' => $actor->getKey(),
                'fulfilled_at' => now(),
            ])->save();

            return $request->refresh()->load(['branch', 'requester', 'approver', 'fulfiller', 'sourceAccount', 'sourceBank']);
        });
    }

    private function authorizeOwner(): User
    {
        $actor = Auth::id() !== null ? User::query()->find(Auth::id()) : null;

        if ($actor === null || ! $actor->is_active || $actor->role !== 'tenant_owner'
            || $actor->tenant_id === null || ! $actor->hasPermissionTo('finance.manage')) {
            throw new DomainException('Hanya owner aktif dengan izin keuangan yang dapat memproses permintaan kas laci.');
        }

        $tenant = Tenant::query()->find($actor->tenant_id);

        if ($tenant === null) {
            throw new DomainException('Tenant tidak ditemukan.');
        }

        app(EntitlementService::class)->assertCanWrite($tenant);

        return $actor;
    }
}
