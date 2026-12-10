<?php

namespace App\Actions\Orders;

use App\Enums\CourierTaskStatus;
use App\Enums\CourierTaskType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\CourierTask;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemProgress;
use App\Models\OrderItemStatusLog;
use App\Models\OrderItemStageAssignment;
use App\Models\OrderPackage;
use App\Models\OrderPackageHandover;
use App\Models\ProductionLog;
use App\Models\User;
use App\Services\ActivityLogger;
use DomainException;
use Illuminate\Support\Facades\DB;

class CompleteOrderPackageHandover
{
    public function __construct(
        private OrderActionAuthorization $authorization,
        private ActivityLogger $activityLogger,
    ) {}

    /** @return array{updated: int, order_completed: bool, order_status: OrderStatus} */
    public function handle(Order $order, OrderPackage $package, User $user): array
    {
        $actor = User::query()->find($user->getKey());

        if ($actor === null || ! $actor->hasPermissionTo('orders.handover')) {
            throw new DomainException('Anda tidak memiliki izin untuk menyerahkan pesanan kepada pelanggan.');
        }

        $this->authorization->authorizeOrder($actor, $order, ['tenant_owner', 'branch_manager', 'cashier']);

        return DB::transaction(function () use ($order, $package, $actor): array {
            $lockedOrder = Order::query()->withoutGlobalScope('tenant')
                ->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (in_array($lockedOrder->status, [OrderStatus::Cancelled, OrderStatus::Completed], true)) {
                throw new DomainException('Order sudah berada pada status akhir.');
            }

            $lockedPackage = OrderPackage::query()
                ->where('tenant_id', $lockedOrder->tenant_id)
                ->where('order_id', $lockedOrder->getKey())
                ->lockForUpdate()
                ->findOrFail($package->getKey());

            if ($lockedPackage->handed_over_at !== null) {
                throw new DomainException('Paket ini sudah pernah diserahkan kepada pelanggan.');
            }

            if ($lockedOrder->payment_status !== PaymentStatus::Paid) {
                throw new DomainException('Order belum lunas. Selesaikan pembayaran sebelum menyerahkan cucian.');
            }

            $deliveryTasks = CourierTask::query()
                ->where('tenant_id', $lockedOrder->tenant_id)
                ->where('order_id', $lockedOrder->getKey())
                ->where('task_type', CourierTaskType::Delivery->value)
                ->lockForUpdate()->get(['id', 'status']);

            if ($deliveryTasks->contains(fn (CourierTask $task): bool => $task->status !== CourierTaskStatus::Completed)) {
                throw new DomainException('Tugas delivery harus diselesaikan sebelum order ditandai selesai.');
            }

            $packageItemIds = $lockedPackage->items()->pluck('order_items.id');
            $items = OrderItem::query()->withoutGlobalScope('tenant')
                ->where('order_id', $lockedOrder->getKey())
                ->whereIn('id', $packageItemIds)
                ->orderBy('id')->lockForUpdate()->get();

            if ($items->isEmpty()) {
                throw new DomainException('Paket tidak memiliki item untuk diserahkan.');
            }

            $progressByItem = collect();
            foreach ($items as $item) {
                $progress = OrderItemProgress::query()->withoutGlobalScopes()
                    ->where('tenant_id', $lockedOrder->tenant_id)
                    ->where('order_id', $lockedOrder->getKey())
                    ->where('order_item_id', $item->getKey())
                    ->lockForUpdate()->first();

                if ($progress === null || $progress->status !== OrderStatus::Ready) {
                    throw new DomainException('Seluruh item dalam paket harus berstatus Siap Diambil.');
                }

                $progressByItem->put($item->getKey(), $progress);
            }

            $handedOverAt = now();
            $itemSnapshots = [];

            foreach ($items as $item) {
                $progressByItem->get($item->getKey())
                    ->forceFill(['status' => OrderStatus::Completed])->save();

                OrderItemStatusLog::query()->create([
                    'tenant_id' => $lockedOrder->tenant_id,
                    'order_id' => $lockedOrder->getKey(),
                    'order_item_id' => $item->getKey(),
                    'user_id' => $actor->getKey(),
                    'from_status' => OrderStatus::Ready,
                    'to_status' => OrderStatus::Completed,
                    'note' => 'Paket '.$lockedPackage->code.' diserahkan kepada pelanggan.',
                ]);

                ProductionLog::query()
                    ->where('tenant_id', $lockedOrder->tenant_id)
                    ->where('order_id', $lockedOrder->getKey())
                    ->where('order_item_id', $item->getKey())
                    ->whereNull('finished_at')
                    ->lockForUpdate()
                    ->update(['finished_at' => $handedOverAt, 'updated_at' => $handedOverAt]);

                OrderItemStageAssignment::query()
                    ->where('tenant_id', $lockedOrder->tenant_id)
                    ->where('order_id', $lockedOrder->getKey())
                    ->where('order_item_id', $item->getKey())
                    ->whereNull('finished_at')->lockForUpdate()
                    ->update(['finished_at' => $handedOverAt, 'updated_at' => $handedOverAt]);

                $itemSnapshots[] = [
                    'order_item_id' => (int) $item->getKey(),
                    'service_name' => $item->service_name,
                    'quantity' => (string) $item->quantity,
                    'unit' => $item->unit->value,
                    'notes' => $item->notes,
                ];
            }

            $handover = OrderPackageHandover::query()->create([
                'tenant_id' => $lockedOrder->tenant_id,
                'order_id' => $lockedOrder->getKey(),
                'order_package_id' => $lockedPackage->getKey(),
                'handed_over_by' => $actor->getKey(),
                'handed_over_at' => $handedOverAt,
                'items_snapshot' => $itemSnapshots,
            ]);

            DB::table('order_package_handover_items')->insert($items->map(fn (OrderItem $item): array => [
                'tenant_id' => $lockedOrder->tenant_id,
                'order_id' => $lockedOrder->getKey(),
                'order_package_handover_id' => $handover->getKey(),
                'order_item_id' => $item->getKey(),
                'created_at' => $handedOverAt,
                'updated_at' => $handedOverAt,
            ])->all());

            $lockedPackage->forceFill([
                'handed_over_at' => $handedOverAt,
                'handed_over_by' => $actor->getKey(),
            ])->save();

            $allItemIds = OrderItem::query()->withoutGlobalScope('tenant')
                ->where('order_id', $lockedOrder->getKey())->pluck('id');
            $allProgress = OrderItemProgress::query()->withoutGlobalScopes()
                ->where('tenant_id', $lockedOrder->tenant_id)
                ->where('order_id', $lockedOrder->getKey())
                ->whereIn('order_item_id', $allItemIds)->get();

            $orderCompleted = $allItemIds->isNotEmpty()
                && $allProgress->count() === $allItemIds->count()
                && $allProgress->every(fn (OrderItemProgress $progress): bool => $progress->status === OrderStatus::Completed);

            if ($orderCompleted) {
                app(ChangeOrderStatus::class)->handle(
                    order: $lockedOrder,
                    to: OrderStatus::Completed,
                    user: $actor,
                    note: 'Seluruh paket telah diserahkan kepada pelanggan.',
                );
            }

            $this->activityLogger->recordForAuthorizedActor($actor, 'order.package_handed_over', $lockedOrder, [
                'package_id' => $lockedPackage->getKey(),
                'package_code' => $lockedPackage->code,
                'handed_over_at' => $handedOverAt->toIso8601String(),
                'item_ids' => $items->modelKeys(),
                'order_completed' => $orderCompleted,
            ]);

            return [
                'updated' => $items->count(),
                'order_completed' => $orderCompleted,
                'order_status' => $orderCompleted ? OrderStatus::Completed : $lockedOrder->fresh()->status,
            ];
        });
    }
}
