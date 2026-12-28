<?php

namespace Tests\Feature;

use App\Filament\App\Resources\Orders\OrderResource;
use App\Filament\App\Resources\Orders\Pages\ListOrders;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OrderResourceBranchIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_branch_manager_order_list_excludes_unassigned_and_foreign_tenant_orders(): void
    {
        $tenant = Tenant::factory()->create();
        $assignedBranch = Branch::factory()->for($tenant)->create();
        $unassignedBranch = Branch::factory()->for($tenant)->create();
        $otherTenant = Tenant::factory()->create();
        $otherTenantBranch = Branch::factory()->for($otherTenant)->create();

        $assignedOrder = Order::factory()->for($assignedBranch)->create();
        Order::factory()->for($unassignedBranch)->create();
        Order::factory()->for($otherTenantBranch)->create();

        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($assignedBranch);

        $this->actingAs($manager);

        $visibleOrderIds = OrderResource::getEloquentQuery()
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $this->assertSame([$assignedOrder->id], $visibleOrderIds);
    }

    public function test_tenant_owner_can_see_all_orders_in_own_tenant_only(): void
    {
        $tenant = Tenant::factory()->create();
        $firstBranch = Branch::factory()->for($tenant)->create();
        $secondBranch = Branch::factory()->for($tenant)->create();
        $otherTenant = Tenant::factory()->create();
        $otherTenantBranch = Branch::factory()->for($otherTenant)->create();

        $firstOrder = Order::factory()->for($firstBranch)->create();
        $secondOrder = Order::factory()->for($secondBranch)->create();
        Order::factory()->for($otherTenantBranch)->create();

        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);

        $visibleOrderIds = OrderResource::getEloquentQuery()
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $this->assertSame([$firstOrder->id, $secondOrder->id], $visibleOrderIds);
    }

    public function test_staff_order_list_uses_workshop_id_in_workshop_context_and_branch_id_in_outlet_context(): void
    {
        $tenant = Tenant::factory()->create();
        $outlet = Branch::factory()->for($tenant)->create(['is_workshop' => false]);
        $workshop = Branch::factory()->for($tenant)->create(['is_workshop' => true]);
        $otherWorkshop = Branch::factory()->for($tenant)->create(['is_workshop' => true]);
        $outlet->syncWorkshops([$workshop->id, $otherWorkshop->id]);

        $workshopOrder = Order::factory()->for($outlet)->create(['workshop_id' => $workshop->id]);
        $otherWorkshopOrder = Order::factory()->for($outlet)->create(['workshop_id' => $otherWorkshop->id]);
        $unassignedOrder = Order::factory()->for($outlet)->create(['workshop_id' => null]);

        $operator = User::factory()->for($tenant)->withRole('operator')->create();
        $operator->branches()->attach([$outlet->id, $workshop->id]);

        $this->actingAs($operator);
        Filament::setCurrentPanel('app');
        Filament::setTenant($workshop);

        Livewire::test(ListOrders::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$workshopOrder])
            ->assertCanNotSeeTableRecords([$otherWorkshopOrder, $unassignedOrder]);

        Filament::setTenant($outlet);

        Livewire::test(ListOrders::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$workshopOrder, $otherWorkshopOrder, $unassignedOrder]);
    }

    public function test_staff_order_list_returns_no_orders_for_an_unassigned_active_branch(): void
    {
        $tenant = Tenant::factory()->create();
        $assignedBranch = Branch::factory()->for($tenant)->create();
        $unassignedWorkshop = Branch::factory()->for($tenant)->create(['is_workshop' => true]);

        Order::factory()->for($assignedBranch)->create(['workshop_id' => $unassignedWorkshop->id]);

        $operator = User::factory()->for($tenant)->withRole('operator')->create();
        $operator->branches()->attach($assignedBranch);

        $this->actingAs($operator);
        Filament::setCurrentPanel('app');
        Filament::setTenant($unassignedWorkshop);

        $this->assertSame([], OrderResource::getEloquentQuery()->pluck('id')->all());
    }

}
