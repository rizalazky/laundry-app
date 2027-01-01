<?php

namespace App\Actions\Orders;

use App\Actions\Accounting\AccountingAccountResolver;
use App\Actions\Accounting\CreateJournal;
use App\Actions\Accounting\EnsureDefaultChartOfAccounts;
use App\Actions\Accounting\PostOrderRevenue;
use App\Enums\OrderStatus;
use App\Enums\ServiceUnit;
use App\Models\Branch;
use App\Models\Journal;
use App\Models\Order;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\OrderItem;
use App\Models\OrderItemProgress;
use App\Models\Promo;
use App\Models\Service;
use App\Models\TransferPaymentSubmission;
use App\Models\User;
use App\Services\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Cashier order correction before production starts (UAT-052).
 *
 * Existing item rows are edited in place (service and/or quantity) so
 * packages, photos and progress rows keep pointing at the same items.
 * Totals, discounts, commission snapshots, the revenue journal and the
 * payment status are rebuilt from the edited lines; the journal posts
 * only the delta against the amounts already recognised.
 */
class UpdateOrderItems
{
    public function __construct(
        private OrderActionAuthorization $authorization,
        private ActivityLogger $activityLogger,
    ) {}

    /**
     * @param  list<array{item_id: int|string, service_id: int|string, quantity: int|string|float, notes?: string|null}>  $items
     *
     * @throws DomainException
     */
    public function handle(Order $order, User $user, array $items): Order
    {
        if ($items === []) {
            throw new DomainException('Order harus memiliki minimal satu layanan.');
        }

        $this->authorization->authorizeOrder(
            $user,
            $order,
            ['tenant_owner', 'branch_manager', 'cashier'],
        );

        $actor = User::query()->find($user->getKey());

        if ($actor === null || ! $actor->hasPermissionTo('orders.update')) {
            throw new DomainException('Anda tidak memiliki izin untuk mengubah order.');
        }

        return DB::transaction(function () use ($order, $actor, $items): Order {
            $locked = Order::query()
                ->withoutGlobalScopes()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->first();

            if ($locked === null || (int) $locked->tenant_id !== (int) $actor->tenant_id) {
                throw new DomainException('Order tidak ditemukan.');
            }

            if ($locked->status !== OrderStatus::Received) {
                throw new DomainException('Order hanya dapat diubah sebelum produksi dimulai.');
            }

            $pendingGatewayAttempt = OrderGatewayPaymentAttempt::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $locked->tenant_id)
                ->where('order_id', $locked->getKey())
                ->where(function ($query): void {
                    $query->whereIn('status', [
                        OrderGatewayPaymentAttempt::STATUS_CREATING,
                        OrderGatewayPaymentAttempt::STATUS_PENDING,
                    ])->orWhere(function ($legacyQuery): void {
                        // A failed create request may still have created a
                        // pending provider transaction (same guard as
                        // order cancellation).
                        $legacyQuery->where('status', OrderGatewayPaymentAttempt::STATUS_FAILED)
                            ->where('failure_reason', 'QRIS transaction creation failed.');
                    });
                })
                ->exists();

            $pendingTransfer = TransferPaymentSubmission::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $locked->tenant_id)
                ->where('order_id', $locked->getKey())
                ->whereIn('status', [
                    TransferPaymentSubmission::STATUS_PENDING,
                    TransferPaymentSubmission::STATUS_VERIFYING,
                ])
                ->exists();

            if (BigDecimal::of($locked->refundedAmount())->isGreaterThan(0)) {
                // A refund already took the returned amount out of net
                // revenue via 4060; editing afterwards would double-count
                // the change in the delta journal and could block
                // cancellation in ReverseOrderRevenue.
                throw new DomainException('Order yang sudah pernah di-refund tidak dapat diubah lagi.');
            }

            if ($pendingGatewayAttempt || $pendingTransfer) {
                throw new DomainException('Masih ada pembayaran yang menunggu konfirmasi. Selesaikan atau tunggu kedaluwarsa sebelum mengubah order.');
            }

            $existingItems = OrderItem::query()
                ->withoutGlobalScopes()
                ->where('order_id', $locked->getKey())
                ->lockForUpdate()
                ->orderBy('id')
                ->get()
                ->keyBy('id');

            $productionStarted = OrderItemProgress::query()
                ->withoutGlobalScopes()
                ->where('order_id', $locked->getKey())
                ->where('status', '!=', OrderStatus::Received->value)
                ->exists();

            if ($productionStarted) {
                throw new DomainException('Order hanya dapat diubah sebelum produksi dimulai.');
            }

            $submittedIds = collect($items)
                ->map(fn (array $item): int => (int) ($item['item_id'] ?? 0))
                ->all();

            if (
                count($submittedIds) !== $existingItems->count()
                || count(array_unique($submittedIds)) !== count($submittedIds)
                || array_diff($submittedIds, $existingItems->keys()->all()) !== []
            ) {
                throw new DomainException('Daftar item order tidak valid.');
            }

            $branch = Branch::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->where('tenant_id', $locked->tenant_id)
                ->find($locked->branch_id);

            if ($branch === null) {
                throw new DomainException('Cabang order tidak valid.');
            }

            $services = Service::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $locked->tenant_id)
                ->whereIn('id', collect($items)->pluck('service_id')->unique()->all())
                ->with(['branchPrices' => fn ($query) => $query->where('branch_id', $branch->getKey())])
                ->get()
                ->keyBy('id');

