<?php

namespace App\Actions\Orders;

use App\Actions\Accounting\RecordExpense;
use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\User;
use App\Services\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;
use Brick\Math\Exception\RoundingNecessaryException;
use DomainException;
use Illuminate\Support\Facades\DB;

class ManageOrderAdjustment
{
    public function __construct(
        private OrderActionAuthorization $authorization,
    ) {}

    public function request(
        Order $order,
        string $type,
        string|int|float $amount,
        string $reason,
        User $user,
        ?string $notes = null,
    ): OrderAdjustment {
        if (! in_array($type, [OrderAdjustment::TYPE_REFUND, OrderAdjustment::TYPE_COMPENSATION], true)) {
            throw new DomainException('Jenis pengajuan tidak valid.');
        }

        $authorizedOrder = $this->authorization->authorizeOrder(
            $user,
            $order,
            ['tenant_owner', 'branch_manager', 'cashier'],
        );
        $amount = $this->money($amount);
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw new DomainException('Alasan wajib diisi dan maksimal 2.000 karakter.');
        }

        $actor = User::query()->findOrFail($user->getKey());

        return DB::transaction(function () use ($authorizedOrder, $type, $amount, $reason, $actor, $notes): OrderAdjustment {
            $locked = Order::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $authorizedOrder->tenant_id)
                ->whereKey($authorizedOrder->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status->value === 'cancelled') {
                throw new DomainException('Order yang dibatalkan tidak dapat diajukan refund atau kompensasi.');
            }

            if ($type === OrderAdjustment::TYPE_REFUND) {
                $this->assertRefundCapacity($locked, $amount);
            }

            $canApproveImmediately = $actor->hasPermissionTo('finance.manage');

            $adjustment = OrderAdjustment::query()->create([
                'tenant_id' => $locked->tenant_id,
                'branch_id' => $locked->branch_id,
                'order_id' => $locked->getKey(),
                'type' => $type,
                'status' => $canApproveImmediately ? OrderAdjustment::STATUS_APPROVED : OrderAdjustment::STATUS_PENDING,
                'requested_amount' => (string) $amount,
                'approved_amount' => $canApproveImmediately ? (string) $amount : null,
                'reason' => $reason,
                'notes' => $notes,
                'requested_by' => $actor->getKey(),
                'requested_at' => now(),
                'approved_by' => $canApproveImmediately ? $actor->getKey() : null,
                'approved_at' => $canApproveImmediately ? now() : null,
            ]);

            app(ActivityLogger::class)->recordForAuthorizedActor($actor, 'order_adjustment.requested', $adjustment, [
                'order_id' => $locked->getKey(),
                'type' => $type,
                'requested_amount' => $adjustment->requested_amount,
                'auto_approved' => $canApproveImmediately,
            ]);

            if ($canApproveImmediately) {
                app(ActivityLogger::class)->recordForAuthorizedActor($actor, 'order_adjustment.approved', $adjustment, [
                    'approved_amount' => $adjustment->approved_amount,
                    'approved_on_request' => true,
                ]);
            }

            return $adjustment;
        });
    }

    public function approve(OrderAdjustment $adjustment, string|int|float $amount, User $user): OrderAdjustment
    {
        $amount = $this->money($amount);

        return DB::transaction(function () use ($adjustment, $amount, $user): OrderAdjustment {
            [$locked, $order] = $this->lockAuthorizedAdjustment($adjustment, $user);

            if ($locked->status !== OrderAdjustment::STATUS_PENDING) {
                throw new DomainException('Hanya pengajuan pending yang dapat disetujui.');
            }

            if ($locked->type === OrderAdjustment::TYPE_REFUND) {
                $this->assertRefundCapacity($order, $amount, $locked->getKey());
            }

            $locked->forceFill([
                'status' => OrderAdjustment::STATUS_APPROVED,
                'approved_amount' => (string) $amount,
                'approved_by' => $user->getKey(),
                'approved_at' => now(),
            ])->save();

            app(ActivityLogger::class)->recordForAuthorizedActor($user, 'order_adjustment.approved', $locked, [
                'approved_amount' => $locked->approved_amount,
            ]);

            return $locked->refresh();
        });
    }

    public function reject(OrderAdjustment $adjustment, string $reason, User $user): OrderAdjustment
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw new DomainException('Alasan penolakan wajib diisi dan maksimal 2.000 karakter.');
        }

        $locked = DB::transaction(function () use ($adjustment, $reason, $user): OrderAdjustment {
            [$locked] = $this->lockAuthorizedAdjustment($adjustment, $user);

            if ($locked->status !== OrderAdjustment::STATUS_PENDING) {
                throw new DomainException('Hanya pengajuan pending yang dapat ditolak.');
            }

            $locked->forceFill([
                'status' => OrderAdjustment::STATUS_REJECTED,
                'approved_by' => $user->getKey(),
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ])->save();

            app(ActivityLogger::class)->recordForAuthorizedActor($user, 'order_adjustment.rejected', $locked, [
                'rejection_reason' => $reason,
            ]);

            return $locked;
        });

        return $locked;
    }

    public function markPaid(
        OrderAdjustment $adjustment,
        User $user,
        ?PaymentMethod $method = null,
        ?string $reference = null,
        ?int $expenseAccountId = null,
        string $paymentSourceType = 'cash',
        ?int $bankAccountId = null,
    ): OrderAdjustment {
        return DB::transaction(function () use (
            $adjustment, $user, $method, $reference, $expenseAccountId, $paymentSourceType, $bankAccountId,
        ): OrderAdjustment {
            [$locked, $order, $actor] = $this->lockAuthorizedAdjustment($adjustment, $user, allowExpiredRefundPayout: true);

            if (! in_array($actor->role, ['tenant_owner', 'branch_manager'], true)) {
                throw new DomainException('Hanya owner atau manajer cabang yang dapat merealisasikan pembayaran refund atau kompensasi.');
            }

            if ($locked->status !== OrderAdjustment::STATUS_APPROVED || $locked->approved_amount === null) {
                throw new DomainException('Hanya pengajuan yang sudah disetujui yang dapat dibayar.');
            }

            if ($locked->type === OrderAdjustment::TYPE_REFUND) {
                $payment = app(RecordPayment::class)->handle(
                    order: $order,
                    amount: $locked->approved_amount,
                    method: $method ?? PaymentMethod::Cash,
                    user: $actor,
                    type: PaymentType::Refund,
                    reference: $reference,
                    notes: 'Refund order '.$order->invoice_no.' — '.$locked->reason,
                    idempotencyKey: 'order-adjustment-'.$locked->getKey(),
                );
                $locked->payment_id = $payment->getKey();

                // A realized refund that returns all customer money reverses
                // the order's side effects (unpaid commission unless the
                // tenant disabled reversal, and loyalty points; voucher
                // quota is not restored) in the same transaction (UAT-093).
                app(ReverseRefundedOrderEffects::class)->handle($order);
            } else {
                if ($expenseAccountId === null) {
                    throw new DomainException('Pilih akun beban untuk pencatatan kompensasi.');
                }

                $expense = app(RecordExpense::class)->handle(
                    tenantId: (int) $locked->tenant_id,
                    branchId: (int) $locked->branch_id,
                    expenseAccountId: $expenseAccountId,
                    paymentSourceType: $paymentSourceType,
                    bankAccountId: $bankAccountId,
                    amount: $locked->approved_amount,
                    description: 'Kompensasi order '.$order->invoice_no.' — '.$locked->reason,
                    spentAt: now(),
                    createdBy: (int) $actor->getKey(),
                );
                $locked->expense_id = $expense->getKey();
            }

            $locked->forceFill([
                'status' => OrderAdjustment::STATUS_PAID,
                'paid_by' => $actor->getKey(),
                'paid_at' => now(),
            ])->save();

            app(ActivityLogger::class)->recordForAuthorizedActor($actor, 'order_adjustment.paid', $locked, [
                'approved_amount' => $locked->approved_amount,
                'payment_id' => $locked->payment_id,
                'expense_id' => $locked->expense_id,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Re-fetch the adjustment within the actor's persisted tenant before mutating it.
     *
     * @return array{OrderAdjustment, Order, User}
     */
    private function lockAuthorizedAdjustment(
        OrderAdjustment $adjustment,
        User $user,
        bool $allowExpiredRefundPayout = false,
    ): array {
        $actor = User::query()->find($user->getKey());

        if ($actor === null || ! $actor->is_active || $actor->tenant_id === null) {
            throw new DomainException('Anda tidak memiliki izin untuk melakukan tindakan ini.');
        }

        $locked = OrderAdjustment::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $actor->tenant_id)
            ->whereKey($adjustment->getKey())
            ->lockForUpdate()
            ->first();

        if ($locked === null) {
            throw new DomainException('Pengajuan tidak ditemukan.');
        }

        $order = Order::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $actor->tenant_id)
            ->whereKey($locked->order_id)
            ->lockForUpdate()
            ->first();

        if ($order === null) {
            throw new DomainException('Order pengajuan tidak ditemukan.');
        }

        $authorizedOrder = $this->authorization->authorizeOrder(
            $actor,
            $order,
            ['tenant_owner', 'branch_manager', 'cashier'],
            requireActiveBusiness: ! ($allowExpiredRefundPayout && $locked->type === OrderAdjustment::TYPE_REFUND),
        );

        if (! $actor->hasPermissionTo('finance.manage')) {
            throw new DomainException('Anda tidak memiliki izin untuk mengelola penyesuaian order.');
        }

        return [$locked, $authorizedOrder, $actor];
    }

    private function assertRefundCapacity(Order $order, BigDecimal $amount, ?int $exceptAdjustmentId = null): void
    {
        $reserved = $order->adjustments()
            ->where('type', OrderAdjustment::TYPE_REFUND)
            ->whereIn('status', [OrderAdjustment::STATUS_PENDING, OrderAdjustment::STATUS_APPROVED])
            ->when($exceptAdjustmentId !== null, fn ($query) => $query->where('id', '!=', $exceptAdjustmentId))
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'approved' THEN approved_amount ELSE requested_amount END), 0) as reserved")
            ->value('reserved');

        // Aggregate values may be returned as strings or BigDecimal instances depending
        // on the database driver. Keep the entire calculation in decimal arithmetic.
        $reservedAmount = BigDecimal::of((string) ($reserved ?? '0'))->toScale(2);
        // paid_amount is gross; refunds already paid out reduce capacity too.
        $capacity = BigDecimal::of($order->netPaidAmount())
            ->minus($reservedAmount)
            ->toScale(2);

        if ($amount->isGreaterThan($capacity)) {
            throw new DomainException('Nominal refund melebihi sisa dana yang dapat dikembalikan (Rp '.$capacity.').');
        }
    }

    private function money(string|int|float $amount): BigDecimal
    {
        try {
            $value = BigDecimal::of((string) $amount)->toScale(2);
        } catch (NumberFormatException|RoundingNecessaryException) {
            throw new DomainException('Nominal tidak valid. Gunakan angka dengan maksimal 2 desimal.');
        }

        if ($value->isLessThanOrEqualTo(0)) {
            throw new DomainException('Nominal harus lebih dari 0.');
        }

        return $value;
    }
}
