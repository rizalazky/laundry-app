<?php

namespace App\Actions\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemProgress;
use App\Models\OrderItemStatusLog;
use App\Models\OrderItemStageAssignment;
use App\Models\ProductionLog;
use App\Models\User;
use App\Services\ActivityLogger;
use DomainException;
use Illuminate\Support\Facades\DB;

class ChangeOrderItemsStatus
{
    public function __construct(
        private OrderActionAuthorization $authorization,
        private ActivityLogger $activityLogger,
    ) {}

    /**
     * @return array{
     *   updated: int,
     *   skipped: list<array{item_id: int, service_name: string, reason: string}>,
     *   order_status: OrderStatus,
     *   aggregate_changed: bool
     * }
     */
    public function handle(
        Order $order,
        OrderStatus $to,
        User $user,
        ?int $itemId = null,
        ?string $note = null,
        ?int $workerId = null,
        ?string $machineCode = null,
    ): array {
        $actor = User::query()->find($user->getKey());

        if ($actor === null) {
            throw new DomainException('Akun pengguna tidak ditemukan.');
        }

        $this->authorization->authorizeOrder(
            $actor,
            $order,
            ['tenant_owner', 'branch_manager', 'cashier', 'operator'],
            allowMappedWorkshopAccess: true,
        );

        if (! in_array($to, [
            OrderStatus::Washing,
            OrderStatus::Drying,
            OrderStatus::Ironing,
            OrderStatus::Packing,
            OrderStatus::Ready,
            OrderStatus::Completed,
        ], true)) {
            throw new DomainException('Status tersebut bukan tahap produksi item.');
        }

        if (! $to->canBeSetByRole($actor->role)) {
            throw new DomainException('Peran Anda tidak diizinkan mengubah status ke "'.$to->label().'".');
        }

        $note = $note !== null ? trim($note) : null;
        $note = $note === '' ? null : $note;

        if ($note !== null && mb_strlen($note) > 500) {
            throw new DomainException('Catatan maksimal 500 karakter.');
        }

        $machineCode = $machineCode !== null ? trim($machineCode) : null;
        $machineCode = $machineCode === '' ? null : $machineCode;

        if ($machineCode !== null && mb_strlen($machineCode) > 50) {
            throw new DomainException('Kode mesin maksimal 50 karakter.');
        }

        return DB::transaction(function () use ($order, $to, $actor, $itemId, $note, $workerId, $machineCode): array {
            $lockedOrder = Order::query()->withoutGlobalScope('tenant')
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->status === OrderStatus::Cancelled || $lockedOrder->status === OrderStatus::Completed) {
                throw new DomainException('Order sudah berada pada status akhir.');
            }

            $allItems = OrderItem::query()->withoutGlobalScope('tenant')
                ->where('order_id', $lockedOrder->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($allItems->isEmpty()) {
                // Preserve the legacy order-only production flow for historical
                // or manually created orders that have no item rows.
                $updatedOrder = app(ChangeOrderStatus::class)->handle(
                    order: $lockedOrder,
                    to: $to,
                    user: $actor,
                    note: $note,
                    workerId: $workerId,
                    machineCode: $machineCode,
                );

                return [
                    'updated' => 0,
                    'skipped' => [],
                    'order_status' => $updatedOrder->status,
                    'aggregate_changed' => $updatedOrder->status !== $lockedOrder->status,
                ];
            }

            if ($itemId !== null && ! $allItems->contains(fn (OrderItem $item): bool => (int) $item->getKey() === $itemId)) {
                throw new DomainException('Item tidak ditemukan pada order ini.');
            }

            if ($workerId !== null) {
                $locationIds = $lockedOrder->workshop_id !== null
                    ? [$lockedOrder->workshop_id]
                    : [$lockedOrder->branch_id];

                $workerIsAssigned = User::query()
                    ->whereKey($workerId)
                    ->where('tenant_id', $lockedOrder->tenant_id)
                    ->where('role', 'operator')
                    ->where('is_active', true)
                    ->whereHas('branches', fn ($query) => $query
                        ->whereIn('branches.id', $locationIds)
                        ->where('branches.tenant_id', $lockedOrder->tenant_id)
                        ->where('branches.is_active', true))
                    ->exists();

                if (! $workerIsAssigned) {
                    throw new DomainException('Petugas produksi harus aktif dan ditugaskan ke outlet atau workshop yang menangani order ini.');
                }
            }

            // Ensure every item has a current state, including items outside an
            // individual exception update. The aggregate must never omit them.
            $progressByItem = collect();

            foreach ($allItems as $item) {
                $progress = OrderItemProgress::query()->withoutGlobalScopes()->firstOrCreate(
                    ['order_item_id' => $item->getKey()],
                    [
                        'tenant_id' => $lockedOrder->tenant_id,
                        'order_id' => $lockedOrder->getKey(),
                        'status' => $lockedOrder->status,
                    ],
                );

                $progressByItem->put($item->getKey(), $progress);
            }

            $items = $itemId === null
                ? $allItems
                : $allItems->filter(fn (OrderItem $item): bool => (int) $item->getKey() === $itemId)->values();

            $allProgress = OrderItemProgress::query()->withoutGlobalScopes()
                ->where('tenant_id', $lockedOrder->tenant_id)
                ->where('order_id', $lockedOrder->getKey())
                ->lockForUpdate()
                ->get();

            if ($to === OrderStatus::Completed) {
                $notReady = $allProgress->first(
                    fn (OrderItemProgress $progress): bool => ! in_array(
                        $progress->status,
                        [OrderStatus::Ready, OrderStatus::Completed],
                        true,
                    ),
                );

                if ($notReady !== null) {
                    throw new DomainException('Semua item harus Siap Diambil sebelum order dapat diselesaikan.');
                }
            }

            $updated = 0;
            $updatedItemIds = [];
            $skipped = [];
            $transitionedAt = now();

            foreach ($items as $item) {
                /** @var OrderItemProgress $progress */
                $progress = $progressByItem->get($item->getKey());
                $from = $progress->status;

                if (! $from->canMoveTo($to)) {
                    $skipped[] = [
                        'item_id' => (int) $item->getKey(),
                        'service_name' => $item->service_name,
                        'reason' => $from === $to || $this->rank($from) > $this->rank($to)
                            ? 'Item sudah berada pada tahap ini atau lebih lanjut.'
                            : 'Transisi tahap tidak valid.',
                    ];

                    continue;
                }

                if ($to === OrderStatus::Completed && $from !== OrderStatus::Ready) {
                    $skipped[] = [
                        'item_id' => (int) $item->getKey(),
                        'service_name' => $item->service_name,
                        'reason' => 'Item harus Siap Diambil sebelum diselesaikan.',
                    ];

                    continue;
                }

                $progress->forceFill(['status' => $to])->save();

                OrderItemStatusLog::query()->create([
                    'tenant_id' => $lockedOrder->tenant_id,
                    'order_id' => $lockedOrder->getKey(),
                    'order_item_id' => $item->getKey(),
                    'user_id' => $actor->getKey(),
                    'from_status' => $from,
                    'to_status' => $to,
                    'note' => $note,
                ]);

                ProductionLog::query()
                    ->where('tenant_id', $lockedOrder->tenant_id)
                    ->where('order_id', $lockedOrder->getKey())
                    ->where('order_item_id', $item->getKey())
                    ->whereNull('finished_at')
                    ->lockForUpdate()
                    ->update(['finished_at' => $transitionedAt, 'updated_at' => $transitionedAt]);

                OrderItemStageAssignment::query()
                    ->where('tenant_id', $lockedOrder->tenant_id)
                    ->where('order_id', $lockedOrder->getKey())
                    ->where('order_item_id', $item->getKey())
                    ->whereNull('finished_at')
                    ->lockForUpdate()
                    ->update(['finished_at' => $transitionedAt, 'updated_at' => $transitionedAt]);

                $stage = $this->productionStageFor($to);

                if ($stage !== null) {
                    ProductionLog::query()->create([
                        'tenant_id' => $lockedOrder->tenant_id,
                        'order_id' => $lockedOrder->getKey(),
                        'order_item_id' => $item->getKey(),
                        'stage' => $stage,
                        'worker_id' => $workerId,
                        'machine_code' => $machineCode,
                        'started_at' => $transitionedAt,
                    ]);
                }

                $updated++;
                $updatedItemIds[] = (int) $item->getKey();
            }

            if ($updated === 0) {
                return [
                    'updated' => 0,
                    'skipped' => $skipped,
                    'order_status' => $lockedOrder->status,
                    'aggregate_changed' => false,
                ];
            }

            $allProgress = OrderItemProgress::query()->withoutGlobalScopes()
                ->where('tenant_id', $lockedOrder->tenant_id)
                ->where('order_id', $lockedOrder->getKey())
                ->lockForUpdate()
                ->get();

            $aggregate = $this->aggregateStatus($allProgress->pluck('status')->all());
            $aggregateChanged = $aggregate !== $lockedOrder->status;

            if ($aggregateChanged) {
                if (! $lockedOrder->status->canMoveTo($aggregate)) {
                    throw new DomainException('Status agregat item tidak konsisten dengan status order saat ini.');
                }

                app(ChangeOrderStatus::class)->handle(
                    order: $lockedOrder,
                    to: $aggregate,
                    user: $actor,
                    note: $note,
                    workerId: $workerId,
                    machineCode: $machineCode,
                );
            }

            $this->activityLogger->recordForAuthorizedActor($actor, $itemId === null ? 'order.items_status_bulk_changed' : 'order.item_status_changed', $lockedOrder, [
                'target_status' => $to->value,
                'updated_count' => $updated,
                'skipped_count' => count($skipped),
                'updated_item_ids' => $updatedItemIds,
                'skipped_items' => $skipped,
                'aggregate_status' => $aggregate->value,
            ]);

            return [
                'updated' => $updated,
                'skipped' => $skipped,
                'order_status' => $aggregate,
                'aggregate_changed' => $aggregateChanged,
            ];
        });
    }