            $oldAmounts = [
                'subtotal' => BigDecimal::of((string) $locked->subtotal)->toScale(2),
                'discount' => BigDecimal::of((string) $locked->discount)->toScale(2),
                'total' => BigDecimal::of((string) $locked->total)->toScale(2),
            ];
            $oldItems = $existingItems->map(fn (OrderItem $item): array => [
                'item_id' => (int) $item->getKey(),
                'service_id' => (int) $item->service_id,
                'service_name' => $item->service_name,
                'quantity' => (string) $item->quantity,
                'unit_price' => (string) $item->unit_price,
                'subtotal' => (string) $item->subtotal,
            ])->values()->all();

            $subtotal = BigDecimal::zero();
            $lines = [];

            foreach ($items as $item) {
                $service = $services->get((int) $item['service_id']);

                if ($service === null) {
                    throw new DomainException('Layanan tidak tersedia atau tidak aktif.');
                }

                $quantity = BigDecimal::of((string) $item['quantity']);

                if ($quantity->isLessThanOrEqualTo(0)) {
                    throw new DomainException('Jumlah/berat harus lebih dari 0.');
                }

                if (
                    $service->unit === ServiceUnit::Piece
                    && ! $quantity->isEqualTo($quantity->toScale(0, RoundingMode::Down))
                ) {
                    throw new DomainException('Layanan dengan satuan PCS harus menggunakan jumlah bulat.');
                }

                $existingItem = $existingItems->get((int) $item['item_id']);

                if (! $service->is_active
                    && (int) $existingItem->service_id !== (int) $service->getKey()) {
                    throw new DomainException('Layanan tidak tersedia atau tidak aktif.');
                }

                // Keep the snapshot price when the service itself is not
                // changed, so correcting one line never reprices the rest
                // of the order at today's prices.
                $unitPrice = (int) $existingItem->service_id === (int) $service->getKey()
                    ? BigDecimal::of((string) $existingItem->unit_price)
                    : BigDecimal::of($service->priceForBranch($branch));
                $normalizedQuantity = $quantity->toScale(2, RoundingMode::HalfUp);
                $lineSubtotal = $unitPrice->multipliedBy($normalizedQuantity)->toScale(2, RoundingMode::HalfUp);
                $subtotal = $subtotal->plus($lineSubtotal);

                $itemNotes = $item['notes'] ?? $existingItems->get((int) $item['item_id'])?->notes;

                if ($itemNotes !== null && (! is_string($itemNotes) || mb_strlen($itemNotes) > 5000)) {
                    throw new DomainException('Instruksi item maksimal 5.000 karakter.');
                }

                $lines[] = [
                    'item_id' => (int) $item['item_id'],
                    'service' => $service,
                    'notes' => filled($itemNotes) ? trim($itemNotes) : null,
                    'service_name' => $service->name,
                    'unit' => $service->unit,
                    'quantity' => (string) $normalizedQuantity,
                    'unit_price' => (string) $unitPrice->toScale(2),
                    'subtotal' => (string) $lineSubtotal,
                ];
            }

