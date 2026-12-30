<?php

namespace Tests\Feature;

use App\Enums\CourierTaskStatus;
use App\Enums\CourierTaskType;
use App\Enums\OrderStatus;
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
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class CourierTasksRelationManagerTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_can_see_scheduled_courier_task_with_notes_on_order_detail_tab(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['code' => 'MAIN']);
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);
        $courier = User::factory()->for($tenant)->withRole('courier')->create(['name' => 'Kurir Tab Tes']);
        $courier->branches()->attach($branch);
        $customer = Customer::factory()->for($tenant)->create();
        $order = Order::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'status' => OrderStatus::Ready,
        ]);
        $task = CourierTask::query()->create([
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'courier_id' => $courier->id,
            'created_by' => $cashier->id,
            'task_type' => CourierTaskType::Delivery,
            'address' => 'Jl. Tab Kurir No. 7',
            'scheduled_at' => Carbon::parse('2026-12-31 09:30:00'),
            'notes' => 'Titip di satpam',
            'status' => CourierTaskStatus::Assigned,
        ]);

        foreach (['orders.view', 'courier_tasks.view', 'courier_tasks.manage'] as $slug) {
            $permission = Permission::query()->firstOrCreate(['slug' => $slug], ['name' => $slug, 'group' => 'Operasional']);
            RolePermission::query()->firstOrCreate([
                'tenant_id' => $tenant->id,
                'role' => 'cashier',
                'permission_id' => $permission->id,
            ]);
        }

        // The tab must render with the page (not lazy-loaded), so the task
        // is already in the initial HTML instead of a "Loading..." placeholder.
        $this->actingAs($cashier)
            ->get('/app/MAIN/orders/'.$order->id.'?relation=3')
            ->assertOk()
            ->assertSee('Titip di satpam');

        $this->actingAs($cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        Livewire::test(CourierTasksRelationManager::class, [
            'ownerRecord' => $order,
            'pageClass' => ViewOrder::class,
        ])
            ->assertCanSeeTableRecords([$task])
            ->assertSee('Kurir Tab Tes')
            ->assertSee('Jl. Tab Kurir No. 7')
            ->assertSee('Titip di satpam')
            ->assertSee('31 Dec 2026 09:30');
    }
}
