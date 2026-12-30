<?php

namespace Tests\Feature;

use App\Filament\App\Resources\Orders\OrderResource;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_workshop_operator_order_list_includes_outlet_orders_assigned_to_the_workshop(): void
    {
        // Regression (UAT session 2): the operator Order page was empty in
        // the workshop context because the list only matched
        // branch_id = assigned branches, while workshop orders belong to
        // the outlet and only carry workshop_id = workshop. The Filament
        // tenancy scope (branch_id = current branch) hides them as well.
        Order::addGlobalScope('app_tenancy', function ($query): void {
            $tenant = Filament::getTenant();

            if ($tenant instanceof Branch && $tenant->code === 'WSH-70') {
                $query->where('branch_id', $tenant->getKey());
            }
        });

        $tenant = Tenant::factory()->create();
        $outlet = Branch::factory()->for($tenant)->create(['code' => 'OUT-70', 'is_workshop' => false]);
        $workshop = Branch::factory()->for($tenant)->create(['code' => 'WSH-70', 'is_workshop' => true]);
        $otherWorkshop = Branch::factory()->for($tenant)->create(['code' => 'WSH-71', 'is_workshop' => true]);

        $workshopOrder = Order::factory()->for($outlet)->create(['workshop_id' => $workshop->id]);
        Order::factory()->for($outlet)->create(['workshop_id' => $otherWorkshop->id]);
        Order::factory()->for($outlet)->create();

        $operator = User::factory()->for($tenant)->withRole('operator')->create();
        $operator->branches()->attach($workshop);

        $this->actingAs($operator);
        Filament::setCurrentPanel('app');
        Filament::setTenant($workshop);

        $visibleOrderIds = OrderResource::getEloquentQuery()
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $this->assertSame([$workshopOrder->id], $visibleOrderIds);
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
}
