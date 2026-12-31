<?php

namespace Tests\Feature;

use App\Actions\CourierTasks\CreateCourierTask;
use App\Actions\CourierTasks\UpdateCourierTaskStatus;
use App\Actions\Orders\ChangeOrderStatus;
use App\Enums\CourierTaskStatus;
use App\Enums\CourierTaskType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Branch;
use App\Models\CourierTask;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CourierTaskTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_assign_pickup_to_a_courier_assigned_to_the_order_branch(): void
    {
        [$tenant, $branch, $customer, $order, $owner, $courier] = $this->business();

        $task = app(CreateCourierTask::class)->handle(
            order: $order,
            type: CourierTaskType::Pickup,
            address: 'Jl. Mawar No. 10',
            courierId: (int) $courier->id,
            user: $owner,
        );

        $this->assertSame($tenant->id, $task->tenant_id);
        $this->assertSame($order->id, $task->order_id);
        $this->assertSame($courier->id, $task->courier_id);
        $this->assertSame(CourierTaskStatus::Assigned, $task->status);
        $this->assertSame('Jl. Mawar No. 10', $task->address);
    }

    public function test_delivery_can_only_be_assigned_after_order_is_ready(): void
    {
        [, , , $order, $owner, $courier] = $this->business();

        try {
            app(CreateCourierTask::class)->handle(
                order: $order,
                type: CourierTaskType::Delivery,
                address: 'Jl. Mawar No. 10',
                courierId: (int) $courier->id,
                user: $owner,
            );
            $this->fail('Delivery should not be assigned before the order is ready.');
        } catch (DomainException $exception) {
            $this->assertSame('Tugas delivery hanya dapat dibuat setelah order siap diambil.', $exception->getMessage());
        }
    }

    public function test_delivery_can_be_assigned_when_order_is_ready(): void
    {
        [, , , $order, $owner, $courier] = $this->business();
        $order->forceFill(['status' => OrderStatus::Ready])->save();

        $task = app(CreateCourierTask::class)->handle(
            order: $order->fresh(),
            type: CourierTaskType::Delivery,
            address: 'Jl. Mawar No. 10',
            courierId: (int) $courier->id,
            user: $owner,
        );

        $this->assertSame(CourierTaskType::Delivery, $task->task_type);
        $this->assertSame(CourierTaskStatus::Assigned, $task->status);
    }

    public function test_courier_task_cannot_be_scheduled_in_the_past(): void
    {
        [, , , $order, $owner, $courier] = $this->business();

        try {
            app(CreateCourierTask::class)->handle(
                order: $order,
                type: CourierTaskType::Pickup,
                address: 'Jl. Mawar No. 10',
                courierId: (int) $courier->id,
                user: $owner,
                scheduledAt: now()->subDay(),
            );
            $this->fail('A courier task scheduled in the past should be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame('Jadwal antar/jemput tidak boleh berada di masa lalu.', $exception->getMessage());
        }

        $this->assertDatabaseCount('courier_tasks', 0);
    }

    public function test_courier_task_can_be_scheduled_for_the_current_minute(): void
    {
        [, , , $order, $owner, $courier] = $this->business();
        $this->travelTo(now()->startOfMinute()->addSeconds(30));

        $task = app(CreateCourierTask::class)->handle(
            order: $order,
            type: CourierTaskType::Pickup,
            address: 'Jl. Mawar No. 10',
            courierId: (int) $courier->id,
            user: $owner,
            scheduledAt: now()->startOfMinute(),
        );

        $this->assertSame(CourierTaskStatus::Assigned, $task->status);
    }

    public function test_pickup_cannot_be_created_twice_while_an_active_task_exists(): void
    {
        [, , , $order, $owner, $courier] = $this->business();

        app(CreateCourierTask::class)->handle(
            order: $order,
            type: CourierTaskType::Pickup,
            address: 'Jl. Mawar No. 10',
            courierId: (int) $courier->id,
            user: $owner,
        );

        $this->expectException(DomainException::class);

        app(CreateCourierTask::class)->handle(
            order: $order,
            type: CourierTaskType::Pickup,
            address: 'Jl. Mawar No. 10',
            courierId: (int) $courier->id,
            user: $owner,
        );
    }

    public function test_courier_can_start_and_complete_only_their_assigned_task(): void
    {
        [, , , $order, $owner, $courier] = $this->business();
        $task = CourierTask::query()->create([
            'tenant_id' => $order->tenant_id,
            'order_id' => $order->id,
            'courier_id' => $courier->id,
            'created_by' => $owner->id,
            'task_type' => CourierTaskType::Pickup,
            'address' => 'Jl. Mawar No. 10',
            'status' => CourierTaskStatus::Assigned,
        ]);

        $permission = Permission::query()->firstOrCreate(['slug' => 'courier_tasks.update'], ['name' => 'Perbarui Status Tugas Kurir', 'group' => 'Operasional']);
        RolePermission::query()->firstOrCreate([
            'tenant_id' => $order->tenant_id,
            'role' => 'courier',
            'permission_id' => $permission->id,
        ]);

        $started = app(UpdateCourierTaskStatus::class)->handle($task, CourierTaskStatus::InProgress, $courier);
        $this->assertSame(CourierTaskStatus::InProgress, $started->status);
        $this->assertNotNull($started->started_at);

        $completed = app(UpdateCourierTaskStatus::class)->handle($started, CourierTaskStatus::Completed, $courier, 'Penerima Tes');
        $this->assertSame(CourierTaskStatus::Completed, $completed->status);
        $this->assertNotNull($completed->completed_at);
    }

    public function test_courier_cannot_update_a_task_after_being_removed_from_its_branch(): void
    {
        [, $branch, , $order, $owner, $courier] = $this->business();
        $task = CourierTask::query()->create([
            'tenant_id' => $order->tenant_id,
            'order_id' => $order->id,
            'courier_id' => $courier->id,
            'created_by' => $owner->id,
            'task_type' => CourierTaskType::Pickup,
            'address' => 'Jl. Mawar No. 10',
            'status' => CourierTaskStatus::Assigned,
        ]);

        $courier->branches()->detach($branch);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Anda tidak lagi ditugaskan ke cabang order ini.');

        app(UpdateCourierTaskStatus::class)->handle($task, CourierTaskStatus::InProgress, $courier);
    }

    public function test_operator_cannot_be_assigned_as_a_courier_even_when_in_the_same_branch(): void
    {
        [, , , $order, $owner] = $this->business();
        $operator = User::factory()->for($order->tenant)->withRole('operator')->create();
        $operator->branches()->attach($order->branch_id);

        $this->expectException(DomainException::class);

        app(CreateCourierTask::class)->handle(
            order: $order,
            type: CourierTaskType::Pickup,
            address: 'Jl. Mawar No. 10',
            courierId: (int) $operator->id,
            user: $owner,
        );
    }

    public function test_staff_cannot_be_assigned_as_courier_outside_the_order_branch(): void
    {
        [, , , $order, $owner] = $this->business();
        $otherBranch = Branch::factory()->for($order->tenant)->create();
        $courier = User::factory()->for($order->tenant)->withRole('courier')->create();
        $courier->branches()->attach($otherBranch);

        $this->expectException(DomainException::class);

        app(CreateCourierTask::class)->handle(
            order: $order,
            type: CourierTaskType::Pickup,
            address: 'Jl. Mawar No. 10',
            courierId: (int) $courier->id,
            user: $owner,
        );
    }

    public function test_order_cannot_enter_production_until_an_existing_pickup_task_is_completed(): void
    {
        [, , , $order, $owner, $courier] = $this->business();

        app(CreateCourierTask::class)->handle(
            order: $order,
            type: CourierTaskType::Pickup,
            address: 'Jl. Mawar No. 10',
            courierId: (int) $courier->id,
            user: $owner,
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Tugas pickup harus diselesaikan sebelum order masuk ke proses produksi.');

        app(ChangeOrderStatus::class)->handle(
            order: $order,
            to: OrderStatus::Washing,
            user: $owner,
        );
    }

    public function test_order_cannot_be_completed_until_an_existing_delivery_task_is_completed(): void
    {
        [, , , $order, $owner, $courier] = $this->business();
        $order->forceFill([
            'status' => OrderStatus::Ready,
            'payment_status' => PaymentStatus::Paid,
            'paid_amount' => $order->total,
        ])->save();

        app(CreateCourierTask::class)->handle(
            order: $order->fresh(),
            type: CourierTaskType::Delivery,
            address: 'Jl. Mawar No. 10',
            courierId: (int) $courier->id,
            user: $owner,
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Tugas delivery harus diselesaikan sebelum order ditandai selesai.');

        app(ChangeOrderStatus::class)->handle(
            order: $order->fresh(),
            to: OrderStatus::Completed,
            user: $owner,
        );
    }

    public function test_orders_without_courier_tasks_can_follow_the_normal_status_flow(): void
    {
        [, , , $order, $owner] = $this->business();

        $updated = app(ChangeOrderStatus::class)->handle(
            order: $order,
            to: OrderStatus::Washing,
            user: $owner,
        );

        $this->assertSame(OrderStatus::Washing, $updated->status);
    }

    public function test_owner_cannot_update_foreign_tenant_task_through_a_forged_model(): void
    {
        [$tenant, , , , $owner] = $this->business();
        [, , , $foreignOrder, $foreignOwner, $foreignCourier] = $this->business();

        $foreignTask = CourierTask::query()->create([
            'tenant_id' => $foreignOrder->tenant_id,
            'order_id' => $foreignOrder->id,
            'courier_id' => $foreignCourier->id,
            'created_by' => $foreignOwner->id,
            'task_type' => CourierTaskType::Pickup,
            'address' => 'Jl. Melati No. 20',
            'status' => CourierTaskStatus::Assigned,
        ]);

        // Simulate a caller supplying the foreign record ID with a forged
        // tenant_id that passes the action's initial in-memory check.
        $forgedTask = new CourierTask;
        $forgedTask->setRawAttributes([
            'id' => $foreignTask->getKey(),
            'tenant_id' => $tenant->getKey(),
        ], true);

        try {
            app(UpdateCourierTaskStatus::class)->handle(
                $forgedTask,
                CourierTaskStatus::Cancelled,
                $owner,
            );
            $this->fail('A tenant owner must not update a task from another tenant.');
        } catch (DomainException $exception) {
            $this->assertSame('Anda tidak memiliki akses ke tugas kurir ini.', $exception->getMessage());
        }

        $this->assertSame(CourierTaskStatus::Assigned, $foreignTask->fresh()->status);
    }

    /**
     * @return array{Tenant, Branch, Customer, Order, User, User}
     */
    public function test_courier_task_status_action_rejects_a_forged_owner_actor_when_authenticated_as_courier(): void
    {
        [, , , $order, $owner, $courier] = $this->business();
        $task = CourierTask::query()->create([
            'tenant_id' => $order->tenant_id,
            'order_id' => $order->id,
            'courier_id' => $courier->id,
            'created_by' => $owner->id,
            'task_type' => CourierTaskType::Pickup,
            'address' => 'Jl. Mawar No. 10',
            'status' => CourierTaskStatus::Assigned,
        ]);
        $this->actingAs($courier);
        $this->expectException(DomainException::class);
        app(UpdateCourierTaskStatus::class)->handle($task, CourierTaskStatus::Cancelled, $owner);
    }

    public function test_user_cannot_update_an_assigned_task_after_their_role_changes_from_courier(): void
    {
        [, , , $order, $owner, $courier] = $this->business();
        $task = CourierTask::query()->create([
            'tenant_id' => $order->tenant_id,
            'order_id' => $order->id,
            'courier_id' => $courier->id,
            'created_by' => $owner->id,
            'task_type' => CourierTaskType::Pickup,
            'address' => 'Jl. Mawar No. 10',
            'status' => CourierTaskStatus::Assigned,
        ]);

        $permission = Permission::query()->firstOrCreate(['slug' => 'courier_tasks.update'], ['name' => 'Perbarui Status Tugas Kurir', 'group' => 'Operasional']);
        RolePermission::query()->firstOrCreate([
            'tenant_id' => $order->tenant_id,
            'role' => 'cashier',
            'permission_id' => $permission->id,
        ]);

        // The user retains the task assignment and even has a permission
        // grant, but no longer has the courier role.
        $courier->forceFill(['role' => 'cashier'])->save();

        try {
            app(UpdateCourierTaskStatus::class)->handle(
                $task,
                CourierTaskStatus::InProgress,
                $courier->fresh(),
            );
            $this->fail('A user who is no longer a courier must not update the assigned courier task.');
        } catch (DomainException $exception) {
            $this->assertSame(
                'Hanya kurir yang ditugaskan atau pengelola cabang yang dapat memperbarui tugas ini.',
                $exception->getMessage(),
            );
        }

        $this->assertSame(CourierTaskStatus::Assigned, $task->fresh()->status);
        $this->assertNull($task->fresh()->started_at);
    }

    public function test_cashier_and_manager_can_schedule_courier_tasks_with_default_permissions(): void
    {
        $this->seed(PermissionSeeder::class);
        [$tenant, $branch, , $order, , $courier] = $this->business();

        foreach (['cashier', 'branch_manager'] as $role) {
            $actor = User::factory()->for($tenant)->withRole($role)->create();
            $actor->branches()->attach($branch);

            $this->assertTrue($actor->hasPermissionTo('courier_tasks.view'), $role);
            $this->assertTrue($actor->hasPermissionTo('courier_tasks.manage'), $role);

            $scheduledAt = now()->addDay()->setTime(9, 0);

            $task = app(CreateCourierTask::class)->handle(
                order: $order,
                type: CourierTaskType::Pickup,
                address: 'Jl. Mawar No. 10',
                courierId: (int) $courier->id,
                user: $actor,
                scheduledAt: $scheduledAt,
                notes: 'Telepon pelanggan dulu',
            );

            $this->assertSame($scheduledAt->format('Y-m-d H:i:s'), $task->scheduled_at->format('Y-m-d H:i:s'));
            $this->assertSame('Telepon pelanggan dulu', $task->notes);
            $task->delete();
        }
    }

    public function test_cashier_can_cancel_a_courier_task_in_their_branch(): void
    {
        $this->seed(PermissionSeeder::class);
        [$tenant, $branch, , $order, $owner, $courier] = $this->business();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);

        $task = app(CreateCourierTask::class)->handle(
            order: $order,
            type: CourierTaskType::Pickup,
            address: 'Jl. Mawar No. 10',
            courierId: (int) $courier->id,
            user: $owner,
        );

        $cancelled = app(UpdateCourierTaskStatus::class)->handle($task, CourierTaskStatus::Cancelled, $cashier);

        $this->assertSame(CourierTaskStatus::Cancelled, $cancelled->status);
    }

    private function business(): array
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create(['address' => 'Alamat pelanggan']);
        $order = Order::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'status' => OrderStatus::Received,
        ]);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $courier = User::factory()->for($tenant)->withRole('courier')->create();
        $courier->branches()->attach($branch);

        return [$tenant, $branch, $customer, $order, $owner, $courier];
    }
}
