<?php

namespace App\Actions\Accounting;

use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\ChartOfAccount;
use App\Models\Journal;
use App\Models\Order;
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

        $branchId = (int) $payment->branch_id;

        $resolver = app(AccountingAccountResolver::class);

        $assetAccount = match ($payment->method) {
            PaymentMethod::Cash, PaymentMethod::Other => $resolver->cash((int) $payment->tenant_id, $branchId),
            PaymentMethod::Transfer => $payment->bank_account_id !== null && $payment->bank_coa_id !== null
                ? $this->bankAccountAssetAccount($payment)
                : ($payment->bank_account_id !== null
                    ? throw new DomainException('COA rekening transfer tidak tersimpan pada pembayaran.')
                    : $resolver->system((int) $payment->tenant_id, 'bank_transfer_clearing')),
            PaymentMethod::Qris, PaymentMethod::Gateway => $resolver->system((int) $payment->tenant_id, 'qris_clearing'),
            PaymentMethod::EdcDebit,
            PaymentMethod::EdcCredit => $resolver->system((int) $payment->tenant_id, 'edc_clearing'),
        };

        $amount = BigDecimal::of((string) $payment->amount)->toScale(2);
        $isRefund = $payment->type === PaymentType::Refund;

        // A refund of recognized service revenue is a sales return: debit the
        // contra-revenue Retur Penjualan account so gross revenue and refunds
        // stay visible separately, instead of reopening a receivable the
        // customer no longer owes (UAT-027). The exception is refunding an
        // overpayment created by a pre-production edit that lowered the
        // total below the amount already paid (UAT-052): the edit delta
        // already reduced revenue and left a customer credit on the
        // receivable, so that portion debits the receivable instead of
        // 4060, otherwise the reduction would be counted twice.
        if ($isRefund) {
            // Only refunds recorded before this one: counting later refunds
            // would change the split when an old refund journal is reposted
            // (idempotency retry / accounting backfill) and collide with the
            // journal already stored for this payment.
            $priorRefunds = BigDecimal::of(number_format((float) Payment::withoutGlobalScope('tenant')
                ->where('tenant_id', $payment->tenant_id)
                ->where('order_id', $order->getKey())
                ->where('type', PaymentType::Refund->value)
                ->where('id', '<', $payment->getKey())
                ->sum('amount'), 2, '.', ''));
            $netPaidBeforeRefund = BigDecimal::of((string) $order->paid_amount)->minus($priorRefunds);
            $overpayment = $netPaidBeforeRefund->minus(BigDecimal::of((string) $order->total));
            $receivablePortion = $overpayment->isGreaterThan(0)
                ? ($overpayment->isGreaterThan($amount) ? $amount : $overpayment->toScale(2))
                : BigDecimal::zero()->toScale(2);
            $salesReturnPortion = $amount->minus($receivablePortion)->toScale(2);

            $entries = [];

            if ($salesReturnPortion->isGreaterThan(0)) {
                $entries[] = ['account_code' => $resolver->system((int) $payment->tenant_id, 'sales_return')->code, 'debit' => (string) $salesReturnPortion, 'credit' => '0.00'];
            }

            if ($receivablePortion->isGreaterThan(0)) {
                $entries[] = ['account_code' => $resolver->system((int) $payment->tenant_id, 'trade_receivable')->code, 'debit' => (string) $receivablePortion, 'credit' => '0.00'];
            }

            $entries[] = ['account_code' => $assetAccount->code, 'debit' => '0.00', 'credit' => (string) $amount];
        } else {
            $entries = [
                ['account_code' => $assetAccount->code, 'debit' => (string) $amount, 'credit' => '0.00'],
                ['account_code' => $resolver->system((int) $payment->tenant_id, 'trade_receivable')->code, 'debit' => '0.00', 'credit' => (string) $amount],
            ];
        }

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

    private function bankAccountAssetAccount(Payment $payment): ChartOfAccount
    {
        $account = ChartOfAccount::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $payment->tenant_id)
            ->whereKey($payment->bank_coa_id)
            ->first();

        if (
            $account === null
            || ! $account->is_active
            || $account->account_type !== 'asset'
            || $account->is_group
            || $account->branch_id !== null
        ) {
            throw new DomainException('COA rekening bank pembayaran tidak tersedia atau tidak valid.');
        }

        return $account;
    }
}
