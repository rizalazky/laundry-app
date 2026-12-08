<?php

namespace App\Actions\Accounting;

use App\Models\Journal;
use App\Models\Order;
use Carbon\CarbonInterface;

class ReverseOrderRevenue
{
    public function handle(Order $order, CarbonInterface $cancelledAt, ?int $createdBy = null): ?Journal
    {
        app(EnsureDefaultChartOfAccounts::class)->handle((int) $order->tenant_id);

        $amounts = app(ResolveOrderRevenueAmounts::class)->handle($order);

        if ($amounts['net']->isLessThanOrEqualTo(0)) {
            return null;
        }

        $resolver = app(AccountingAccountResolver::class);
        $receivableAccount = $resolver->system((int) $order->tenant_id, 'trade_receivable');
        $revenueAccount = $resolver->system((int) $order->tenant_id, 'laundry_service_revenue');

        $entries = [
            ['account_code' => $revenueAccount->code, 'debit' => (string) $amounts['gross'], 'credit' => '0.00'],
            ['account_code' => $receivableAccount->code, 'debit' => '0.00', 'credit' => (string) $amounts['net']],
        ];

        if ($amounts['discount']->isGreaterThan(0)) {
            $discountAccount = $resolver->system((int) $order->tenant_id, 'sales_discount');
            $entries[] = [
                'account_code' => $discountAccount->code,
                'debit' => '0.00',
                'credit' => (string) $amounts['discount'],
            ];
        }

        return app(CreateJournal::class)->handle(
            tenantId: (int) $order->tenant_id,
            branchId: (int) $order->branch_id,
            journalDate: $cancelledAt,
            referenceType: 'order_cancellation',
            referenceId: (int) $order->getKey(),
            description: 'Pembatalan pengakuan pendapatan order '.$order->invoice_no,
            entries: $entries,
            createdBy: $createdBy,
        );
    }
}
