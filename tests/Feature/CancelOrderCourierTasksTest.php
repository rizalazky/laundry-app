<?php

namespace Tests\Feature;

use App\Actions\CourierTasks\UpdateCourierTaskStatus;
use App\Actions\Orders\ChangeOrderStatus;
use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\ManageOrderCancellationRequest;
use App\Enums\CodDepositStatus;
use App\Enums\CourierTaskStatus;
use App\Enums\CourierTaskType;
use App\Enums\OrderStatus;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\CourierTask;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Serasi's decision (2027-01-02): courier tasks that are still pending
 * (Assigned, including scheduled ones) on a cancelled order are cancelled
 * automatically, with who/why recorded, on every cancellation path.
 * Tasks already in progress or completed are not silently changed, but the
 * courier may no longer start or complete a task whose order is cancelled.
 * A pending COD deposit keeps blocking order cancellation.
 */
class CancelOrderCourierTasksTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private User $owner;

    private User $cashier;

    private User $courier;

    private Customer $customer;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'PUSAT']);
        $this->owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        $this->cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $this->cashier->branches()->attach($this->branch);
        $this->courier = User::factory()->for($this->tenant)->withRole('courier')->create();
        $this->courier->branches()->attach($this->branch);
        $this->customer = Customer::factory()->for($this->tenant)->create();
        $this->service = Service::factory()->for($this->tenant)->create();

        $this->grant($this->cashier, 'orders.cancel.request');
        $this->grant($this->courier, 'courier_tasks.update');
    }

    private function grant(User $user, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'Pesanan'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $this->tenant->id,
            'role' => $user->role,
            'permission_id' => $permission->id,
        ]);
    }

    private function makeOrder(): Order
    {
        return app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
        );
    }

    private function makeTask(Order $order, CourierTaskStatus $status, array $extra = []): CourierTask
    {
        return CourierTask::query()->create([
            'tenant_id' => $this->tenant->id,
            'order_id' => $order->id,
            'courier_id' => $this->courier->id,
            'created_by' => $this->owner->id,
            'task_type' => CourierTaskType::Pickup,
            'address' => 'Jl. Mawar No. 10',
            'status' => $status,
            ...$extra,
        ]);
    }

    private function assertAutoCancelled(CourierTask $task, User $actor, string $orderReason): void
    {
        $fresh = $task->fresh();

        $this->assertSame(CourierTaskStatus::Cancelled, $fresh->status);
        $this->assertSame($actor->id, $fresh->cancelled_by);
        $this->assertNotNull($fresh->cancelled_at);
        $this->assertStringContainsString('Order dibatalkan', (string) $fresh->cancel_reason);
        $this->assertStringContainsString($orderReason, (string) $fresh->cancel_reason);
    }

    public function test_approving_a_cancellation_request_auto_cancels_pending_courier_tasks(): void
    {
        $order = $this->makeOrder();
        $pickup = $this->makeTask($order, CourierTaskStatus::Assigned);
        $scheduled = $this->makeTask($order, CourierTaskStatus::Assigned, [
            'task_type' => CourierTaskType::Delivery,
            'scheduled_at' => now()->addDay(),
        ]);

        $request = app(ManageOrderCancellationRequest::class)->request(
            $order,
            'Pelanggan berubah pikiran.',
            $this->cashier,
        );
        app(ManageOrderCancellationRequest::class)->approve($request, $this->owner);

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertAutoCancelled($pickup, $this->owner, 'Pelanggan berubah pikiran.');
        $this->assertAutoCancelled($scheduled, $this->owner, 'Pelanggan berubah pikiran.');

        $this->assertSame(2, ActivityLog::query()
            ->where('action', 'courier_task.cancelled')
            ->where('user_id', $this->owner->id)
            ->count());
    }

    public function test_owner_direct_cancel_auto_cancels_pending_courier_tasks(): void
    {
        $order = $this->makeOrder();
        $task = $this->makeTask($order, CourierTaskStatus::Assigned);

        app(ChangeOrderStatus::class)->handle(
            $order,
            OrderStatus::Cancelled,
            $this->owner,
            'Salah input order, dibuat ulang.',
        );

        $this->assertAutoCancelled($task, $this->owner, 'Salah input order, dibuat ulang.');
    }

    public function test_manager_direct_cancel_auto_cancels_pending_courier_tasks(): void
    {
        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch);
        $this->grant($manager, 'orders.cancel');

        $order = $this->makeOrder();
        $task = $this->makeTask($order, CourierTaskStatus::Assigned);

        app(ChangeOrderStatus::class)->handle(
            $order,
            OrderStatus::Cancelled,
            $manager,
            'Pelanggan meminta batal via telepon.',
        );

        $this->assertAutoCancelled($task, $manager, 'Pelanggan meminta batal via telepon.');
    }

    public function test_courier_cannot_start_a_task_whose_order_is_cancelled(): void
    {
        $order = $this->makeOrder();
        $task = $this->makeTask($order, CourierTaskStatus::Assigned);

        app(ChangeOrderStatus::class)->handle(
            $order,
            OrderStatus::Cancelled,
            $this->owner,
            'Pelanggan berubah pikiran.',
        );

        try {
            app(UpdateCourierTaskStatus::class)->handle($task->fresh(), CourierTaskStatus::InProgress, $this->courier);
            $this->fail('Courier should not start a task of a cancelled order.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Order sudah dibatalkan', $exception->getMessage());
        }

        $this->assertSame(CourierTaskStatus::Cancelled, $task->fresh()->status);
        $this->assertNull($task->fresh()->started_at);
    }

    public function test_in_progress_task_is_not_changed_but_courier_cannot_complete_it_after_order_cancel(): void
    {
        $order = $this->makeOrder();
        $task = $this->makeTask($order, CourierTaskStatus::InProgress, [
            'started_at' => now()->subMinutes(10),
        ]);

        app(ChangeOrderStatus::class)->handle(
            $order,
            OrderStatus::Cancelled,
            $this->owner,
            'Pelanggan berubah pikiran.',
        );

        // Not silently changed: still in progress, no cancellation recorded.
        $fresh = $task->fresh();
        $this->assertSame(CourierTaskStatus::InProgress, $fresh->status);
        $this->assertNull($fresh->cancelled_by);
        $this->assertNull($fresh->cancelled_at);
        $this->assertNull($fresh->cancel_reason);

        try {
            app(UpdateCourierTaskStatus::class)->handle($fresh, CourierTaskStatus::Completed, $this->courier, 'Penerima Tes');
            $this->fail('Courier should not complete a task of a cancelled order.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Order sudah dibatalkan', $exception->getMessage());
        }

        $this->assertSame(CourierTaskStatus::InProgress, $task->fresh()->status);
        $this->assertNull($task->fresh()->completed_at);

        // The guard must not block cancelling the task itself.
        $cancelled = app(UpdateCourierTaskStatus::class)->handle($task->fresh(), CourierTaskStatus::Cancelled, $this->owner);
        $this->assertSame(CourierTaskStatus::Cancelled, $cancelled->status);
        $this->assertSame($this->owner->id, $cancelled->cancelled_by);
        $this->assertNotNull($cancelled->cancelled_at);
    }

    public function test_completed_task_is_not_changed_when_order_is_cancelled(): void
    {
        $order = $this->makeOrder();
        $completedAt = now()->subHour();
        $task = $this->makeTask($order, CourierTaskStatus::Completed, [
            'started_at' => now()->subHours(2),
            'completed_at' => $completedAt,
            'recipient_name' => 'Penerima Tes',
        ]);

        app(ChangeOrderStatus::class)->handle(
            $order,
            OrderStatus::Cancelled,
            $this->owner,
            'Pelanggan berubah pikiran.',
        );

        $fresh = $task->fresh();
        $this->assertSame(CourierTaskStatus::Completed, $fresh->status);
        $this->assertSame($completedAt->format('Y-m-d H:i:s'), $fresh->completed_at->format('Y-m-d H:i:s'));
        $this->assertNull($fresh->cancelled_by);
        $this->assertNull($fresh->cancelled_at);
        $this->assertNull($fresh->cancel_reason);
    }

    public function test_pending_cod_deposit_still_blocks_order_cancellation(): void
    {
        $order = $this->makeOrder();
        $this->makeTask($order, CourierTaskStatus::Completed, [
            'task_type' => CourierTaskType::Delivery,
            'completed_at' => now()->subHour(),
            'cod_amount' => '10000.00',
            'cod_balance_due' => '10000.00',
            'cod_deposit_status' => CodDepositStatus::Pending,
        ]);
        $pending = $this->makeTask($order, CourierTaskStatus::Assigned);

        try {
            app(ChangeOrderStatus::class)->handle(
                $order,
                OrderStatus::Cancelled,
                $this->owner,
                'Pelanggan berubah pikiran.',
            );
            $this->fail('Pending COD deposit should keep blocking cancellation.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('setoran COD', $exception->getMessage());
        }

        $this->assertSame(OrderStatus::Received, $order->fresh()->status);
        $this->assertSame(CourierTaskStatus::Assigned, $pending->fresh()->status);
    }
}
