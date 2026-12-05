<?php

namespace Tests\Feature;

use App\Filament\App\Pages\BranchManagerDashboard;
use App\Filament\App\Pages\CashierDashboard;
use App\Filament\App\Pages\CourierDashboard;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\ProductionDashboard;
use App\Filament\App\Widgets\CashierDashboardOverview;
use App\Filament\App\Widgets\CompanyFinancialSummary;
use App\Filament\App\Widgets\RecentOrderActivity;
use App\Filament\App\Widgets\StaffDashboardOverview;
use App\Filament\App\Widgets\TodayAttendanceSummary;
use App\Models\Branch;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardPermissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_staff_role_has_its_own_dashboard_without_owner_dashboard_permission(): void
    {
        $tenant = Tenant::factory()->create();

        $dashboards = [
            'branch_manager' => BranchManagerDashboard::class,
            'cashier' => CashierDashboard::class,
            'operator' => ProductionDashboard::class,
            'courier' => CourierDashboard::class,
        ];

        foreach ($dashboards as $role => $dashboardClass) {
            $user = User::factory()->for($tenant)->withRole($role)->create();

            $this->actingAs($user);

            $this->assertTrue(Dashboard::canAccess());
            $this->assertTrue($dashboardClass::canAccess());
            $this->assertTrue(StaffDashboardOverview::canView());
        }
    }

    public function test_staff_can_open_the_panel_root_dashboard_without_dashboard_permission(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['code' => 'STAFF-01']);
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);

        $this->actingAs($cashier)
            ->get('/app/STAFF-01')
            ->assertOk();
    }

    public function test_inactive_staff_cannot_access_dashboard_even_with_permission(): void
    {
        $tenant = Tenant::factory()->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create([
            'is_active' => false,
        ]);

        $this->grantPermission($tenant, 'cashier', 'dashboard.view');
        $this->actingAs($cashier);

        $this->assertFalse(Dashboard::canAccess());
    }

    public function test_tenant_owner_keeps_dashboard_access_without_matrix_assignment(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);

        $this->assertTrue(Dashboard::canAccess());
    }


    public function test_dashboard_access_is_denied_after_authenticated_user_is_deactivated(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);

        // Keep Auth's in-memory owner active while persisting deactivation.
        User::query()->whereKey($owner->getKey())->update(['is_active' => false]);

        $this->assertFalse(Dashboard::canAccess());
    }


    public function test_dashboard_widgets_reject_a_stale_actor_after_deactivation(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);

        User::query()->whereKey($owner->getKey())->update(['is_active' => false]);

        $this->assertFalse(CompanyFinancialSummary::canView());
        $this->assertFalse(RecentOrderActivity::canView());
        $this->assertFalse(TodayAttendanceSummary::canView());
    }


    private function grantPermission(Tenant $tenant, string $role, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => 'Lihat Dashboard', 'group' => 'Dashboard'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $tenant->id,
            'role' => $role,
            'permission_id' => $permission->id,
        ]);
    }
    public function test_staff_dashboard_does_not_render_owner_financial_or_company_widgets(): void
    {
        $tenant = Tenant::factory()->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();

        $this->actingAs($cashier);

        $this->assertTrue(StaffDashboardOverview::canView());
        $this->assertFalse(CompanyFinancialSummary::canView());
        $this->assertFalse(RecentOrderActivity::canView());
        $this->assertFalse(TodayAttendanceSummary::canView());
    }


    public function test_cashier_dashboard_widget_is_exclusive_to_cashier_role(): void
    {
        $tenant = Tenant::factory()->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();

        $this->actingAs($cashier);
        $this->assertTrue(CashierDashboardOverview::canView());

        $this->actingAs($manager);
        $this->assertFalse(CashierDashboardOverview::canView());
    }
}
