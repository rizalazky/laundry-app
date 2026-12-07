<?php

namespace App\Actions\Accounting;

use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\Order;
use App\Models\Journal;
use App\Models\Payment;
use Brick\Math\BigDecimal;
use DomainException;

class PostPaymentToAccounting
{
    public function handle(Payment $payment): Journal
    {
        app(EnsureDefaultChartOfAccounts::class)->handle((int) $payment->tenant_id);

        $order = Order::withoutGlobalScope('tenant')
            ->where('tenant_id', $payment->tenant_id)
            ->findOrFail($payment->order_id);

        if (
            $payment->branch_id !== null
            && $order->branch_id !== null
            && (int) $payment->branch_id !== (int) $order->branch_id
        ) {
            throw new DomainException('Cabang pembayaran tidak sesuai dengan cabang order.');
        }

        // Older payment rows may have no branch_id even though their order does.
        // Resolve the order branch before allowing the tenant-level legacy fallback.
        $branchId = $payment->branch_id !== null
            ? (int) $payment->branch_id
            : ($order->branch_id !== null ? (int) $order->branch_id : null);

        $resolver = app(AccountingAccountResolver::class);

        $assetAccount = match ($payment->method) {
            PaymentMethod::Cash, PaymentMethod::Other => $resolver->cash((int) $payment->tenant_id, $branchId),
            PaymentMethod::Transfer => $resolver->system((int) $payment->tenant_id, 'bank_transfer_clearing'),
            PaymentMethod::Qris, PaymentMethod::Gateway => $resolver->system((int) $payment->tenant_id, 'qris_clearing'),
            PaymentMethod::EdcDebit,
            PaymentMethod::EdcCredit => $resolver->system((int) $payment->tenant_id, 'edc_clearing'),
        };

        $receivableAccount = $resolver->system((int) $payment->tenant_id, 'trade_receivable');

        $amount = BigDecimal::of((string) $payment->amount)->toScale(2);
        $isRefund = $payment->type === PaymentType::Refund;

        $entries = $isRefund
            ? [
                ['account_code' => $receivableAccount->code, 'debit' => (string) $amount, 'credit' => '0.00'],
                ['account_code' => $assetAccount->code, 'debit' => '0.00', 'credit' => (string) $amount],
            ]
            : [
                ['account_code' => $assetAccount->code, 'debit' => (string) $amount, 'credit' => '0.00'],
                ['account_code' => $receivableAccount->code, 'debit' => '0.00', 'credit' => (string) $amount],
            ];

        return app(CreateJournal::class)->handle(
            tenantId: (int) $payment->tenant_id,
            branchId: $branchId,
            journalDate: $payment->paid_at,
            referenceType: 'payment',
            referenceId: (int) $payment->getKey(),
            description: ($isRefund ? 'Pengembalian pembayaran ' : 'Penerimaan pembayaran ')
                .'order '.$order->invoice_no,
            entries: $entries,
            createdBy: $payment->received_by !== null ? (int) $payment->received_by : null,
        );
    }
}
