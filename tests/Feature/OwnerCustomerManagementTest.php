<?php

namespace Tests\Feature;

use App\Filament\Owner\Resources\Customers\CustomerResource;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerCustomerManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_customer_resource_is_available_only_to_active_tenant_owners(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $inactiveOwner = User::factory()->for($tenant)->withRole('tenant_owner')->create([
            'is_active' => false,
        ]);

        $this->actingAs($owner);
        $this->assertTrue(CustomerResource::canAccess());

        $this->actingAs($manager);
        $this->assertFalse(CustomerResource::canAccess());

        $this->actingAs($inactiveOwner);
        $this->assertFalse(CustomerResource::canAccess());
    }

    public function test_owner_customer_query_is_company_wide_but_tenant_isolated(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $localCustomer = $tenant->customers()->create(['name' => 'Pelanggan Perusahaan']);
        $foreignCustomer = $foreignTenant->customers()->create(['name' => 'Pelanggan Tenant Lain']);

        Filament::setCurrentPanel('owner');
        $this->actingAs($owner);

        $ids = CustomerResource::getEloquentQuery()->pluck('id')->all();

        $this->assertContains($localCustomer->id, $ids);
        $this->assertNotContains($foreignCustomer->id, $ids);
    }

    public function test_owner_customer_history_includes_orders_from_all_company_branches(): void
    {
        $tenant = Tenant::factory()->create();
        $central = Branch::factory()->for($tenant)->create(['name' => 'Outlet Pusat']);
        $branch = Branch::factory()->for($tenant)->create(['name' => 'Outlet Cabang']);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $customer = $tenant->customers()->create(['name' => 'Customer Multi Outlet']);

        Order::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $central->id,
            'customer_id' => $customer->id,
            'invoice_no' => 'INV-OWNER-CENTRAL-001',
        ]);

        Order::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'invoice_no' => 'INV-OWNER-BRANCH-001',
        ]);

        $this->actingAs($owner)
            ->get('/owner/' . $tenant->slug . '/customers/' . $customer->id . '/edit')
            ->assertOk()
            ->assertSee('INV-OWNER-CENTRAL-001')
            ->assertSee('INV-OWNER-BRANCH-001');
    }

    public function test_owner_cannot_open_customer_record_from_another_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $foreignCustomer = $foreignTenant->customers()->create(['name' => 'Private Customer']);

        $this->actingAs($owner)
            ->get('/owner/' . $tenant->slug . '/customers/' . $foreignCustomer->id . '/edit')
            ->assertNotFound();
    }

    public function test_customer_resource_is_registered_in_owner_panel_without_changing_app_panel_tenancy(): void
    {
        $ownerPanel = Filament::getPanel('owner');
        $appPanel = Filament::getPanel('app');

        $this->assertContains(CustomerResource::class, $ownerPanel->getResources());
        $this->assertSame(Branch::class, $appPanel->getTenantModel());
    }
}
