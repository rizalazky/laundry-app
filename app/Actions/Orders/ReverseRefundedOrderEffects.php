<?php

namespace App\Actions\Orders;

use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\Payroll;
use App\Models\Voucher;
use Brick\Math\BigDecimal;

/**
 * Reverse the side effects of an order once a realized refund returns all
 * customer money (UAT-093). Partial refunds keep the effects: the customer
 * still paid for part of the order. Every leg is idempotent, so calling this
 * again after another refund realization changes nothing twice.
 *
 * Runs inside the refund payout transaction with the order row locked.
 */
class ReverseRefundedOrderEffects
{
    public function handle(Order $order): void
    {
        if (BigDecimal::of($order->paid_amount)->isLessThanOrEqualTo(0)
            || BigDecimal::of($order->netPaidAmount())->isGreaterThan(0)) {
            return;
        }

        $this->cancelUnpaidCommissions($order);
        $this->restoreVoucherQuota($order);
    }

    private function cancelUnpaidCommissions(Order $order): void
    {
        $commissions = CommissionLog::query()->withoutGlobalScopes()
            ->where('tenant_id', $order->tenant_id)
            ->where('order_id', $order->getKey())
            ->where('status', CommissionLog::STATUS_EARNED)
            ->lockForUpdate()
            ->get();

        foreach ($commissions as $commission) {
            $payroll = $commission->payroll_id === null
                ? null
                : Payroll::query()->withoutGlobalScopes()
                    ->where('tenant_id', $order->tenant_id)
                    ->whereKey($commission->payroll_id)
                    ->lockForUpdate()
                    ->first();

            // Commission already paid out through payroll stays earned; only
            // unpaid commission is reversed (decision UAT-093).
            if ($payroll !== null && $payroll->status === 'paid') {
                continue;
            }

            $commission->forceFill([
                'status' => CommissionLog::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ])->save();

            if ($payroll !== null && $payroll->status === 'draft') {
                $amount = BigDecimal::of($commission->amount);
                $payroll->forceFill([
                    'commission_total' => (string) BigDecimal::of($payroll->commission_total)
                        ->minus($amount)->toScale(2),
                    'net_salary' => (string) BigDecimal::of($payroll->net_salary)
                        ->minus($amount)->toScale(2),
                ])->save();
            }
        }
    }

    private function restoreVoucherQuota(Order $order): void
    {
        if ($order->voucher_id === null || $order->voucher_restored_at !== null) {
            return;
        }

        $voucher = Voucher::query()->withoutGlobalScopes()
            ->where('tenant_id', $order->tenant_id)
            ->whereKey($order->voucher_id)
            ->lockForUpdate()
            ->first();

        if ($voucher !== null && (int) $voucher->used_count > 0) {
            $voucher->decrement('used_count');
        }

        $order->forceFill(['voucher_restored_at' => now()])->save();
    }
}
