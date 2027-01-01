<?php

namespace App\Actions\Orders;

use App\Actions\Accounting\PostOrderRevenue;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ServiceUnit;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerMembership;
use App\Models\MemberTier;
use App\Models\Order;
use App\Models\OrderPackage;
use App\Models\OrderStatusLog;
use App\Models\PointLog;
use App\Models\PointReward;
use App\Models\Service;
use App\Models\TenantPaymentMethod;
use App\Models\User;
use App\Services\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

class CreateOrder
{
    public function __construct(
        private GenerateInvoiceNumber $generateInvoiceNumber,
        private RecordPayment $recordPayment,
        private OrderActionAuthorization $authorization,
        private ResolveOrderPromotion $resolveOrderPromotion,
        private ActivityLogger $activityLogger,
    ) {}

    /**
     * @param  list<array{service_id: int|string, quantity: int|string|float, notes?: string|null}>  $items
     * @param  array{amount: int|string|float, method: TenantPaymentMethod, reference?: string|null}|null  $initialPayment
     * @param  list<array{name: string, item_indexes: list<int|string>}>|null  $packages
     *
     * @throws DomainException
     */
    public function handle(
        Branch $branch,
        User $user,
        int $customerId,
        array $items,
        string|int|float $discount = 0,
        ?string $notes = null,
        ?CarbonInterface $dueAt = null,
        ?array $initialPayment = null,
        ?string $voucherCode = null,
        OrderSource $source = OrderSource::Pos,
        ?int $workshopId = null,
        ?array $packages = null,
        ?int $pointRewardId = null,
    ): Order {
        if ($items === []) {
            throw new DomainException('Order harus memiliki minimal satu layanan.');
        }

        $branch = $this->authorization->authorizeBranch(
            $user,
            $branch,
            ['tenant_owner', 'branch_manager', 'cashier'],
        );

        return DB::transaction(function () use ($branch, $user, $customerId, $items, $discount, $notes, $dueAt, $initialPayment, $voucherCode, $source, $workshopId, $packages, $pointRewardId): Order {
            // Read the latest outlet configuration while holding a row lock so a
            // concurrent settings change cannot route this order inconsistently.
            $branch = Branch::withoutGlobalScope('tenant')
                ->where('tenant_id', $branch->tenant_id)
                ->lockForUpdate()
                ->find($branch->getKey());

            if ($branch === null) {
                throw new DomainException('Outlet transaksi tidak ditemukan.');
            }

            $packageGroups = $this->normalizePackageGroups($packages, count($items), (string) ($branch->package_grouping_mode ?? 'operator'));

            $mappedWorkshops = $branch->is_workshop
                ? collect()
                : $branch->workshops()
                    ->where('branches.is_active', true)
                    ->get(['branches.id', 'branches.name']);
            $mappedWorkshopIds = $mappedWorkshops->modelKeys();
            $defaultWorkshopId = $branch->is_workshop || blank($branch->default_workshop_id)
                ? null
                : (int) $branch->default_workshop_id;

            if ($workshopId !== null && ! in_array($workshopId, $mappedWorkshopIds, true)) {
                throw new DomainException('Workshop yang dipilih tidak aktif atau tidak terhubung ke outlet ini.');
            }

            if ($mappedWorkshopIds !== [] && $defaultWorkshopId === null) {
                throw new DomainException('Atur workshop default pada Pengaturan Cabang sebelum membuat order.');
            }

            if ($defaultWorkshopId !== null && ! in_array($defaultWorkshopId, $mappedWorkshopIds, true)) {
                throw new DomainException('Workshop default outlet tidak aktif atau tidak lagi terhubung ke outlet ini.');
            }

            if ($workshopId !== null && $workshopId !== $defaultWorkshopId) {
                throw new DomainException('Workshop tujuan order mengikuti pengaturan default outlet.');
            }

            $workshopId = $defaultWorkshopId;

            $customer = Customer::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $branch->tenant_id)
                ->lockForUpdate()
                ->find($customerId);

            if ($customer === null) {
                throw new DomainException('Pelanggan tidak ditemukan.');
            }

            if (! $customer->hasValidPhone()) {
                throw new DomainException('Nomor HP pelanggan wajib dilengkapi sebelum membuat pesanan, agar invoice dapat dikirim via WhatsApp.');
            }

            $membership = CustomerMembership::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $branch->tenant_id)
                ->where('customer_id', $customer->getKey())
                ->where('status', CustomerMembership::STATUS_ACTIVE)
                ->where('started_at', '<=', now())
                ->where('expired_at', '>', now())
                ->lockForUpdate()
                ->orderByDesc('started_at')
                ->first();

            $memberTier = $membership
                ? MemberTier::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $branch->tenant_id)
                    ->find($membership->member_tier_id)
                : null;

