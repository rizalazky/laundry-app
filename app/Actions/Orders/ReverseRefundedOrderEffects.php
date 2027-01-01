<?php

namespace App\Actions\Orders;

use App\Models\CommissionLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payroll;
use App\Models\PointLog;
use App\Models\Tenant;
use App\Models\Voucher;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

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

        // Commission reversal is a tenant setting (default ON, UAT-093
        // revised decision): owners who still want to pay commission on
        // refunded orders can turn it off in Pengaturan Umum.
        $tenant = Tenant::query()->find($order->tenant_id);
        if ($tenant === null || $tenant->reversesCommissionOnRefund()) {
            $this->cancelUnpaidCommissions($order);
        }

        $this->restoreVoucherQuota($order);
        $this->withdrawEarnedPoints($order);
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
                $commissionTotal = BigDecimal::of($payroll->commission_total)->minus($amount);
                $grossSalary = BigDecimal::of($payroll->base_salary)->plus($commissionTotal);
                // A loan deduction cannot exceed the remaining pay, otherwise
                // cancelling commission would leave a negative net salary
                // that can never be marked paid.
                $loanDeduction = BigDecimal::of($payroll->loan_deduction);
                if ($loanDeduction->isGreaterThan($grossSalary)) {
                    $loanDeduction = $grossSalary->isGreaterThan(0) ? $grossSalary : BigDecimal::zero();
                }
                $payroll->forceFill([
                    'commission_total' => (string) $commissionTotal->toScale(2),
                    'loan_deduction' => (string) $loanDeduction->toScale(2),
                    'net_salary' => (string) $grossSalary->minus($loanDeduction)->toScale(2),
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

    private function withdrawEarnedPoints(Order $order): void
    {
        if ($order->customer_id === null) {
            return;
        }

        $earnLogs = PointLog::query()->withoutGlobalScopes()
            ->where('tenant_id', $order->tenant_id)
            ->where('transaction_id', $order->getKey())
            ->where('type', PointLog::TYPE_EARN)
            ->lockForUpdate()
            ->get();

        foreach ($earnLogs as $earnLog) {
            $alreadyReversed = PointLog::query()->withoutGlobalScopes()
                ->where('tenant_id', $order->tenant_id)
                ->where('transaction_id', $order->getKey())
                ->where('type', PointLog::TYPE_REVERSAL)
                ->where('loyalty_point_rule_id', $earnLog->loyalty_point_rule_id)
                ->exists();

            if ($alreadyReversed) {
                continue;
            }

            $lot = DB::table('loyalty_point_lots')
                ->where('tenant_id', $order->tenant_id)
                ->where('transaction_id', $order->getKey())
                ->where('loyalty_point_rule_id', $earnLog->loyalty_point_rule_id)
                ->lockForUpdate()
                ->first();

            // Points that already expired were subtracted from the balance
            // by the expiry job; withdraw only the rest. Points already
            // redeemed still come back, so the balance may go negative and
            // the same points cannot be redeemed twice.
            $expiredPoints = $lot === null ? 0 : (int) ($lot->points_expired ?? 0);
            $withdrawnPoints = max(0, (int) $earnLog->points - $expiredPoints);

            if ($lot !== null) {
                DB::table('loyalty_point_lots')->where('id', $lot->id)->update([
                    'points_remaining' => 0,
                    'updated_at' => now(),
                ]);
            }

            if ($withdrawnPoints > 0) {
                $customer = Customer::query()->withoutGlobalScopes()
                    ->where('tenant_id', $order->tenant_id)
                    ->lockForUpdate()
                    ->find($order->customer_id);

                if ($customer !== null) {
                    $customer->forceFill([
                        'loyalty_points' => (int) $customer->loyalty_points - $withdrawnPoints,
                    ])->save();
                }
            }

            PointLog::query()->withoutGlobalScopes()->create([
                'tenant_id' => $order->tenant_id,
                'customer_id' => $order->customer_id,
                'transaction_id' => $order->getKey(),
                'loyalty_point_rule_id' => $earnLog->loyalty_point_rule_id,
                'type' => PointLog::TYPE_REVERSAL,
                'points' => $withdrawnPoints,
                'description' => 'Penarikan poin refund order '.$order->invoice_no,
            ]);
        }
    }
}
