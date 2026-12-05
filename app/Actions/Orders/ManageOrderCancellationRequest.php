<?php

namespace App\Actions\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Support\Facades\DB;

class ManageOrderCancellationRequest
{
    public function __construct(
        private OrderActionAuthorization $authorization,
        private ActivityLogger $activityLogger,
    ) {}

    public function request(Order $order, string $reason, User $user): OrderCancellationRequest
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw new DomainException('Alasan pengajuan wajib diisi antara 5 sampai 500 karakter.');
        }

        $authorizedOrder = $this->authorization->authorizeOrder(
            $user,
            $order,
            ['tenant_owner', 'branch_manager', 'cashier'],
        );
        $actor = User::query()->findOrFail($user->getKey());

        if (! $actor->hasPermissionTo('orders.cancel.request')) {
            throw new DomainException('Anda tidak memiliki izin untuk mengajukan pembatalan order.');
        }

        return DB::transaction(function () use ($authorizedOrder, $actor, $reason): OrderCancellationRequest {
            $lockedOrder = Order::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->whereKey($authorizedOrder->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertCancellable($lockedOrder);

            $pendingExists = OrderCancellationRequest::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->where('order_id', $lockedOrder->getKey())
                ->where('status', OrderCancellationRequest::STATUS_PENDING)
                ->exists();

            if ($pendingExists) {
                throw new DomainException('Sudah ada pengajuan pembatalan yang menunggu persetujuan.');
            }

            $request = OrderCancellationRequest::query()->create([
                'tenant_id' => $actor->tenant_id,
                'order_id' => $lockedOrder->getKey(),
                'branch_id' => $lockedOrder->branch_id,
                'requested_by' => $actor->getKey(),
                'status' => OrderCancellationRequest::STATUS_PENDING,
                'reason' => $reason,
                'requested_at' => now(),
            ]);

            $this->activityLogger->recordForAuthorizedActor($actor, 'order.cancellation_requested', $request, [
                'order_id' => $lockedOrder->getKey(),
                'invoice_no' => $lockedOrder->invoice_no,
                'reason' => $reason,
            ]);

            return $request;
        });
    }

    public function approve(OrderCancellationRequest $cancellationRequest, User $user): OrderCancellationRequest
    {
        return DB::transaction(function () use ($cancellationRequest, $user): OrderCancellationRequest {
            [$request, $order, $actor] = $this->lockForReview($cancellationRequest, $user);

            if ($request->requested_by === $actor->getKey()) {
                throw new DomainException('Pengaju tidak boleh menyetujui pengajuan pembatalannya sendiri.');
            }

            $this->assertCancellable($order);

            app(ChangeOrderStatus::class)->handle(
                order: $order,
                to: OrderStatus::Cancelled,
                user: $actor,
                note: 'Disetujui: '.$request->reason,
            );

            $request->forceFill([
                'status' => OrderCancellationRequest::STATUS_APPROVED,
                'reviewed_by' => $actor->getKey(),
                'reviewed_at' => now(),
                'review_reason' => null,
            ])->save();

            $this->activityLogger->recordForAuthorizedActor($actor, 'order.cancellation_approved', $request, [
                'order_id' => $order->getKey(),
                'invoice_no' => $order->invoice_no,
                'requested_by' => $request->requested_by,
            ]);

            return $request->refresh();
        });
    }

    public function reject(OrderCancellationRequest $cancellationRequest, string $reason, User $user): OrderCancellationRequest
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw new DomainException('Alasan penolakan wajib diisi antara 5 sampai 500 karakter.');
        }

        return DB::transaction(function () use ($cancellationRequest, $reason, $user): OrderCancellationRequest {
            [$request, $order, $actor] = $this->lockForReview($cancellationRequest, $user);

            if ($request->requested_by === $actor->getKey()) {
                throw new DomainException('Pengaju tidak boleh menolak pengajuannya sendiri.');
            }

            $request->forceFill([
                'status' => OrderCancellationRequest::STATUS_REJECTED,
                'reviewed_by' => $actor->getKey(),
                'reviewed_at' => now(),
                'review_reason' => $reason,
            ])->save();

            $this->activityLogger->recordForAuthorizedActor($actor, 'order.cancellation_rejected', $request, [
                'order_id' => $order->getKey(),
                'invoice_no' => $order->invoice_no,
                'requested_by' => $request->requested_by,
                'reason' => $reason,
            ]);

            return $request->refresh();
        });
    }

    /**
     * @return array{OrderCancellationRequest, Order, User}
     */
    private function lockForReview(OrderCancellationRequest $cancellationRequest, User $user): array
    {
        $actor = User::query()->find($user->getKey());

        if ($actor === null || ! $actor->is_active || ! in_array($actor->role, ['tenant_owner', 'branch_manager'], true)
            || ! $actor->hasPermissionTo('orders.cancel')) {
            throw new DomainException('Anda tidak memiliki izin untuk meninjau pengajuan pembatalan.');
        }

        $request = OrderCancellationRequest::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $actor->tenant_id)
            ->whereKey($cancellationRequest->getKey())
            ->lockForUpdate()
            ->first();

        if ($request === null) {
            throw new DomainException('Pengajuan pembatalan tidak ditemukan.');
        }

        $order = Order::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $actor->tenant_id)
            ->whereKey($request->order_id)
            ->lockForUpdate()
            ->first();

        if ($order === null) {
            throw new DomainException('Order tidak ditemukan.');
        }

        $this->authorization->authorizeOrder(
            $actor,
            $order,
            ['tenant_owner', 'branch_manager'],
        );

        if ($request->status !== OrderCancellationRequest::STATUS_PENDING) {
            throw new DomainException('Pengajuan ini sudah pernah ditinjau.');
        }

        return [$request, $order, $actor];
    }

    private function assertCancellable(Order $order): void
    {
        if ($order->status->isFinal()) {
            throw new DomainException('Order yang sudah selesai atau dibatalkan tidak dapat dibatalkan.');
        }

        if (BigDecimal::of($order->paid_amount)->isGreaterThan(0)) {
            throw new DomainException('Order sudah menerima pembayaran. Proses refund terlebih dahulu sebelum pembatalan.');
        }
    }
}
