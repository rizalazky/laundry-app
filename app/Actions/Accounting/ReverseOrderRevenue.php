<?php

namespace App\Actions\Accounting;

use App\Models\Journal;
use App\Models\Order;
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

        if ($originalJournal === null || $originalJournal->entries->isEmpty()) {
            return null;
        }

        $entries = $originalJournal->entries->map(function ($entry) use ($order): array {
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