    /** @param list<OrderStatus> $statuses */
    private function aggregateStatus(array $statuses): OrderStatus
    {
        if ($statuses === []) {
            throw new DomainException('Order belum memiliki item.');
        }

        if (collect($statuses)->every(fn (OrderStatus $status): bool => $status === OrderStatus::Completed)) {
            return OrderStatus::Completed;
        }

        if (collect($statuses)->every(
            fn (OrderStatus $status): bool => in_array($status, [OrderStatus::Ready, OrderStatus::Completed], true),
        )) {
            return OrderStatus::Ready;
        }

        return collect($statuses)->sortBy(fn (OrderStatus $status): int => $this->rank($status))->first();
    }

    private function rank(OrderStatus $status): int
    {
        return match ($status) {
            OrderStatus::Received => 0,
            OrderStatus::Washing => 1,
            OrderStatus::Drying => 2,
            OrderStatus::Ironing => 3,
            OrderStatus::Packing => 4,
            OrderStatus::Ready => 5,
            OrderStatus::Completed => 6,
            OrderStatus::Cancelled => 7,
        };
    }

    private function productionStageFor(OrderStatus $status): ?string
    {
        return match ($status) {
            OrderStatus::Washing => 'washer',
            OrderStatus::Drying => 'dryer',
            OrderStatus::Ironing => 'ironing',
            OrderStatus::Packing => 'packing',
            default => null,
        };
    }
}
