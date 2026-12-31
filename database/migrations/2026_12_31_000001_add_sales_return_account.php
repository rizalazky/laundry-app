<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Ensure existing tenants have the Retur Penjualan contra-revenue
        // account used when a refund of recognized service revenue is paid
        // out (UAT-027). New tenants get it from EnsureDefaultChartOfAccounts.
        $now = now();

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            $parentId = DB::table('chart_of_accounts')
                ->where('tenant_id', $tenantId)
                ->where('code', 'G410')
                ->where('is_group', true)
                ->value('id');

            DB::table('chart_of_accounts')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'parent_id' => $parentId,
                'code' => '4060',
                'name' => 'Retur Penjualan',
                'account_type' => 'revenue',
                'is_group' => false,
                'is_system' => true,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->backfillGrossPaidAmountForRefundedOrders();
    }

    /**
     * Before sales returns, a refund reduced orders.paid_amount (stored net)
     * and moved payment_status backward. paid_amount is gross now and refunds
     * are tracked separately, so rebuild both from the non-refund payment
     * ledger for every order that was ever refunded; otherwise the same
     * refund would be subtracted twice (netPaidAmount, refund capacity,
     * balance due, cancellation checks). Orders without a refund are
     * untouched, and re-running this recomputes the same values.
     */
    private function backfillGrossPaidAmountForRefundedOrders(): void
    {
        DB::table('orders')
            ->select('id', 'total')
            ->whereExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('payments')
                    ->whereColumn('payments.order_id', 'orders.id')
                    ->where('payments.type', 'refund');
            })
            ->orderBy('id')
            ->chunkById(100, function ($orders): void {
                foreach ($orders as $order) {
                    $grossPaid = DB::table('payments')
                        ->where('order_id', $order->id)
                        ->where('type', '!=', 'refund')
                        ->sum('amount');

                    // SQLite returns SUM() as float; normalize to 2 decimals
                    // the same way Order::recalculatePayment() does.
                    $grossPaid = number_format((float) $grossPaid, 2, '.', '');
                    $total = number_format((float) $order->total, 2, '.', '');

                    $paymentStatus = match (true) {
                        bccomp($grossPaid, '0.00', 2) <= 0 && bccomp($total, '0.00', 2) > 0 => 'unpaid',
                        bccomp($grossPaid, $total, 2) >= 0 => 'paid',
                        default => 'partial',
                    };

                    DB::table('orders')->where('id', $order->id)->update([
                        'paid_amount' => $grossPaid,
                        'payment_status' => $paymentStatus,
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Do not delete an account that may already be referenced by journal entries.
    }
};
