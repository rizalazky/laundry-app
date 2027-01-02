<?php

namespace App\Actions\Orders;

use App\Actions\Accounting\PostOrderRevenue;
use App\Actions\Accounting\ReverseOrderRevenue;
use App\Actions\Commissions\AwardOrderCommissions;
use App\Actions\Loyalty\AwardOrderPoints;
use App\Enums\CodDepositStatus;
use App\Enums\CourierTaskStatus;
use App\Enums\CourierTaskType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\CourierTask;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\OrderStatusLog;
use App\Models\ProductionLog;
use App\Models\User;
use App\Services\ActivityLogger;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Support\Facades\DB;

class ChangeOrderStatus
{
    public function __construct(
        private OrderActionAuthorization $authorization,
        private ActivityLogger $activityLogger,
    ) {}

    /**
     * @throws DomainException
     */
    public function handle(Order $order, OrderStatus $to, User $user, ?string $note = null, ?int $workerId = null, ?string $machineCode = null): Order
    {
        $actor = User::query()->find($user->getKey());

        if ($actor === null) {
            throw new DomainException('Akun pengguna tidak ditemukan.');
        }

        $this->authorization->authorizeOrder(
            $actor,
            $order,
            ['tenant_owner', 'branch_manager', 'cashier', 'operator'],
            allowMappedWorkshopAccess: true,
        );

        if (! $to->canBeSetByRole($actor->role)) {
            throw new DomainException('Peran Anda tidak diizinkan mengubah status ke "'.$to->label().'".');
        }

        // Direct cancellation mirrors OrderPolicy::cancel: the owner, or a
        // branch manager granted orders.cancel. Approving a cancellation
        // request also lands here, with an approver who already passed the
        // same permission check in ManageOrderCancellationRequest.
        if ($to === OrderStatus::Cancelled
            && $actor->role !== 'tenant_owner'
            && ! $actor->hasPermissionTo('orders.cancel')) {
            throw new DomainException('Anda tidak memiliki izin untuk membatalkan order secara langsung. Ajukan pembatalan untuk persetujuan pemilik atau manajer.');
        }

        // Every cancellation path (direct or approved request) must record
        // who cancelled and why, so the reason is enforced here in the
        // service layer, not only in the UI form.
        $cancelReason = $to === OrderStatus::Cancelled ? trim((string) $note) : null;

        if ($to === OrderStatus::Cancelled
            && (mb_strlen($cancelReason) < 5 || mb_strlen($cancelReason) > 500)) {
            throw new DomainException('Alasan pembatalan wajib diisi antara 5 sampai 500 karakter.');
        }

        return DB::transaction(function () use ($order, $to, $actor, $note, $cancelReason, $workerId, $machineCode): Order {
            $locked = Order::query()->withoutGlobalScopes()
                ->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($workerId !== null) {
                $allowedWorkerBranchIds = $locked->workshop_id !== null
                    ? [$locked->workshop_id]
                    : [$locked->branch_id];

                $workerIsAssignedToOrderLocation = User::query()->whereKey($workerId)
                    ->where('tenant_id', $locked->tenant_id)->where('role', 'operator')->where('is_active', true)
                    ->whereHas('branches', fn ($query) => $query->whereIn('branches.id', $allowedWorkerBranchIds)
                        ->where('branches.tenant_id', $locked->tenant_id)->where('branches.is_active', true))
                    ->exists();

                if (! $workerIsAssignedToOrderLocation) {
                    throw new DomainException('Petugas produksi harus aktif dan ditugaskan ke outlet atau workshop yang menangani order ini.');
                }
            }

            $machineCode = $machineCode !== null ? trim($machineCode) : null;
            $machineCode = $machineCode === '' ? null : $machineCode;

            if ($machineCode !== null && mb_strlen($machineCode) > 50) {
                throw new DomainException('Kode mesin maksimal 50 karakter.');
            }

            if (! $locked->status->canMoveTo($to)) {
                throw new DomainException('Status tidak bisa diubah dari "'.$locked->status->label().'" ke "'.$to->label().'".');
            }

            $productionStage = $this->productionStageFor($to);

            if ($productionStage !== null || $to === OrderStatus::Ready) {
                $pickupTasks = CourierTask::query()->withoutGlobalScopes()
                    ->where('tenant_id', $locked->tenant_id)
                    ->where('order_id', $locked->getKey())
                    ->where('task_type', CourierTaskType::Pickup->value)
                    ->lockForUpdate()
                    ->get(['id', 'status']);

                if ($pickupTasks->contains(
                    fn (CourierTask $task): bool => $task->status !== CourierTaskStatus::Completed
                )) {
                    throw new DomainException('Tugas pickup harus diselesaikan sebelum order masuk ke proses produksi.');
                }
            }

            if ($to === OrderStatus::Completed) {
                $deliveryTasks = CourierTask::query()->withoutGlobalScopes()
                    ->where('tenant_id', $locked->tenant_id)
                    ->where('order_id', $locked->getKey())
                    ->where('task_type', CourierTaskType::Delivery->value)
                    ->lockForUpdate()
                    ->get(['id', 'status']);

                if ($deliveryTasks->contains(
                    fn (CourierTask $task): bool => $task->status !== CourierTaskStatus::Completed
                )) {
                    throw new DomainException('Tugas delivery harus diselesaikan sebelum order ditandai selesai.');
                }
            }

            if ($to === OrderStatus::Completed && $locked->payment_status !== PaymentStatus::Paid) {
                throw new DomainException('Order belum lunas. Selesaikan pembayaran sebelum menyerahkan cucian.');
            }

            if ($to === OrderStatus::Cancelled) {
                $pendingGatewayAttemptExists = OrderGatewayPaymentAttempt::query()
                    ->where('tenant_id', $locked->tenant_id)
                    ->where('order_id', $locked->getKey())
                    ->where(function ($query): void {
                        $query->whereIn('status', [
                            OrderGatewayPaymentAttempt::STATUS_CREATING,
                            OrderGatewayPaymentAttempt::STATUS_PENDING,
                        ])->orWhere(function ($legacyQuery): void {
                            // A failed create request may still have created a pending
                            // provider transaction, so it remains unsafe to cancel.
                            $legacyQuery->where('status', OrderGatewayPaymentAttempt::STATUS_FAILED)
                                ->where('failure_reason', 'QRIS transaction creation failed.');
                        });
                    })
                    ->exists();

                if ($pendingGatewayAttemptExists) {
                    throw new DomainException('Masih ada transaksi QRIS yang menunggu konfirmasi. Selesaikan atau tunggu rekonsiliasi payment gateway sebelum membatalkan order.');
                }
            }

            if ($to === OrderStatus::Cancelled && CourierTask::query()->withoutGlobalScopes()
                ->where('tenant_id', $locked->tenant_id)
                ->where('order_id', $locked->getKey())
                ->where('cod_deposit_status', CodDepositStatus::Pending->value)
                ->exists()) {
                throw new DomainException('Masih ada setoran COD kurir yang menunggu konfirmasi. Konfirmasi setoran terlebih dahulu sebelum membatalkan order.');
            }

            if ($to === OrderStatus::Cancelled && BigDecimal::of($locked->netPaidAmount())->isGreaterThan(0)) {
                throw new DomainException('Order sudah menerima pembayaran. Lakukan refund terlebih dahulu sebelum membatalkan.');
            }

            $from = $locked->status;
            $transitionedAt = now();

            ProductionLog::query()->where('tenant_id', $locked->tenant_id)
                ->where('order_id', $locked->getKey())->whereNull('order_item_id')->whereNull('finished_at')
                ->lockForUpdate()->update(['finished_at' => $transitionedAt, 'updated_at' => $transitionedAt]);

            if ($to === OrderStatus::Ready) {
                app(AwardOrderCommissions::class)->handle($locked, $transitionedAt);
            }

            $productionStage = $this->productionStageFor($to);

            if ($productionStage !== null) {
                ProductionLog::query()->create([
                    'tenant_id' => $locked->tenant_id, 'order_id' => $locked->getKey(),
                    'stage' => $productionStage, 'worker_id' => $workerId,
                    'machine_code' => $machineCode, 'started_at' => $transitionedAt,
                ]);
            }

            $locked->forceFill([
                'status' => $to,
                'cancelled_at' => $to === OrderStatus::Cancelled ? $transitionedAt : null,
                'cancelled_by' => $to === OrderStatus::Cancelled ? $actor->getKey() : null,
                'cancel_reason' => $cancelReason,
            ])->save();

            if ($to === OrderStatus::Cancelled) {
                app(PostOrderRevenue::class)->handle($locked);
                app(ReverseOrderRevenue::class)->handle(
                    order: $locked, cancelledAt: $transitionedAt, createdBy: (int) $actor->getKey(),
                );
                // Redeemed points/stock come back on cancellation too, not
                // only on full refund: a pay-later or Rp0-total order has
                // no payment to refund, so the refund path never runs.
                app(ReverseRefundedOrderEffects::class)->returnRedeemedPoints($locked, 'pembatalan');
                app(ReverseRefundedOrderEffects::class)->reverseCommissionsOnCancellation($locked);

                // A direct cancellation (owner / permitted manager) while
                // a request is still pending closes that request as
                // superseded, so it cannot be approved afterwards against
                // an already-cancelled order. When this cancellation is
                // itself the approval, ManageOrderCancellationRequest
                // overwrites the row to approved right after.
                OrderCancellationRequest::query()->withoutGlobalScopes()
                    ->where('tenant_id', $locked->tenant_id)
                    ->where('order_id', $locked->getKey())
                    ->where('status', OrderCancellationRequest::STATUS_PENDING)
                    ->lockForUpdate()
                    ->get()
                    ->each(fn (OrderCancellationRequest $pending) => $pending->forceFill([
                        'status' => OrderCancellationRequest::STATUS_SUPERSEDED,
                        'reviewed_by' => $actor->getKey(),
                        'reviewed_at' => $transitionedAt,
                        'review_reason' => 'Order dibatalkan langsung oleh '.$actor->name.'.',
                    ])->save());

                // Courier tasks still pending (assigned, including
                // scheduled ones) are cancelled together with the order on
                // every cancellation path, recording who cancelled the
                // order and why. Tasks already in progress or completed are
                // deliberately not changed here; UpdateCourierTaskStatus
                // stops the courier from starting/completing them.
                CourierTask::query()->withoutGlobalScopes()
                    ->where('tenant_id', $locked->tenant_id)
                    ->where('order_id', $locked->getKey())
                    ->where('status', CourierTaskStatus::Assigned->value)
                    ->lockForUpdate()
                    ->get()
                    ->each(function (CourierTask $task) use ($actor, $transitionedAt, $cancelReason, $locked): void {
                        $task->forceFill([
                            'status' => CourierTaskStatus::Cancelled,
                            'cancelled_at' => $transitionedAt,
                            'cancelled_by' => $actor->getKey(),
                            'cancel_reason' => 'Order dibatalkan: '.$cancelReason,
                        ])->save();

                        $this->activityLogger->recordForAuthorizedActor($actor, 'courier_task.cancelled', $task, [
                            'order_id' => $locked->getKey(),
                            'invoice_no' => $locked->invoice_no,
                            'courier_id' => $task->courier_id,
                            'automatic' => true,
                            'reason' => 'Order dibatalkan: '.$cancelReason,
                        ]);
                    });
            }

            if ($to === OrderStatus::Completed && $locked->payment_status === PaymentStatus::Paid) {
                app(AwardOrderPoints::class)->handle($locked);
            }

            OrderStatusLog::query()->create([
                'order_id' => $locked->getKey(), 'user_id' => $actor->getKey(),
                'worker_id' => $workerId, 'machine_code' => $machineCode,
                'from_status' => $from, 'to_status' => $to, 'note' => $cancelReason ?? $note,
            ]);

            $this->activityLogger->recordForAuthorizedActor($actor, 'order.status_changed', $locked, [
                'invoice_no' => $locked->invoice_no,
                'branch_id' => $locked->branch_id,
                'workshop_id' => $locked->workshop_id,
                'from_status' => $from->value,
                'to_status' => $to->value,
                'worker_id' => $workerId,
                'machine_code' => $machineCode,
                'note' => $cancelReason ?? $note,
            ]);

            // Reload without global scopes: $order->refresh() inherits
            // Filament's panel tenancy scope (branch_id = current branch),
            // which hides outlet orders in the workshop context and throws
            // ModelNotFoundException after the status was already saved,
            // rolling the whole transition back.
            $reloaded = Order::query()->withoutGlobalScopes()
                ->whereKey($order->getKey())
                ->firstOrFail();

            $order->setRawAttributes($reloaded->getAttributes(), true);
            $order->unsetRelations();

            return $order;
        });
    }

    private function productionStageFor(OrderStatus $status): ?string
    {
        return match ($status) {
            OrderStatus::Washing => 'washer',
            OrderStatus::Drying => 'dryer',
            OrderStatus::Ironing => 'ironing',
            OrderStatus::Packing => 'packing',
            default => null,
        };
    }
}
