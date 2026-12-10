<?php

namespace App\Actions\Orders;

use App\Enums\PaymentMethod;
use App\Models\BankAccount;
use App\Models\Payment;
use App\Models\TenantPaymentMethod;
use App\Models\TransferPaymentSubmission;
use App\Models\User;
use App\Services\ActivityLogger;
use DomainException;
use Illuminate\Support\Facades\DB;

class VerifyTransferPayment
{
    public function __construct(private ActivityLogger $activityLogger) {}

    public function handle(TransferPaymentSubmission $submission, User $user, bool $automatic = false): Payment
    {
        $allowedRoles = $automatic
            ? ['tenant_owner', 'branch_manager', 'cashier']
            : ['tenant_owner'];

        if (! $user->is_active || ! in_array($user->role, $allowedRoles, true) || $user->tenant_id === null) {
            throw new DomainException($automatic
                ? 'Pengguna tidak dapat memproses transfer ini.'
                : 'Hanya owner tenant yang dapat memverifikasi transfer.');
        }

        return DB::transaction(function () use ($submission, $user, $automatic): Payment {
            $locked = TransferPaymentSubmission::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $user->tenant_id)
                ->whereKey($submission->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === TransferPaymentSubmission::STATUS_VERIFIED && $locked->payment_id !== null) {
                return Payment::query()->withoutGlobalScope('tenant')
                    ->where('tenant_id', $user->tenant_id)
                    ->findOrFail($locked->payment_id);
            }

            if ($locked->status !== TransferPaymentSubmission::STATUS_PENDING) {
                throw new DomainException('Pengajuan transfer ini sudah tidak menunggu verifikasi.');
            }

            $method = TenantPaymentMethod::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $user->tenant_id)
                ->whereKey($locked->payment_method_id)
                ->where('category', PaymentMethod::Transfer->value)
                ->where('processing_type', 'manual')
                ->first();

            if ($method === null) {
                throw new DomainException('Metode Transfer Bank tenant tidak tersedia atau sudah dinonaktifkan.');
            }

            $bankAccount = BankAccount::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $user->tenant_id)
                ->whereKey($locked->bank_account_id)
                ->first();

            if ($bankAccount === null) {
                throw new DomainException('Rekening tujuan sudah tidak aktif. Aktifkan kembali atau tolak pengajuan ini.');
            }

            // Remove this submission from the pending reservation before the payment action
            // recalculates the available order balance. The enclosing transaction keeps this atomic.
            $locked->forceFill(['status' => TransferPaymentSubmission::STATUS_VERIFYING])->save();

            $payment = app(RecordPayment::class)->handle(
                order: $locked->order()->withoutGlobalScope('tenant')->firstOrFail(),
                amount: $locked->amount,
                method: $method,
                user: $user,
                paidAt: now(),
                reference: $locked->reference,
                notes: $locked->notes,
                idempotencyKey: 'transfer-submission-'.$locked->getKey(),
                // The submission already passed the tenant's partial-payment policy when it was created.
                // Do not invalidate it if that setting changes while the owner is reviewing it.
                partOfFullSettlement: true,
                bankAccountId: (int) $bankAccount->getKey(),
                bankCoaId: (int) $locked->bank_coa_id,
                bankDetailsSnapshot: $locked->bank_details_snapshot,
                allowInactiveMethod: true,
                allowInactiveBankAccount: true,
            );

            $locked->forceFill([
                'status' => TransferPaymentSubmission::STATUS_VERIFIED,
                'payment_id' => $payment->getKey(),
                'verified_by' => $automatic ? null : $user->getKey(),
                'verified_at' => now(),
            ])->save();

            $this->activityLogger->recordForAuthorizedActor($user, $automatic ? 'payment.transfer_auto_approved' : 'payment.transfer_verified', $locked, [
                'order_id' => $locked->order_id,
                'payment_id' => $payment->getKey(),
                'amount' => $payment->amount,
                'bank_account_id' => $bankAccount->getKey(),
            ]);

            return $payment;
        });
    }
}
