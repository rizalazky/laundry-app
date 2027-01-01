<?php

namespace Tests\Feature;

use App\Enums\CodDepositStatus;
use App\Enums\CourierTaskStatus;
use App\Enums\CourierTaskType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Filament\App\Resources\CourierTasks\Pages\ListCourierTasks;
use App\Filament\App\Resources\Orders\Pages\ViewOrder;
use App\Filament\App\Resources\Orders\RelationManagers\CourierTasksRelationManager;
use App\Models\Branch;
use App\Models\CourierTask;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CourierCodUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_courier_sees_balance_due_and_completes_delivery_with_cod(): void
    {
        [$tenant, $branch, $order, $cashier, $courier, $task] = $this->business();

        $this->actingAs($courier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        Livewire::test(ListCourierTasks::class)
            ->assertCanSeeTableRecords([$task])
            ->assertSee('Sisa Tagihan')
            ->assertSee('50.000')
            ->assertSee('Belum Bayar')
            ->callTableAction('complete', $task, data: [
                'recipient_name' => 'Budi',
                'cod_amount' => 45000,
            ])
            ->assertHasNoTableActionErrors();

        $fresh = $task->fresh();
        $this->assertSame(CourierTaskStatus::Completed, $fresh->status);
        $this->assertSame('45000.00', $fresh->cod_amount);
        $this->assertSame(CodDepositStatus::Pending, $fresh->cod_deposit_status);
        $this->assertSame('Kurang Rp5.000,00', $fresh->codDifferenceLabel());
    }

    public function test_cashier_sees_pending_cod_and_confirms_deposit_from_task_list(): void
    {
        [$tenant, $branch, $order, $cashier, $courier, $task] = $this->business();
        $task->forceFill([
            'status' => CourierTaskStatus::Completed,
            'completed_at' => now(),
            'recipient_name' => 'Budi',
            'cod_amount' => '45000.00',
            'cod_balance_due' => '50000.00',
            'cod_deposit_status' => CodDepositStatus::Pending,
        ])->save();

        $this->actingAs($cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        Livewire::test(ListCourierTasks::class)
            ->assertCanSeeTableRecords([$task])
            ->assertSee('COD Diterima')
            ->assertSee('Kurang Rp5.000,00')
            ->assertSee('Menunggu Setoran')
            ->assertTableActionVisible('confirmCodDeposit', $task)
            ->callTableAction('confirmCodDeposit', $task, data: [
                'cod_deposited_amount' => 45000,
            ])
            ->assertHasNoTableActionErrors();

        $fresh = $task->fresh();
        $this->assertSame(CodDepositStatus::Confirmed, $fresh->cod_deposit_status);
        $this->assertSame('5000.00', $order->fresh()->balanceDue());
        $this->assertSame(PaymentStatus::Partial, $order->fresh()->payment_status);
    }

    public function test_courier_cannot_see_deposit_confirmation_action(): void
    {
        [, $branch, , , $courier, $task] = $this->business();
        $task->forceFill([
            'status' => CourierTaskStatus::Completed,
            'completed_at' => now(),
            'cod_amount' => '50000.00',
            'cod_balance_due' => '50000.00',
            'cod_deposit_status' => CodDepositStatus::Pending,
        ])->save();

        $this->actingAs($courier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        Livewire::test(ListCourierTasks::class)
            ->assertTableActionHidden('confirmCodDeposit', $task)
            ->assertSee('Menunggu Setoran');
    }

    public function test_order_courier_tab_shows_cod_audit_fields(): void
    {
        [, $branch, $order, $cashier, , $task] = $this->business();
        $task->forceFill([
            'status' => CourierTaskStatus::Completed,
            'completed_at' => now(),
            'recipient_name' => 'Budi',
            'cod_amount' => '55000.00',
            'cod_balance_due' => '50000.00',
            'cod_deposit_status' => CodDepositStatus::Confirmed,
            'cod_deposited_amount' => '50000.00',
            'cod_deposited_at' => now(),
            'cod_deposited_by' => $cashier->id,
        ])->save();

        $this->actingAs($cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        Livewire::test(CourierTasksRelationManager::class, [
            'ownerRecord' => $order,
            'pageClass' => ViewOrder::class,
        ])
            ->assertCanSeeTableRecords([$task])
            ->assertSee('Lebih Rp5.000,00')
            ->assertSee('Setoran Terkonfirmasi')
            ->assertSee($cashier->name);
    }

    /** @return array{Tenant, Branch, Order, User, User, CourierTask} */
    private function business(): array
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);
        $courier = User::factory()->for($tenant)->withRole('courier')->create();
        $courier->branches()->attach($branch);
        $customer = Customer::factory()->for($tenant)->create();
        $order = Order::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'status' => OrderStatus::Ready,
            'subtotal' => '50000.00',
            'total' => '50000.00',
        ]);
        $task = CourierTask::query()->create([
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'courier_id' => $courier->id,
            'created_by' => $cashier->id,
            'task_type' => CourierTaskType::Delivery,
            'address' => 'Jl. Mawar No. 10',
            'status' => CourierTaskStatus::InProgress,
            'started_at' => now(),
        ]);

        foreach (['courier_tasks.view', 'courier_tasks.manage', 'courier_tasks.update', 'orders.view', 'orders.payment'] as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                ['name' => $slug, 'group' => 'Operasional'],
            );
            foreach (['cashier', 'courier'] as $role) {
                RolePermission::query()->firstOrCreate([
                    'tenant_id' => $tenant->id,
                    'role' => $role,
                    'permission_id' => $permission->id,
                ]);
            }
        }

        return [$tenant, $branch, $order, $cashier, $courier, $task];
    }
}
