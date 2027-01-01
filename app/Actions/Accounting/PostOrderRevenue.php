<?php

namespace App\Actions\Accounting;

use App\Models\Journal;
use App\Models\Order;

class PostOrderRevenue
{
    public function handle(Order $order): ?Journal
    {
        // An existing revenue journal stays authoritative even after a
        // pre-production edit changed the order totals: UpdateOrderItems
        // posts the difference as an order_edit delta journal, so
        // re-posting the new totals here would collide with the original
        // journal reference and block payments/refunds/cancellation.
        $existing = Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $order->tenant_id)
            ->where('reference_type', 'order')
            ->where('reference_id', $order->getKey())
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        app(EnsureDefaultChartOfAccounts::class)->handle((int) $order->tenant_id);

        $amounts = app(ResolveOrderRevenueAmounts::class)->handle($order);

        if ($amounts['net']->isLessThanOrEqualTo(0)) {
            return null;
        }

        $resolver = app(AccountingAccountResolver::class);
        $receivableAccount = $resolver->system((int) $order->tenant_id, 'trade_receivable');
        $revenueAccount = $resolver->system((int) $order->tenant_id, 'laundry_service_revenue');

        $entries = [
            ['account_code' => $receivableAccount->code, 'debit' => (string) $amounts['net'], 'credit' => '0.00'],
            ['account_code' => $revenueAccount->code, 'debit' => '0.00', 'credit' => (string) $amounts['gross']],
        ];

        if ($amounts['discount']->isGreaterThan(0)) {
            $discountAccount = $resolver->system((int) $order->tenant_id, 'sales_discount');
            $entries[] = [
                'account_code' => $discountAccount->code,
                'debit' => (string) $amounts['discount'],
                'credit' => '0.00',
            ];
        }

        return app(CreateJournal::class)->handle(
            tenantId: (int) $order->tenant_id,
            branchId: (int) $order->branch_id,
            journalDate: $order->order_date,
            referenceType: 'order',
            referenceId: (int) $order->getKey(),
            description: 'Pengakuan pendapatan order '.$order->invoice_no,
            entries: $entries,
            createdBy: $order->created_by !== null ? (int) $order->created_by : null,
        );
    }
}
