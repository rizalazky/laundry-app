<?php

namespace App\Actions\Orders;

use App\Models\TransferPaymentSubmission;
use App\Models\User;
use App\Services\ActivityLogger;
use DomainException;
use Illuminate\Support\Facades\DB;

class RejectTransferPayment
{
    public function __construct(private ActivityLogger $activityLogger) {}

    public function handle(TransferPaymentSubmission $submission, User $user, string $reason): TransferPaymentSubmission
    {
        if (! $user->is_active || $user->role !== 'tenant_owner' || $user->tenant_id === null) {
            throw new DomainException('Hanya owner tenant yang dapat menolak pengajuan transfer.');
        }

        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw new DomainException('Alasan penolakan wajib diisi (maksimal 2.000 karakter).');
        }

        return DB::transaction(function () use ($submission, $user, $reason): TransferPaymentSubmission {
            $locked = TransferPaymentSubmission::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $user->tenant_id)
                ->whereKey($submission->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== TransferPaymentSubmission::STATUS_PENDING) {
                throw new DomainException('Hanya pengajuan transfer yang masih menunggu yang dapat ditolak.');
            }

            $locked->forceFill([
                'status' => TransferPaymentSubmission::STATUS_REJECTED,
                'rejected_by' => $user->getKey(),
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ])->save();

            $this->activityLogger->recordForAuthorizedActor($user, 'payment.transfer_rejected', $locked, [
                'order_id' => $locked->order_id,
                'amount' => $locked->amount,
                'reason' => $reason,
            ]);

            return $locked;
        });
    }
}
