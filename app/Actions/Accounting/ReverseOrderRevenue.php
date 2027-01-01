<?php

namespace App\Actions\Accounting;

use App\Enums\PaymentType;
use App\Models\ActivityLog;
use App\Models\Journal;
use App\Models\Order;
use App\Models\Payment;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use DomainException;

class ReverseOrderRevenue
{
    public function handle(Order $order, CarbonInterface $cancelledAt, ?int $createdBy = null): ?Journal
    {
        // Reverse the journal that was actually posted, rather than rebuilding
        // entries from the current posting rules. This preserves correctness for
        // legacy orders whose original journal did not yet separate discounts.
        $originalJournal = Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $order->tenant_id)
            ->where('reference_type', 'order')
            ->where('reference_id', $order->getKey())
            ->with([
                'entries' => fn ($query) => $query
                    ->withoutGlobalScope('tenant')
                    ->orderBy('id')
                    ->with(['account' => fn ($accountQuery) => $accountQuery->withoutGlobalScope('tenant')]),
            ])
            ->first();

        $entries = $originalJournal === null ? [] : $originalJournal->entries->map(function ($entry) use ($order): array {
            $account = $entry->account;

            if ($account === null || (int) $account->tenant_id !== (int) $order->tenant_id) {
                throw new DomainException('Akun jurnal pendapatan asli tidak tersedia atau bukan milik tenant order.');
            }

            return [
                'account_code' => $account->code,
                'debit' => (string) $entry->credit,
                'credit' => (string) $entry->debit,
            ];
        })->all();

        // Pre-production edits (UAT-052) posted order_edit delta journals
        // keyed by their activity-log id; reverse those too or the delta
        // amount stays recognised after cancellation.
        $editLogIds = ActivityLog::withoutGlobalScope('tenant')
            ->where('tenant_id', $order->tenant_id)
            ->where('action', 'order.updated')
            ->where('subject_type', Order::class)
            ->where('subject_id', $order->getKey())
            ->pluck('id');

        $deltaJournals = Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $order->tenant_id)
            ->where('reference_type', 'order_edit')
            ->whereIn('reference_id', $editLogIds)
            ->with(['entries' => fn ($query) => $query
                ->withoutGlobalScope('tenant')
                ->orderBy('id')
                ->with(['account' => fn ($accountQuery) => $accountQuery->withoutGlobalScope('tenant')])])
            ->get();

        foreach ($deltaJournals as $deltaJournal) {
            foreach ($deltaJournal->entries as $entry) {
                $account = $entry->account;

                if ($account === null || (int) $account->tenant_id !== (int) $order->tenant_id) {
                    throw new DomainException('Akun jurnal penyesuaian order tidak tersedia atau bukan milik tenant order.');
                }

                $entries[] = [
                    'account_code' => $account->code,
                    'debit' => (string) $entry->credit,
                    'credit' => (string) $entry->debit,
                ];
            }
        }

        if ($entries === []) {
            return null;
        }

        $entries = $this->mergeEntriesByAccount($entries);
        $entries = $this->offsetPostedSalesReturns($order, $entries);

        if ($entries === []) {
            return null;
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

    /**
     * CreateJournal rejects duplicate account codes in one journal, so
     * original + delta reversal lines for the same account are netted.
     *
     * @param  list<array{account_code: string, debit: string, credit: string}>  $entries
     * @return list<array{account_code: string, debit: string, credit: string}>
     */
    private function mergeEntriesByAccount(array $entries): array
    {
        $netByAccount = [];

        foreach ($entries as $entry) {
            $code = $entry['account_code'];
            $netByAccount[$code] = ($netByAccount[$code] ?? BigDecimal::zero())
                ->plus((string) $entry['debit'])
                ->minus((string) $entry['credit']);
        }

        $merged = [];

        foreach ($netByAccount as $code => $net) {
            if ($net->isZero()) {
                continue;
            }

            $merged[] = [
                'account_code' => (string) $code,
                'debit' => $net->isGreaterThan(0) ? (string) $net->toScale(2) : '0.00',
                'credit' => $net->isLessThan(0) ? (string) $net->abs()->toScale(2) : '0.00',
            ];
        }

        return $merged;
    }

    /**
     * Refunds posted as sales returns (Dr 4060 Retur Penjualan) already took
     * that amount out of net revenue without touching the receivable. When the
     * order is then cancelled, the revenue reversal must credit 4060 for the
     * returned part instead of crediting the receivable again; otherwise net
     * revenue and the receivable both go negative. Legacy refunds that
     * debited the receivable are left untouched because only the 4060 debits
     * actually posted on this order's refund journals are offset.
     *
     * @param  list<array{account_code: string, debit: string, credit: string}>  $entries
     * @return list<array{account_code: string, debit: string, credit: string}>
     */
    private function offsetPostedSalesReturns(Order $order, array $entries): array
    {
        $refundPaymentIds = Payment::withoutGlobalScope('tenant')
            ->where('tenant_id', $order->tenant_id)
            ->where('order_id', $order->getKey())
            ->where('type', PaymentType::Refund->value)
            ->pluck('id');

        if ($refundPaymentIds->isEmpty()) {
            return $entries;
        }

        $salesReturnPosted = Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $order->tenant_id)
            ->where('reference_type', 'payment')
            ->whereIn('reference_id', $refundPaymentIds)
            ->with(['entries' => fn ($query) => $query
                ->withoutGlobalScope('tenant')
                ->with(['account' => fn ($accountQuery) => $accountQuery->withoutGlobalScope('tenant')])])
            ->get()
            ->flatMap(fn (Journal $journal) => $journal->entries)
            ->filter(fn ($entry): bool => $entry->account?->code === '4060')
            ->reduce(
                fn (BigDecimal $sum, $entry): BigDecimal => $sum->plus((string) $entry->debit)->minus((string) $entry->credit),
                BigDecimal::zero(),
            )
            ->toScale(2);

        if (! $salesReturnPosted->isGreaterThan(0)) {
            return $entries;
        }

        $remaining = $salesReturnPosted;

        foreach ($entries as $index => $entry) {
            if ($entry['account_code'] !== '1100' || ! $remaining->isGreaterThan(0)) {
                continue;
            }

            $credit = BigDecimal::of($entry['credit'])->toScale(2);
            $offset = $credit->isGreaterThan($remaining) ? $remaining : $credit;
            $entries[$index]['credit'] = (string) $credit->minus($offset)->toScale(2);
            $remaining = $remaining->minus($offset)->toScale(2);
        }

        if ($remaining->isGreaterThan(0)) {
            throw new DomainException('Retur penjualan order melebihi piutang pada jurnal pendapatan asli; pembatalan tidak dapat dibukukan otomatis.');
        }

        $entries[] = [
            'account_code' => '4060',
            'debit' => '0.00',
            'credit' => (string) $salesReturnPosted,
        ];

        // Drop zero lines (e.g. receivable fully offset by the return).
        return array_values(array_filter(
            $entries,
            fn (array $entry): bool => BigDecimal::of($entry['debit'])->isGreaterThan(0)
                || BigDecimal::of($entry['credit'])->isGreaterThan(0),
        ));
    }
}
