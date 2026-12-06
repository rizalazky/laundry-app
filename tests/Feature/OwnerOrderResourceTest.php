<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerOrderResourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_view_orders_from_every_branch_in_its_tenant_only(): void
    {
        $tenant = Tenant::factory()->create();
        $central = Branch::factory()->for($tenant)->create(['code' => 'PUSAT']);
        $secondBranch = Branch::factory()->for($tenant)->create(['code' => 'DAGO']);
        $foreignTenant = Tenant::factory()->create();
        $foreignBranch = Branch::factory()->for($foreignTenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $centralOrder = Order::factory()->for($central)->create(['invoice_no' => 'INV-OWNER-001']);
        $branchOrder = Order::factory()->for($secondBranch)->create(['invoice_no' => 'INV-OWNER-002']);
        $foreignOrder = Order::factory()->for($foreignBranch)->create(['invoice_no' => 'INV-FOREIGN-001']);

        $this->actingAs($owner)
            ->get('/owner/'.$tenant->slug.'/orders')
            ->assertOk()
            ->assertSee($centralOrder->invoice_no)
            ->assertSee($branchOrder->invoice_no)
            ->assertDontSee($foreignOrder->invoice_no);

        $this->actingAs($owner)
            ->get('/owner/'.$tenant->slug.'/orders/'.$branchOrder->getKey())
            ->assertOk()
            ->assertSee($branchOrder->invoice_no);

        $this->actingAs($owner)
            ->get('/owner/'.$tenant->slug.'/orders/'.$foreignOrder->getKey())
            ->assertNotFound();
    }

    public function test_owner_orders_are_read_only_and_owner_cannot_enter_the_app_panel(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['code' => 'PUSAT']);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner)
            ->get('/owner/'.$tenant->slug.'/orders/create')
            ->assertNotFound();

        $this->actingAs($owner)
            ->get('/app/'.$branch->code.'/orders')
            ->assertForbidden();
    }
}
