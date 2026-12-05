<?php

namespace Tests\Feature;

use App\Filament\App\Widgets\CompanyFinancialSummary;
use App\Filament\App\Widgets\RecentOrderActivity;
use App\Filament\App\Widgets\TodayAttendanceSummary;
use App\Filament\Owner\Resources\Branches\BranchResource;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_owner_panel_resource_is_registered_without_changing_app_branch_tenancy(): void
    {
        $ownerPanel = Filament::getPanel('owner');
        $appPanel = Filament::getPanel('app');

        $this->assertContains(BranchResource::class, $ownerPanel->getResources());
        $this->assertSame(Branch::class, $appPanel->getTenantModel());
    }
}
