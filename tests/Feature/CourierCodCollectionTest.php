<?php

namespace Tests\Feature;

use App\Actions\CourierTasks\UpdateCourierTaskStatus;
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
use App\Models\Tenant;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CourierCodCollectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_courier_records_exact_cod_on_delivery_completion(): void
    {
        [, , $order, $courier, $task] = $this->deliveryTask(total: '50000.00', paid: '20000.00');

        $completed = app(UpdateCourierTaskStatus::class)->handle(
            $task, CourierTaskStatus::Completed, $courier, 'Budi', null, '30000.00',
        );

        $this->assertSame(CourierTaskStatus::Completed, $completed->status);
        $this->assertSame('30000.00', $completed->cod_amount);
        $this->assertSame('30000.00', $completed->cod_balance_due);
        $this->assertSame(CodDepositStatus::Pending, $completed->cod_deposit_status);
        $this->assertSame('0.00', $completed->codDifference());
        $this->assertSame('Budi', $completed->recipient_name);
        // Collection alone must not move the order ledger; deposit does.
        $this->assertSame('30000.00', $order->fresh()->balanceDue());
        $this->assertDatabaseCount('payments', 0);
        $this->assertTrue(ActivityLog::query()->where('action', 'courier_task.cod_collected')->exists());
    }

    public function test_short_and_over_collection_show_explicit_difference(): void
    {
        [, , , $courier, $task] = $this->deliveryTask(total: '50000.00', paid: '0.00');

        $short = app(UpdateCourierTaskStatus::class)->handle(
            $task, CourierTaskStatus::Completed, $courier, 'Budi', null, '45000.00',
        );

        $this->assertSame('-5000.00', $short->codDifference());
        $this->assertSame(CodDepositStatus::Pending, $short->cod_deposit_status);
        $this->assertSame('45000.00', $short->codExpectedDeposit());

        [, , , $courier2, $task2] = $this->deliveryTask(total: '50000.00', paid: '0.00');
        $over = app(UpdateCourierTaskStatus::class)->handle(
            $task2, CourierTaskStatus::Completed, $courier2, 'Budi', null, '55000.00',
        );

        $this->assertSame('5000.00', $over->codDifference());
        // Excess over the balance is change for the customer, not deposit.
        $this->assertSame('50000.00', $over->codExpectedDeposit());
    }

    public function test_zero_collection_needs_no_deposit_but_keeps_difference_visible(): void
    {
        [, , , $courier, $task] = $this->deliveryTask(total: '50000.00', paid: '10000.00');

        $completed = app(UpdateCourierTaskStatus::class)->handle(
            $task, CourierTaskStatus::Completed, $courier, 'Budi', null, '0',
        );

        $this->assertSame('0.00', $completed->cod_amount);
        $this->assertSame('40000.00', $completed->cod_balance_due);
        $this->assertSame('-40000.00', $completed->codDifference());
        $this->assertSame(CodDepositStatus::NotRequired, $completed->cod_deposit_status);
    }

    public function test_cod_amount_is_required_when_balance_is_due(): void
    {
        [, , , $courier, $task] = $this->deliveryTask(total: '50000.00', paid: '0.00');

        try {
            app(UpdateCourierTaskStatus::class)->handle(
                $task, CourierTaskStatus::Completed, $courier, 'Budi',
            );
            $this->fail('COD amount should be required while a balance is due.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Nominal COD', $exception->getMessage());
        }

        $this->assertSame(CourierTaskStatus::InProgress, $task->fresh()->status);
    }

    public function test_negative_cod_amount_is_rejected(): void
    {
        [, , , $courier, $task] = $this->deliveryTask(total: '50000.00', paid: '0.00');

        $this->expectException(DomainException::class);

        app(UpdateCourierTaskStatus::class)->handle(
            $task, CourierTaskStatus::Completed, $courier, 'Budi', null, '-1000',
        );
    }

    public function test_paid_order_delivery_needs_no_cod(): void
    {
        [, , , $courier, $task] = $this->deliveryTask(total: '50000.00', paid: '50000.00');

        $completed = app(UpdateCourierTaskStatus::class)->handle(
            $task, CourierTaskStatus::Completed, $courier, 'Budi',
        );

        $this->assertSame('0.00', $completed->cod_amount);
        $this->assertSame('0.00', $completed->cod_balance_due);
        $this->assertSame(CodDepositStatus::NotRequired, $completed->cod_deposit_status);
    }

    public function test_cod_on_paid_order_is_rejected(): void
    {
        [, , , $courier, $task] = $this->deliveryTask(total: '50000.00', paid: '50000.00');

        $this->expectException(DomainException::class);

        app(UpdateCourierTaskStatus::class)->handle(
            $task, CourierTaskStatus::Completed, $courier, 'Budi', null, '50000.00',
        );
    }

    public function test_pickup_task_never_collects_cod(): void
    {
        [$tenant, $branch, $order, $courier] = $this->business(total: '50000.00', paid: '0.00');
        $task = $this->task($tenant, $order, $courier, CourierTaskType::Pickup);

        try {
            app(UpdateCourierTaskStatus::class)->handle(
                $task, CourierTaskStatus::Completed, $courier, 'Budi', null, '50000.00',
            );
            $this->fail('Pickup tasks must not collect COD.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('delivery', $exception->getMessage());
        }

        $completed = app(UpdateCourierTaskStatus::class)->handle(
            $task->fresh(), CourierTaskStatus::Completed, $courier, 'Budi',
        );
        $this->assertNull($completed->cod_amount);
        $this->assertSame(CodDepositStatus::NotRequired, $completed->cod_deposit_status);
    }

    public function test_other_courier_cannot_complete_and_collect_cod(): void
    {
        [$tenant, , , $courier, $task] = $this->deliveryTask(total: '50000.00', paid: '0.00');
        $other = User::factory()->for($tenant)->withRole('courier')->create();

        $this->expectException(DomainException::class);

        app(UpdateCourierTaskStatus::class)->handle(
            $task, CourierTaskStatus::Completed, $other, 'Budi', null, '50000.00',
        );
    }

    public function test_recipient_name_is_still_required_with_cod(): void
    {
        [, , , $courier, $task] = $this->deliveryTask(total: '50000.00', paid: '0.00');

        $this->expectException(DomainException::class);

        app(UpdateCourierTaskStatus::class)->handle(
            $task, CourierTaskStatus::Completed, $courier, null, null, '50000.00',
        );
    }

    public function test_cod_cannot_be_collected_on_a_cancelled_order(): void
    {
        [, , $order, $courier, $task] = $this->deliveryTask(total: '50000.00', paid: '0.00');
        $order->forceFill(['status' => OrderStatus::Cancelled])->save();

        $this->expectException(DomainException::class);

        app(UpdateCourierTaskStatus::class)->handle(
            $task, CourierTaskStatus::Completed, $courier, 'Budi', null, '50000.00',
        );
    }

    public function test_absurdly_large_cod_amount_is_rejected_with_a_friendly_message(): void
    {
        [, , , $courier, $task] = $this->deliveryTask(total: '50000.00', paid: '0.00');

        try {
            app(UpdateCourierTaskStatus::class)->handle(
                $task, CourierTaskStatus::Completed, $courier, 'Budi', null, '50000000000000',
            );
            $this->fail('Out-of-range COD amount should be rejected.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('terlalu besar', $exception->getMessage());
        }
    }

    /** @return array{Tenant, Branch, Order, User, CourierTask} */
    private function deliveryTask(string $total, string $paid): array
    {
        [$tenant, $branch, $order, $courier] = $this->business($total, $paid);
        $task = $this->task($tenant, $order, $courier, CourierTaskType::Delivery);

        return [$tenant, $branch, $order, $courier, $task];
    }

    /** @return array{Tenant, Branch, Order, User} */
    private function business(string $total, string $paid): array
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $order = Order::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'status' => OrderStatus::Ready,
            'subtotal' => $total,
            'total' => $total,
        ]);
        $order->forceFill(['paid_amount' => $paid])->save();

        $courier = User::factory()->for($tenant)->withRole('courier')->create();
        $courier->branches()->attach($branch);

        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'courier_tasks.update'],
            ['name' => 'Perbarui Status Tugas Kurir', 'group' => 'Operasional'],
        );
        RolePermission::query()->firstOrCreate([
            'tenant_id' => $tenant->id,
            'role' => 'courier',
            'permission_id' => $permission->id,
        ]);

        return [$tenant, $branch, $order->fresh(), $courier];
    }

    private function task(Tenant $tenant, Order $order, User $courier, CourierTaskType $type): CourierTask
    {
        return CourierTask::query()->create([
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'courier_id' => $courier->id,
            'task_type' => $type,
            'address' => 'Jl. Mawar No. 10',
            'status' => CourierTaskStatus::InProgress,
            'started_at' => now(),
        ]);
    }
}
