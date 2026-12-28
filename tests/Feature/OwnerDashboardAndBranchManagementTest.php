<?php

namespace Tests\Feature;

use App\Filament\App\Widgets\CompanyFinancialSummary;
use App\Filament\App\Widgets\RecentOrderActivity;
use App\Filament\App\Widgets\TodayAttendanceSummary;
use App\Filament\Owner\Resources\Branches\BranchResource;
use App\Filament\Owner\Resources\Branches\Pages\ListBranches;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OwnerDashboardAndBranchManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_dashboard_widgets_are_available_only_to_active_tenant_owners(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();

        $this->actingAs($owner);

        $this->assertTrue(CompanyFinancialSummary::canView());
        $this->assertTrue(TodayAttendanceSummary::canView());
        $this->assertTrue(RecentOrderActivity::canView());

        $this->actingAs($cashier);

        $this->assertFalse(CompanyFinancialSummary::canView());
        $this->assertFalse(TodayAttendanceSummary::canView());
        $this->assertFalse(RecentOrderActivity::canView());
    }

    public function test_owner_branch_resource_query_is_limited_to_the_authenticated_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $ownBranch = Branch::factory()->for($tenant)->create();
        Branch::factory()->for($foreignTenant)->create();

        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        Filament::setCurrentPanel(Filament::getPanel('owner'));
        $this->actingAs($owner);

        $branchIds = BranchResource::getEloquentQuery()->pluck('id')->all();

        $this->assertSame([$ownBranch->id], $branchIds);
    }

    public function test_owner_branch_table_displays_assigned_and_default_workshops(): void
    {
        $tenant = Tenant::factory()->create();

        $owner = User::factory()
            ->for($tenant)
            ->withRole('tenant_owner')
            ->create();

        $outlet = Branch::factory()
            ->for($tenant)
            ->create([
                'name' => 'Demo Outlet',
                'code' => 'DEMO-OUTLET',
                'is_workshop' => false,
                'is_active' => true,
            ]);

        $workshop = Branch::factory()
            ->for($tenant)
            ->create([
                'name' => 'Demo Workshop',
                'code' => 'DEMO-WORKSHOP',
                'is_workshop' => true,
                'is_active' => true,
            ]);

        Filament::setCurrentPanel(Filament::getPanel('owner'));
        $this->actingAs($owner);
        Filament::setTenant($tenant);

        $this->assertTrue($workshop->is_workshop);
        $this->assertTrue($workshop->is_active);
        $this->assertSame($tenant->id, $workshop->tenant_id);

        $outlet->syncWorkshops([$workshop->id]);

        $this->assertDatabaseHas('outlet_workshops', [
            'tenant_id' => $tenant->id,
            'outlet_id' => $outlet->id,
            'workshop_id' => $workshop->id,
        ]);

        $refreshedOutlet = $outlet->fresh();

        $this->assertSame(
            ['Demo Workshop'],
            $refreshedOutlet->workshops()->pluck('branches.name')->all(),
        );

        $this->assertSame(
            $workshop->id,
            $refreshedOutlet->default_workshop_id,
        );

        $this->assertSame(
            'Demo Workshop',
            $refreshedOutlet->defaultWorkshop?->name,
        );

        $this->assertSame(
            ['Demo Outlet'],
            $workshop->fresh()->outlets()->pluck('branches.name')->all(),
        );

        Livewire::test(ListBranches::class)
            ->assertSuccessful()
            ->assertTableColumnStateSet(
                'assigned_workshops',
                ['Demo Workshop'],
                record: $outlet,
            )
            ->assertTableColumnStateSet(
                'default_workshop_name',
                'Demo Workshop',
                record: $outlet,
            );
    }

    public function test_owner_branch_table_displays_multiple_assigned_workshops(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $outlet = Branch::factory()->for($tenant)->create([
            'name' => 'Outlet Multi Workshop',
            'code' => 'OUT-MULTI',
            'is_workshop' => false,
        ]);

        $firstWorkshop = Branch::factory()->for($tenant)->create([
            'name' => 'Workshop A',
            'code' => 'WSH-A',
            'is_workshop' => true,
        ]);

        $secondWorkshop = Branch::factory()->for($tenant)->create([
            'name' => 'Workshop B',
            'code' => 'WSH-B',
            'is_workshop' => true,
        ]);

        $outlet->syncWorkshops([$firstWorkshop->id, $secondWorkshop->id]);
        $outlet->forceFill(['default_workshop_id' => $firstWorkshop->id])->save();

        Filament::setCurrentPanel(Filament::getPanel('owner'));
        $this->actingAs($owner);
        Filament::setTenant($tenant);

        Livewire::test(ListBranches::class)
            ->assertSuccessful()
            ->assertTableColumnStateSet('assigned_workshops', ['Workshop A', 'Workshop B'], record: $outlet)
            ->assertTableColumnStateSet('default_workshop_name', 'Workshop A', record: $outlet);
    }

    public function test_owner_panel_resource_is_registered_without_changing_app_branch_tenancy(): void
    {
        $ownerPanel = Filament::getPanel('owner');
        $appPanel = Filament::getPanel('app');

        $this->assertContains(BranchResource::class, $ownerPanel->getResources());
        $this->assertSame(Branch::class, $appPanel->getTenantModel());
    }
}
