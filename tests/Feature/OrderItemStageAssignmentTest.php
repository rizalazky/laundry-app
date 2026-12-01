<?php

namespace Tests\Feature;

use App\Actions\Orders\AssignOrderItemStageWorker;
use App\Actions\Orders\ChangeOrderItemsStatus;
use App\Actions\Orders\CreateOrder;
use App\Enums\OrderStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItemStageAssignment;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderItemStageAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private User $owner;

    private User $workerA;

    private User $workerB;

    private Customer $customer;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'ASN']);
        $this->owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        $this->workerA = User::factory()->for($this->tenant)->withRole('operator')->create(['name' => 'Worker A']);
        $this->workerB = User::factory()->for($this->tenant)->withRole('operator')->create(['name' => 'Worker B']);
        $this->workerA->branches()->attach($this->branch);
        $this->workerB->branches()->attach($this->branch);
        $this->customer = Customer::factory()->for($this->tenant)->create();
        $this->service = Service::factory()->for($this->tenant)->create([
            'name' => 'Cuci Kiloan',
            'price' => 7000,
            'estimated_hours' => 24,
        ]);
    }

    private function createOrder(): Order
    {
        return app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->owner,
            customerId: $this->customer->getKey(),
            items: [['service_id' => $this->service->getKey(), 'quantity' => 2]],
        );
    }

    public function test_worker_can_change_between_stages_and_assignment_history_is_preserved(): void
    {
        $order = $this->createOrder();
        $item = $order->items()->sole();

        app(ChangeOrderItemsStatus::class)->handle(
            order: $order,
            to: OrderStatus::Washing,
            user: $this->owner,
        );

        $assign = app(AssignOrderItemStageWorker::class);
        $washing = $assign->handle(
            order: $order->fresh(),
            itemId: (int) $item->getKey(),
            stage: OrderStatus::Washing,
            workerId: (int) $this->workerA->getKey(),
            user: $this->owner,
            note: 'Cuci terpisah',
        );

        $this->assertSame('Worker A', $washing->worker_name_snapshot);
        $this->assertNull($washing->finished_at);
        $this->assertDatabaseHas('production_logs', [
            'order_item_id' => $item->id,
            'stage' => 'washer',
            'worker_id' => $this->workerA->id,
            'finished_at' => null,
        ]);

        app(ChangeOrderItemsStatus::class)->handle(
            order: $order->fresh(),
            to: OrderStatus::Drying,
            user: $this->owner,
            itemId: (int) $item->getKey(),
        );

        $this->assertNotNull($washing->fresh()->finished_at);

        $drying = $assign->handle(
            order: $order->fresh(),
            itemId: (int) $item->getKey(),
            stage: OrderStatus::Drying,
            workerId: (int) $this->workerB->getKey(),
            user: $this->owner,
        );

        $this->assertSame('Worker B', $drying->worker_name_snapshot);
        $this->assertDatabaseHas('production_logs', [
            'order_item_id' => $item->id,
            'stage' => 'dryer',
            'worker_id' => $this->workerB->id,
            'finished_at' => null,
        ]);
        $this->assertSame(2, OrderItemStageAssignment::query()->where('order_item_id', $item->id)->count());
        $this->assertSame(1, OrderItemStageAssignment::query()
            ->where('order_item_id', $item->id)
            ->whereNull('finished_at')
            ->count());
    }

    public function test_reassignment_closes_previous_active_assignment_without_losing_history(): void
    {
        $order = $this->createOrder();
        $item = $order->items()->sole();

        app(ChangeOrderItemsStatus::class)->handle(
            order: $order,
            to: OrderStatus::Washing,
            user: $this->owner,
        );

        $assign = app(AssignOrderItemStageWorker::class);
        $first = $assign->handle(
            order: $order,
            itemId: (int) $item->getKey(),
            stage: OrderStatus::Washing,
            workerId: (int) $this->workerA->getKey(),
            user: $this->owner,
        );

        $second = $assign->handle(
            order: $order->fresh(),
            itemId: (int) $item->getKey(),
            stage: OrderStatus::Washing,
            workerId: (int) $this->workerB->getKey(),
            user: $this->owner,
        );

        $this->assertNotNull($first->fresh()->finished_at);
        $this->assertSame('Worker B', $second->worker_name_snapshot);
        $this->assertDatabaseHas('production_logs', [
            'order_item_id' => $item->id,
            'stage' => 'washer',
            'worker_id' => $this->workerB->id,
            'finished_at' => null,
        ]);
        $this->assertSame(2, OrderItemStageAssignment::query()->count());
        $this->assertSame(1, OrderItemStageAssignment::query()->whereNull('finished_at')->count());

        $sameWorker = $assign->handle(
            order: $order->fresh(),
            itemId: (int) $item->getKey(),
            stage: OrderStatus::Washing,
            workerId: (int) $this->workerB->getKey(),
            user: $this->owner,
        );

        $this->assertSame($second->id, $sameWorker->id);
        $this->assertSame(2, OrderItemStageAssignment::query()->count());
    }

    public function test_assignment_rejects_workers_outside_the_order_location_and_tenant(): void
    {
        $order = $this->createOrder();
        $item = $order->items()->sole();

        app(ChangeOrderItemsStatus::class)->handle(
            order: $order,
            to: OrderStatus::Washing,
            user: $this->owner,
        );

        $otherBranch = Branch::factory()->for($this->tenant)->create(['code' => 'OUT']);
        $outsider = User::factory()->for($this->tenant)->withRole('operator')->create();
        $outsider->branches()->attach($otherBranch);

        $this->expectException(DomainException::class);

        app(AssignOrderItemStageWorker::class)->handle(
            order: $order,
            itemId: (int) $item->getKey(),
            stage: OrderStatus::Washing,
            workerId: (int) $outsider->getKey(),
            user: $this->owner,
        );
    }

    public function test_operator_can_only_assign_themselves(): void
    {
        $order = $this->createOrder();
        $item = $order->items()->sole();

        app(ChangeOrderItemsStatus::class)->handle(
            order: $order,
            to: OrderStatus::Washing,
            user: $this->owner,
        );

        $this->expectException(DomainException::class);

        app(AssignOrderItemStageWorker::class)->handle(
            order: $order,
            itemId: (int) $item->getKey(),
            stage: OrderStatus::Washing,
            workerId: (int) $this->workerB->getKey(),
            user: $this->workerA,
        );
    }
}