            if ($membership !== null && $memberTier === null) {
                throw new DomainException('Tier membership pelanggan tidak ditemukan.');
            }

            $services = Service::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $branch->tenant_id)
                ->where('is_active', true)
                ->whereIn('id', collect($items)->pluck('service_id')->unique()->all())
                ->with(['branchPrices' => fn ($query) => $query->where('branch_id', $branch->getKey())])
                ->get()
                ->keyBy('id');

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

                $unitPrice = BigDecimal::of($service->priceForBranch($branch));
                $normalizedQuantity = BigDecimal::of($quantity)->toScale(2, RoundingMode::HalfUp);
                $lineSubtotal = $unitPrice->multipliedBy($normalizedQuantity)->toScale(2, RoundingMode::HalfUp);
                $subtotal = $subtotal->plus($lineSubtotal);

                $itemNotes = $item['notes'] ?? null;

                if ($itemNotes !== null && (! is_string($itemNotes) || mb_strlen($itemNotes) > 5000)) {
                    throw new DomainException('Instruksi item maksimal 5.000 karakter.');
                }

                $lines[] = [
                    'service_id' => $service->getKey(),
                    'notes' => filled($itemNotes) ? trim($itemNotes) : null,
                    'service_name' => $service->name,
                    'unit' => $service->unit,
                    'quantity' => (string) $quantity->toScale(2, RoundingMode::HalfUp),
                    'unit_price' => (string) $unitPrice->toScale(2),
                    'subtotal' => (string) $lineSubtotal,
                ];
            }

            $manualDiscount = BigDecimal::of((string) $discount)->toScale(2, RoundingMode::HalfUp);

            if ($manualDiscount->isLessThan(0) || $manualDiscount->isGreaterThan($subtotal)) {
                throw new DomainException('Diskon tidak boleh negatif atau melebihi subtotal.');
            }

            $membershipDiscountPercent = BigDecimal::zero();
            $membershipDiscount = BigDecimal::zero();

            if ($memberTier !== null) {
                $membershipDiscountPercent = BigDecimal::of((string) $memberTier->discount_percent)
                    ->toScale(2, RoundingMode::HalfUp);

                if ($membershipDiscountPercent->isLessThan(0) || $membershipDiscountPercent->isGreaterThan(100)) {
                    throw new DomainException('Persentase diskon membership harus antara 0 dan 100%.');
                }

                $membershipDiscount = $subtotal
                    ->multipliedBy($membershipDiscountPercent)
                    ->dividedBy(100, 2, RoundingMode::HalfUp);
            }

            // A voucher code always wins over automatic promos (no
            // stacking); without one, the best eligible auto-apply promo
            // is resolved inside this transaction (UAT-026).
            $promotion = filled($voucherCode)
                ? $this->resolveOrderPromotion->handle(
                    tenantId: (int) $branch->tenant_id,
                    voucherCode: $voucherCode,
                    subtotal: $subtotal,
                )
                : $this->resolveOrderPromotion->resolveAuto(
                    tenantId: (int) $branch->tenant_id,
                    subtotal: $subtotal,
                    lock: true,
                );

            $promoDiscount = $promotion['discount'] ?? BigDecimal::zero();

            // Points redemption in POS (UAT-025): a reward with a rupiah
            // discount value is exchanged for a discount on this order.
            // Points, stock, and the ledger entry move in this same
            // transaction, so a rejected order never consumes points.
            $pointReward = null;
            $pointDiscount = BigDecimal::zero();

            if ($pointRewardId !== null) {
                $pointReward = PointReward::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $branch->tenant_id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->find($pointRewardId);

                if ($pointReward === null) {
                    throw new DomainException('Hadiah poin tidak tersedia atau tidak aktif.');
                }

                $pointDiscount = BigDecimal::of((string) $pointReward->discount_amount)
                    ->toScale(2, RoundingMode::HalfUp);

                if ($pointDiscount->isLessThanOrEqualTo(0)) {
                    throw new DomainException('Hadiah poin ini tidak memiliki nilai diskon untuk POS.');
                }

                if ((int) $customer->loyalty_points < (int) $pointReward->points_required) {
                    throw new DomainException('Poin pelanggan tidak mencukupi untuk menukarkan hadiah ini.');
                }

                if ($pointReward->stock !== null && (float) $pointReward->stock < 1) {
                    throw new DomainException('Stok hadiah poin sudah habis.');
                }
            }

            // Automatic promo cap (Serasi, 2027-01-02): the membership
            // benefit is kept in full, and the automatic promo only fills
            // the headroom left after the manual, membership, and point
            // discounts, so the total discount never exceeds the subtotal
            // and checkout is never rejected because of a promo the
            // cashier cannot remove. A voucher entered explicitly is not
            // capped; its overflow stays an error the cashier can fix by
            // removing the code.
            if (blank($voucherCode) && $promotion !== null) {
                $headroom = $subtotal
                    ->minus($manualDiscount)
                    ->minus($membershipDiscount)
                    ->minus($pointDiscount);

                if ($headroom->isLessThanOrEqualTo(0)) {
                    $promoDiscount = BigDecimal::zero();
                    $promotion = null;
                } elseif ($promoDiscount->isGreaterThan($headroom)) {
                    $promoDiscount = $headroom->toScale(2, RoundingMode::HalfUp);
                }
            }

            $totalDiscount = $manualDiscount->plus($membershipDiscount)->plus($promoDiscount)->plus($pointDiscount)->toScale(2, RoundingMode::HalfUp);

            if ($totalDiscount->isGreaterThan($subtotal)) {
                throw new DomainException('Total diskon tidak boleh melebihi subtotal.');
            }

            $total = $subtotal->minus($totalDiscount);

            foreach ($lines as &$line) {
                $service = $services->get((int) $line['service_id']);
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

                $line['commission_snapshot'] = (string) $commission->toScale(2, RoundingMode::HalfUp);
            }
            unset($line);

            $orderDate = now();
            $maxHours = $services->max('estimated_hours') ?: $branch->tenant->getDefaultEstimationHours();

            $order = Order::query()->create([
                'tenant_id' => $branch->tenant_id,
                'branch_id' => $branch->getKey(),
                'package_grouping_mode_snapshot' => $branch->package_grouping_mode ?? 'operator',
                'workshop_id' => $workshopId,
                'customer_id' => $customer->getKey(),
                'created_by' => $user->getKey(),
                'invoice_no' => $this->generateInvoiceNumber->handle($branch, $orderDate),
                'order_source' => $source->value,
                'order_date' => $orderDate,
                'due_at' => $dueAt ?? ($maxHours ? $orderDate->copy()->addHours((int) $maxHours) : null),
                'subtotal' => (string) $subtotal,
                'discount' => (string) $totalDiscount,
                'manual_discount' => (string) $manualDiscount,
                'customer_membership_id' => $membership?->getKey(),
                'member_tier_id' => $memberTier?->getKey(),
                'member_tier_name_snapshot' => $memberTier?->name,
                'membership_discount_percent_snapshot' => (string) $membershipDiscountPercent,
                'membership_discount' => (string) $membershipDiscount,
                'total' => (string) $total,
                'promo_id' => ($promotion['promo'] ?? null)?->getKey(),
                'voucher_id' => ($promotion['voucher'] ?? null)?->getKey(),
                'promo_name_snapshot' => ($promotion['promo'] ?? null)?->name,
                'voucher_code_snapshot' => ($promotion['voucher'] ?? null)?->code,
                'promo_discount' => (string) $promoDiscount,
                'point_reward_id' => $pointReward?->getKey(),
                'point_reward_name_snapshot' => $pointReward?->reward_name,
                'points_redeemed' => $pointReward ? (int) $pointReward->points_required : 0,
                'point_discount' => (string) $pointDiscount,
                'notes' => $notes,
            ]);

            $order->forceFill([
                'status' => OrderStatus::Received,
                'payment_status' => $total->isZero() ? PaymentStatus::Paid : PaymentStatus::Unpaid,
                'paid_amount' => '0.00',
            ])->save();

            $orderItems = $order->items()->createMany($lines);

            // Every order keeps one default package unless cashier-side
            // grouping is explicitly submitted for an outlet configured for it.
            $packageGroups ??= [[
                'name' => 'Paket Utama',
                'item_indexes' => array_keys($orderItems->all()),
            ]];

            foreach ($packageGroups as $packageIndex => $packageGroup) {
                $package = OrderPackage::query()->create([
                    'tenant_id' => $branch->tenant_id,
                    'order_id' => $order->getKey(),
                    'created_by' => $user->getKey(),
                    'code' => 'PKG-'.str_pad((string) ($packageIndex + 1), 2, '0', STR_PAD_LEFT),
                    'name' => $packageGroup['name'],
                ]);

                $now = now();
                $itemIds = collect($packageGroup['item_indexes'])
                    ->map(fn (int $index): int => (int) $orderItems[$index]->getKey())
                    ->all();

                DB::table('order_package_items')->insert(
                    array_map(fn (int $itemId): array => [
                        'tenant_id' => $branch->tenant_id,
                        'order_id' => $order->getKey(),
                        'order_package_id' => $package->getKey(),
                        'order_item_id' => $itemId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ], $itemIds),
                );
            }

            if (($promotion['voucher'] ?? null) !== null) {
                $promotion['voucher']->increment('used_count');
            }

            if ($pointReward !== null) {
                $this->consumeRedeemedPoints($customer, $pointReward, $order);
            }

            app(PostOrderRevenue::class)->handle($order);

            OrderStatusLog::query()->create([
                'order_id' => $order->getKey(),
                'user_id' => $user->getKey(),
                'from_status' => null,
                'to_status' => OrderStatus::Received,
            ]);

            $this->activityLogger->recordForAuthorizedActor($user, 'order.created', $order, [
                'invoice_no' => $order->invoice_no,
                'branch_id' => $order->branch_id,
                'workshop_id' => $order->workshop_id,
                'customer_id' => $order->customer_id,
                'order_source' => $order->order_source->value,
                'total' => $order->total,
            ]);

            if ($initialPayment !== null && BigDecimal::of((string) $initialPayment['amount'])->isGreaterThan(0)) {
                $this->recordPayment->handle(
                    order: $order,
                    amount: $initialPayment['amount'],
                    method: $initialPayment['method'],
                    user: $user,
                    reference: $initialPayment['reference'] ?? null,
                    notes: 'Pembayaran awal (DP)',
                );
            }

            return $order->refresh();
        });
    }

    private function consumeRedeemedPoints(Customer $customer, PointReward $pointReward, Order $order): void
    {
        $requiredPoints = (int) $pointReward->points_required;

        // Consume expiring earned points first, same as reward redemption
        // outside POS. Manual legacy points remain after these lots.
        $remainingToConsume = $requiredPoints;
        $lots = DB::table('loyalty_point_lots')
            ->where('tenant_id', $customer->tenant_id)
            ->where('customer_id', $customer->getKey())
            ->where('points_remaining', '>', 0)
            ->where('expires_at', '>', now())
            ->orderBy('expires_at')->orderBy('id')
            ->lockForUpdate()->get();

        foreach ($lots as $lot) {
            if ($remainingToConsume < 1) {
                break;
            }

            $consumed = min($remainingToConsume, (int) $lot->points_remaining);
            DB::table('loyalty_point_lots')->where('id', $lot->id)->update([
                'points_remaining' => (int) $lot->points_remaining - $consumed,
                'updated_at' => now(),
            ]);
            $remainingToConsume -= $consumed;
        }

        $customer->forceFill([
            'loyalty_points' => (int) $customer->loyalty_points - $requiredPoints,
        ])->save();

        if ($pointReward->stock !== null) {
            $pointReward->stock = (float) $pointReward->stock - 1;
            $pointReward->save();
        }

        PointLog::query()->create([
            'tenant_id' => $customer->tenant_id,
            'customer_id' => $customer->getKey(),
            'transaction_id' => $order->getKey(),
            'type' => PointLog::TYPE_REDEEM,
            'points' => $requiredPoints,
            'description' => 'Penukaran hadiah di POS: '.$pointReward->reward_name,
        ]);
    }

    /**
     * @param  list<array{name: string, item_indexes: list<int|string>}>|null  $packages
     * @return list<array{name: string, item_indexes: list<int>}>|null
     */
    private function normalizePackageGroups(?array $packages, int $itemCount, string $mode): ?array
    {
        if ($packages === null) {
            return null;
        }

        if ($mode !== 'cashier') {
            throw new DomainException('Pengelompokan paket di POS tidak aktif untuk outlet ini.');
        }

        if ($packages === [] || count($packages) > 50) {
            throw new DomainException('Order harus memiliki 1 sampai 50 paket produksi.');
        }

        $normalized = [];
        $assignedIndexes = [];

        foreach (array_values($packages) as $package) {
            $name = trim((string) ($package['name'] ?? ''));

            if ($name === '' || mb_strlen($name) > 100) {
                throw new DomainException('Nama setiap paket wajib diisi dan maksimal 100 karakter.');
            }

            $indexes = $package['item_indexes'] ?? [];

            if (! is_array($indexes) || $indexes === []) {
                throw new DomainException('Setiap paket harus memiliki minimal satu item.');
            }

            $indexes = array_map(static function ($index) use ($itemCount): int {
                $validatedIndex = filter_var($index, FILTER_VALIDATE_INT);

                if ($validatedIndex === false || $validatedIndex < 0 || $validatedIndex >= $itemCount) {
                    throw new DomainException('Daftar item paket tidak valid.');
                }

                return $validatedIndex;
            }, $indexes);

            if (count($indexes) !== count(array_unique($indexes))) {
                throw new DomainException('Item yang sama tidak boleh ditambahkan berulang dalam satu paket.');
            }

            if (array_intersect($assignedIndexes, $indexes) !== []) {
                throw new DomainException('Satu item hanya boleh masuk ke satu paket produksi.');
            }

            array_push($assignedIndexes, ...$indexes);
            $normalized[] = ['name' => $name, 'item_indexes' => $indexes];
        }

        $expectedIndexes = range(0, $itemCount - 1);

        if (count($assignedIndexes) !== $itemCount || array_diff($expectedIndexes, $assignedIndexes) !== []) {
            throw new DomainException('Semua item order harus masuk ke salah satu paket produksi.');
        }

        return $normalized;
    }
}