            // Discounts already granted stay granted: the manual amount is
            // a fixed snapshot and the membership discount follows its
            // percentage snapshot. A promo is revalidated against the new
            // subtotal (minimum order) and percent promos rescale, while
            // fixed-amount promos keep their granted amount.
            $manualDiscount = BigDecimal::of((string) $locked->manual_discount)->toScale(2);
            $promoDiscount = BigDecimal::of((string) $locked->promo_discount)->toScale(2);
            // Redeemed-points discount is a fixed granted snapshot (UAT-025).
            $pointDiscount = BigDecimal::of((string) ($locked->point_discount ?? '0'))->toScale(2);

            if ($locked->promo_id !== null) {
                $promo = Promo::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $locked->tenant_id)
                    ->find($locked->promo_id);
                $minimumOrder = $promo?->rules['minimum_order'] ?? null;

                if ($minimumOrder !== null && is_numeric($minimumOrder)
                    && $subtotal->isLessThan(BigDecimal::of(trim((string) $minimumOrder)))) {
                    throw new DomainException('Subtotal baru tidak lagi memenuhi minimum transaksi promo.');
                }

                if ($promo?->reward_type === Promo::REWARD_PERCENT) {
                    $promoDiscount = $subtotal
                        ->multipliedBy(BigDecimal::of((string) $promo->reward_value))
                        ->dividedBy(100, 2, RoundingMode::HalfUp);
                }
            }
            $membershipPercent = BigDecimal::of((string) $locked->membership_discount_percent_snapshot)->toScale(2);
            $membershipDiscount = $subtotal
                ->multipliedBy($membershipPercent)
                ->dividedBy(100, 2, RoundingMode::HalfUp);

            // Automatic promo cap, same rule as checkout (Serasi,
            // 2027-01-02): an automatic promo (no voucher) only fills the
            // headroom left after the manual, membership, and point
            // discounts, so editing items never overflows the subtotal
            // because of a promo the cashier cannot remove.
            if ($locked->promo_id !== null && $locked->voucher_id === null) {
                $headroom = $subtotal
                    ->minus($manualDiscount)
                    ->minus($membershipDiscount)
                    ->minus($pointDiscount);

                if ($headroom->isLessThanOrEqualTo(0)) {
                    $promoDiscount = BigDecimal::zero();
                } elseif ($promoDiscount->isGreaterThan($headroom)) {
                    $promoDiscount = $headroom->toScale(2, RoundingMode::HalfUp);
                }
            }

            $totalDiscount = $manualDiscount->plus($membershipDiscount)->plus($promoDiscount)->plus($pointDiscount)->toScale(2);

            if ($totalDiscount->isGreaterThan($subtotal)) {
                throw new DomainException('Total diskon order melebihi subtotal baru. Kurangi diskon atau naikkan jumlah layanan.');
            }

            $total = $subtotal->minus($totalDiscount);

            foreach ($lines as $line) {
                $service = $line['service'];
                $quantity = BigDecimal::of($line['quantity']);
                $lineSubtotal = BigDecimal::of($line['subtotal']);
                $discountedLineSubtotal = $subtotal->isZero()
                    ? BigDecimal::zero()
                    : $lineSubtotal->multipliedBy($total)->dividedBy($subtotal, 8, RoundingMode::HalfUp);
                $discountedUnitPrice = $quantity->isZero()
                    ? BigDecimal::zero()
                    : $discountedLineSubtotal->dividedBy($quantity, 8, RoundingMode::HalfUp);
                $commissionValue = BigDecimal::of($service->commission_value ?? '0');

                $commission = match ($service->commission_method ?? 'fixed') {
                    'percentage' => $discountedUnitPrice
                        ->multipliedBy($commissionValue)
                        ->dividedBy(BigDecimal::of(100), 8, RoundingMode::HalfUp)
                        ->multipliedBy($quantity),
                    default => $commissionValue->multipliedBy($quantity),
                };

                $existingItems->get($line['item_id'])->forceFill([
                    'service_id' => $service->getKey(),
                    'service_name' => $line['service_name'],
                    'unit' => $line['unit'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'subtotal' => $line['subtotal'],
                    'commission_snapshot' => (string) $commission->toScale(2, RoundingMode::HalfUp),
                    'notes' => $line['notes'],
                ])->save();
            }

            // due_at is preserved: it may be a custom deadline set at the
            // POS and an item correction must not silently move it.
            $locked->forceFill([
                'subtotal' => (string) $subtotal->toScale(2),
                'discount' => (string) $totalDiscount,
                'membership_discount' => (string) $membershipDiscount,
                'promo_discount' => (string) $promoDiscount,
                'total' => (string) $total->toScale(2),
            ])->save();

            $locked->recalculatePayment();
            $locked->refresh();

            $activityLog = $this->activityLogger->recordForAuthorizedActor($actor, 'order.updated', $locked, [
                'invoice_no' => $locked->invoice_no,
                'branch_id' => $locked->branch_id,
                'old_subtotal' => (string) $oldAmounts['subtotal'],
                'new_subtotal' => (string) $locked->subtotal,
                'old_discount' => (string) $oldAmounts['discount'],
                'new_discount' => (string) $locked->discount,
                'old_total' => (string) $oldAmounts['total'],
                'new_total' => (string) $locked->total,
                'paid_amount' => (string) $locked->paid_amount,
                'balance_due' => $locked->balanceDue(),
                'old_items' => $oldItems,
                'new_items' => collect($lines)->map(fn (array $line): array => [
                    'item_id' => $line['item_id'],
                    'service_id' => (int) $line['service']->getKey(),
                    'service_name' => $line['service_name'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'subtotal' => $line['subtotal'],
                ])->all(),
            ]);

            $this->postRevenueDelta($locked, $actor, $oldAmounts, [
                'subtotal' => $subtotal->toScale(2),
                'discount' => $totalDiscount,
                'total' => $total->toScale(2),
            ], (int) $activityLog->getKey());

            return $locked->refresh();
        });
    }

    /**
     * Post only the change in recognised revenue: receivable follows the
     * net total, sales discount the discount, revenue the gross subtotal.
     *
     * @param  array{subtotal: BigDecimal, discount: BigDecimal, total: BigDecimal}  $old
     * @param  array{subtotal: BigDecimal, discount: BigDecimal, total: BigDecimal}  $new
     */
    private function postRevenueDelta(Order $order, User $actor, array $old, array $new, int $editLogId): void
    {
        $deltas = [
            'trade_receivable' => $new['total']->minus($old['total']),
            'sales_discount' => $new['discount']->minus($old['discount']),
            'laundry_service_revenue' => $old['subtotal']->minus($new['subtotal']),
        ];

        if (collect($deltas)->every(fn (BigDecimal $delta): bool => $delta->isZero())) {
            return;
        }

        $revenueRecognised = Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $order->tenant_id)
            ->where('reference_type', 'order')
            ->where('reference_id', $order->getKey())
            ->exists();

        if (! $revenueRecognised) {
            // Nothing recognised yet (e.g. 100% discount at creation):
            // post the full new amounts, otherwise the next payment's
            // PostOrderRevenue would post them again on top of the delta.
            app(PostOrderRevenue::class)->handle($order);

            return;
        }

        app(EnsureDefaultChartOfAccounts::class)->handle((int) $order->tenant_id);
        $resolver = app(AccountingAccountResolver::class);

        $entries = [];

        foreach ($deltas as $purpose => $delta) {
            if ($delta->isZero()) {
                continue;
            }

            $entries[] = [
                'account_code' => $resolver->system((int) $order->tenant_id, $purpose)->code,
                'debit' => $delta->isGreaterThan(0) ? (string) $delta->toScale(2) : '0.00',
                'credit' => $delta->isLessThan(0) ? (string) $delta->abs()->toScale(2) : '0.00',
            ];
        }

        app(CreateJournal::class)->handle(
            tenantId: (int) $order->tenant_id,
            branchId: (int) $order->branch_id,
            journalDate: now(),
            referenceType: 'order_edit',
            // Unique per edit: journals enforce one journal per
            // (tenant, reference_type, reference_id), and an order can
            // be corrected more than once before production.
            referenceId: $editLogId,
            description: 'Penyesuaian pendapatan order '.$order->invoice_no.' (edit sebelum produksi)',
            entries: $entries,
            createdBy: (int) $actor->getKey(),
        );
    }
}
