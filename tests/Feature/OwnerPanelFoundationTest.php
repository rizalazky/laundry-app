<?php

namespace Tests\Feature;

use App\Filament\Owner\Pages\Dashboard;
use App\Filament\App\Pages\PointOfSale;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerPanelFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_panel_uses_tenant_while_app_panel_keeps_branch_tenancy(): void
    {
        $this->assertSame(Tenant::class, Filament::getPanel('owner')->getTenantModel());
        $this->assertSame(Branch::class, Filament::getPanel('app')->getTenantModel());
    }

    public function test_only_active_tenant_owners_can_access_the_owner_panel(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();

        $this->assertTrue($owner->canAccessPanel(Filament::getPanel('owner')));
        $this->assertFalse($cashier->canAccessPanel(Filament::getPanel('owner')));

        $owner->update(['is_active' => false]);

        $this->assertFalse($owner->fresh()->canAccessPanel(Filament::getPanel('owner')));
    }

    public function test_owner_panel_lists_company_tenant_while_owner_has_no_app_panel_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $ownerTenants = $owner->getTenants(Filament::getPanel('owner'));
        $appTenants = $owner->getTenants(Filament::getPanel('app'));

        $this->assertCount(1, $ownerTenants);
        $this->assertInstanceOf(Tenant::class, $ownerTenants->first());
        $this->assertCount(0, $appTenants);
        $this->assertFalse($owner->canAccessPanel(Filament::getPanel('app')));
        $this->actingAs($owner);
        $this->assertFalse(PointOfSale::canAccess());

        $staff = User::factory()->for($tenant)->withRole('cashier')->create();
        $staff->branches()->attach($branch);
        $staffBranches = $staff->getTenants(Filament::getPanel('app'));
        $this->assertCount(1, $staffBranches);
        $this->assertInstanceOf(Branch::class, $staffBranches->first());
        $this->assertSame($branch->getKey(), $staffBranches->first()->getKey());
    }

    public function test_tenant_and_branch_access_are_validated_for_their_respective_panels(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->assertTrue($owner->canAccessTenant($tenant));
        $this->assertFalse($owner->canAccessTenant($foreignTenant));
        $this->assertTrue($owner->canAccessTenant($branch));
        $this->assertTrue($cashier->canAccessTenant($branch));
        $this->assertFalse($cashier->canAccessTenant($tenant));
    }

    public function test_owner_dashboard_is_restricted_to_active_tenant_owners(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();

        $this->actingAs($owner);
        $this->assertTrue(Dashboard::canAccess());

        $this->actingAs($cashier);
        $this->assertFalse(Dashboard::canAccess());
    }
}
