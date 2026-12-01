<?php

namespace App\Actions\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemProgress;
use App\Models\OrderItemStageAssignment;
use App\Models\ProductionLog;
use App\Models\User;
use App\Services\ActivityLogger;
use DomainException;
use Illuminate\Support\Facades\DB;

class AssignOrderItemStageWorker
{
    public function __construct(
        private OrderActionAuthorization $authorization,
        private ActivityLogger $activityLogger,
    ) {}

    public function handle(
        Order $order,
        int $itemId,
        OrderStatus $stage,
        int $workerId,
        User $user,
        ?string $note = null,
    ): OrderItemStageAssignment {
        $actor = User::query()->find($user->getKey());

        if ($actor === null) {
            throw new DomainException('Akun pengguna tidak ditemukan.');
        }

        $this->authorization->authorizeOrder(
            $actor,
            $order,
            ['tenant_owner', 'branch_manager', 'operator'],
            allowMappedWorkshopAccess: true,
        );

        if (! in_array($stage, [
            OrderStatus::Washing,
            OrderStatus::Drying,
            OrderStatus::Ironing,
            OrderStatus::Packing,
        ], true)) {
            throw new DomainException('Worker hanya dapat ditugaskan pada tahap produksi aktif.');
        }

        if ($actor->role === 'operator' && (int) $actor->getKey() !== $workerId) {
            throw new DomainException('Operator hanya dapat menetapkan dirinya sendiri sebagai petugas.');
        }

        $note = $note !== null ? trim($note) : null;
        $note = $note === '' ? null : $note;

        if ($note !== null && mb_strlen($note) > 500) {
            throw new DomainException('Catatan penugasan maksimal 500 karakter.');
        }

        return DB::transaction(function () use ($order, $itemId, $stage, $workerId, $actor, $note): OrderItemStageAssignment {
            $lockedOrder = Order::query()->withoutGlobalScope('tenant')
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($lockedOrder->status, [OrderStatus::Cancelled, OrderStatus::Completed], true)) {
                throw new DomainException('Order sudah berada pada status akhir.');
            }

            $item = OrderItem::query()->withoutGlobalScope('tenant')
                ->where('order_id', $lockedOrder->getKey())
                ->whereKey($itemId)
                ->lockForUpdate()
                ->first();

            if ($item === null) {
                throw new DomainException('Item tidak ditemukan pada order ini.');
            }

            $progress = OrderItemProgress::query()->withoutGlobalScopes()
                ->where('tenant_id', $lockedOrder->tenant_id)
                ->where('order_id', $lockedOrder->getKey())
                ->where('order_item_id', $item->getKey())
                ->lockForUpdate()
                ->first();

            if ($progress === null || $progress->status !== $stage) {
                throw new DomainException('Penugasan hanya dapat dibuat untuk tahap yang sedang dikerjakan item.');
            }

            $locationIds = $lockedOrder->workshop_id !== null
                ? [$lockedOrder->workshop_id]
                : [$lockedOrder->branch_id];

            if ($actor->role === 'branch_manager' && ! $actor->branches()
                ->whereIn('branches.id', $locationIds)
                ->where('branches.tenant_id', $lockedOrder->tenant_id)
                ->where('branches.is_active', true)
                ->exists()) {
                throw new DomainException('Kepala toko harus memiliki akses ke workshop yang menangani order ini.');
            }

            $worker = User::query()
                ->whereKey($workerId)
                ->where('tenant_id', $lockedOrder->tenant_id)
                ->where('role', 'operator')
                ->where('is_active', true)
                ->whereHas('branches', fn ($query) => $query
                    ->whereIn('branches.id', $locationIds)
                    ->where('branches.tenant_id', $lockedOrder->tenant_id)
                    ->where('branches.is_active', true))
                ->first();

            if ($worker === null) {
                throw new DomainException('Petugas harus aktif dan ditugaskan ke outlet atau workshop yang menangani order ini.');
            }

            $activeAssignment = OrderItemStageAssignment::query()
                ->where('tenant_id', $lockedOrder->tenant_id)
                ->where('order_item_id', $item->getKey())
                ->where('stage', $stage->value)
                ->whereNull('finished_at')
                ->lockForUpdate()
                ->first();

            if ($activeAssignment !== null && (int) $activeAssignment->worker_id === (int) $worker->getKey()) {
                return $activeAssignment;
            }

            $now = now();

            if ($activeAssignment !== null) {
                $activeAssignment->forceFill(['finished_at' => $now])->save();
            }

            $assignment = OrderItemStageAssignment::query()->create([
                'tenant_id' => $lockedOrder->tenant_id,
                'order_id' => $lockedOrder->getKey(),
                'order_item_id' => $item->getKey(),
                'stage' => $stage->value,
                'worker_id' => $worker->getKey(),
                'worker_name_snapshot' => $worker->name,
                'assigned_by' => $actor->getKey(),
                'assigned_by_name_snapshot' => $actor->name,
                'started_at' => $now,
                'note' => $note,
            ]);

            $productionStage = match ($stage) {
                OrderStatus::Washing => 'washer',
                OrderStatus::Drying => 'dryer',
                OrderStatus::Ironing => 'ironing',
                OrderStatus::Packing => 'packing',
                default => null,
            };

            if ($productionStage !== null) {
                ProductionLog::query()
                    ->where('tenant_id', $lockedOrder->tenant_id)
                    ->where('order_id', $lockedOrder->getKey())
                    ->where('order_item_id', $item->getKey())
                    ->where('stage', $productionStage)
                    ->whereNull('finished_at')
                    ->update([
                        'worker_id' => $worker->getKey(),
                        'updated_at' => $now,
                    ]);
            }

            $this->activityLogger->recordForAuthorizedActor($actor, 'order.item_stage_worker_assigned', $lockedOrder, [
                'order_item_id' => $item->getKey(),
                'stage' => $stage->value,
                'worker_id' => $worker->getKey(),
                'worker_name' => $worker->name,
                'previous_assignment_id' => $activeAssignment?->getKey(),
            ]);

            return $assignment;
        });
    }
}
