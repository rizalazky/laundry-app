<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Filament\Owner\Resources\Customers\CustomerResource;
use App\Models\Branch;
use App\Models\CustomerMembership;
use App\Models\MemberTier;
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
            ->get('/owner/'.$tenant->slug.'/customers/'.$customer->id.'/edit')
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
            ->get('/owner/'.$tenant->slug.'/customers/'.$foreignCustomer->id.'/edit')
            ->assertNotFound();
    }

    public function test_customer_resource_is_registered_in_owner_panel_without_changing_app_panel_tenancy(): void
    {
        $ownerPanel = Filament::getPanel('owner');
        $appPanel = Filament::getPanel('app');

        $this->assertContains(CustomerResource::class, $ownerPanel->getResources());
        $this->assertSame(Branch::class, $appPanel->getTenantModel());
    }

    public function test_customer_piutang_and_total_belanja_match_non_cancelled_orders(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $foreignBranch = Branch::factory()->for($foreignTenant)->create();
        $customer = $tenant->customers()->create(['name' => 'Customer Piutang']);

        $orders = [
            // Lunas: no piutang.
            ['total' => 27000, 'paid_amount' => 27000, 'status' => OrderStatus::Completed],
            // Partial + unpaid: contribute their remaining balance.
            ['total' => 20000, 'paid_amount' => 5000, 'status' => OrderStatus::Ready],
            ['total' => 7000, 'paid_amount' => 0, 'status' => OrderStatus::Received],
            // Cancelled unpaid order must not become piutang.
            ['total' => 27000, 'paid_amount' => 0, 'status' => OrderStatus::Cancelled],
            // Overpaid order must not offset other orders' piutang.
            ['total' => 10000, 'paid_amount' => 12000, 'status' => OrderStatus::Completed],
        ];

        foreach ($orders as $index => $order) {
            Order::factory()->create([
                'tenant_id' => $tenant->id,
                'branch_id' => $branch->id,
                'customer_id' => $customer->id,
                'invoice_no' => 'INV-PIUTANG-'.$index,
                ...$order,
            ]);
        }

        // A stray order row from another tenant never counts.
        Order::factory()->create([
            'tenant_id' => $foreignTenant->id,
            'branch_id' => $foreignBranch->id,
            'customer_id' => $customer->id,
            'invoice_no' => 'INV-PIUTANG-FOREIGN',
            'total' => 99000,
            'paid_amount' => 0,
            'status' => OrderStatus::Received,
        ]);

        $this->assertSame('22000.00', $customer->outstandingBalance());
        $this->assertSame('64000.00', $customer->totalSpent());
    }

    public function test_owner_customer_list_and_detail_show_consistent_summary(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $customer = $tenant->customers()->create([
            'name' => 'Customer Ringkasan',
            'loyalty_points' => 7,
        ]);

        Order::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'invoice_no' => 'INV-RINGKASAN-001',
            'total' => 27000,
            'paid_amount' => 27000,
            'status' => OrderStatus::Completed,
        ]);
        Order::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'invoice_no' => 'INV-RINGKASAN-002',
            'total' => 20000,
            'paid_amount' => 5000,
            'status' => OrderStatus::Ready,
        ]);

        $tier = MemberTier::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'UAT Gold',
            'price' => 50000,
            'duration_days' => 30,
            'discount_percent' => 5,
            'is_active' => true,
        ]);
        CustomerMembership::query()->create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'member_tier_id' => $tier->id,
            'started_at' => now()->subDay(),
            'expired_at' => now()->addDays(29),
            'status' => CustomerMembership::STATUS_ACTIVE,
        ]);

        $this->actingAs($owner)
            ->get('/owner/'.$tenant->slug.'/customers')
            ->assertOk()
            ->assertSee('Piutang')
            ->assertSee('Rp 15.000');

        $this->actingAs($owner)
            ->get('/owner/'.$tenant->slug.'/customers/'.$customer->id.'/edit')
            ->assertOk()
            ->assertSee('Ringkasan Pelanggan')
            ->assertSee('Total Belanja')
            ->assertSee('Rp 47.000')
            ->assertSee('Piutang')
            ->assertSee('Rp 15.000')
            ->assertSee('UAT Gold')
            ->assertSee('7 poin');
    }
}
