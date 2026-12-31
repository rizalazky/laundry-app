<?php

namespace Tests\Feature;

use App\Enums\CourierTaskStatus;
use App\Enums\CourierTaskType;
use App\Enums\OrderStatus;
use App\Filament\App\Pages\BranchManagerDashboard;
use App\Filament\App\Pages\CashierDashboard;
use App\Filament\App\Pages\CourierDashboard;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\ProductionDashboard;
use App\Filament\App\Resources\Attendances\AttendanceResource;
use App\Filament\App\Widgets\CashierDashboardOverview;
use App\Filament\App\Widgets\CompanyFinancialSummary;
use App\Filament\App\Widgets\RecentOrderActivity;
use App\Filament\App\Widgets\StaffDashboardOverview;
use App\Filament\App\Widgets\TodayAttendanceSummary;
use App\Models\Branch;
use App\Models\CourierTask;
use App\Models\Customer;
use App\Models\InventoryItem;
use App\Models\LocationStock;
use App\Models\Order;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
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

    public function test_courier_and_manager_dashboards_show_real_stats_instead_of_a_blank_panel(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $order = Order::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
        ]);
        $courier = User::factory()->for($tenant)->withRole('courier')->create();
        $courier->branches()->attach($branch);
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($branch);

        CourierTask::query()->create([
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'courier_id' => $courier->id,
            'created_by' => $manager->id,
            'task_type' => CourierTaskType::Pickup,
            'address' => 'Jl. Mawar No. 10',
            'status' => CourierTaskStatus::Assigned,
        ]);

        $stats = function (User $user): array {
            $this->actingAs($user);
            $widget = new StaffDashboardOverview;
            $method = new \ReflectionMethod($widget, 'getStats');

            return collect($method->invoke($widget))
                ->map(fn ($stat): string => $stat->getLabel().'='.$stat->getValue())
                ->all();
        };

        $this->assertContains('Tugas Aktif=1', $stats($courier));
        $this->assertContains('Selesai Hari Ini=0', $stats($courier));
        $this->assertContains('Order Hari Ini=1', $stats($manager));
        $this->assertContains('Siap Diambil=0', $stats($manager));
    }

    public function test_courier_can_access_attendance_from_dashboard_shortcut(): void
    {
        $tenant = Tenant::factory()->create();
        $courier = User::factory()->for($tenant)->withRole('courier')->create();
        $this->grantPermission($tenant, 'courier', 'attendance.view');

        $this->actingAs($courier);

        $this->assertTrue(AttendanceResource::canAccess());
    }

    public function test_staff_loses_attendance_access_when_attendance_view_is_revoked(): void
    {
        $tenant = Tenant::factory()->create();
        $courier = User::factory()->for($tenant)->withRole('courier')->create();
        $this->grantPermission($tenant, 'courier', 'attendance.view');

        $this->actingAs($courier);
        $this->assertTrue(AttendanceResource::canAccess());

        RolePermission::query()
            ->where('tenant_id', $tenant->id)
            ->where('role', 'courier')
            ->whereHas('permission', fn ($query) => $query->where('slug', 'attendance.view'))
            ->delete();

        $this->assertFalse(AttendanceResource::canAccess());
    }

    public function test_owner_and_manager_keep_attendance_access(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $this->grantPermission($tenant, 'branch_manager', 'staff.view');

        $this->actingAs($owner);
        $this->assertTrue(AttendanceResource::canAccess());

        $this->actingAs($manager);
        $this->assertTrue(AttendanceResource::canAccess());
    }

    public function test_courier_dashboard_only_counts_tasks_in_accessible_branches(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $otherBranch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $order = Order::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $otherBranch->id,
            'customer_id' => $customer->id,
        ]);
        $courier = User::factory()->for($tenant)->withRole('courier')->create();
        $courier->branches()->attach($branch);

        CourierTask::query()->create([
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'courier_id' => $courier->id,
            'created_by' => $courier->id,
            'task_type' => CourierTaskType::Pickup,
            'address' => 'Jl. Mawar No. 10',
            'status' => CourierTaskStatus::Assigned,
        ]);

        $this->actingAs($courier);
        $widget = new StaffDashboardOverview;
        $method = new \ReflectionMethod($widget, 'getStats');
        $stats = collect($method->invoke($widget))
            ->map(fn ($stat): string => $stat->getLabel().'='.$stat->getValue())
            ->all();

        $this->assertContains('Tugas Aktif=0', $stats);
        $this->assertContains('Tugas Berikutnya=—', $stats);
    }

    public function test_manager_low_stock_only_counts_accessible_branches(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $otherBranch = Branch::factory()->for($tenant)->create();
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($branch);

        $item = InventoryItem::query()->create([
            'tenant_id' => $tenant->id,
            'sku' => 'DET-001',
            'name' => 'Detergen',
            'unit' => 'Kilogram',
            'item_category' => 'raw_material',
            'min_stock' => 5,
        ]);
        // Plenty of stock, but only in a branch the manager cannot access.
        LocationStock::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $otherBranch->id,
            'inventory_item_id' => $item->id,
            'quantity' => 100,
        ]);

        $this->actingAs($manager);
        $widget = new StaffDashboardOverview;
        $method = new \ReflectionMethod($widget, 'getStats');
        $stats = collect($method->invoke($widget))
            ->map(fn ($stat): string => $stat->getLabel().'='.$stat->getValue())
            ->all();

        $this->assertContains('Stok Rendah=1', $stats);
    }

    public function test_manager_receivables_include_completed_orders_that_are_not_paid_off(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($branch);

        // Handed over (completed) but only partly paid: still a receivable.
        Order::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'status' => OrderStatus::Completed,
            'total' => 50000,
            'paid_amount' => 20000,
        ]);
        // Cancelled orders never count, even when unpaid.
        Order::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'status' => OrderStatus::Cancelled,
            'total' => 70000,
            'paid_amount' => 0,
        ]);

        $this->actingAs($manager);
        $widget = new StaffDashboardOverview;
        $method = new \ReflectionMethod($widget, 'getStats');
        $stats = collect($method->invoke($widget))
            ->map(fn ($stat): string => $stat->getLabel().'='.$stat->getValue())
            ->all();

        $this->assertContains('Piutang=30.000', $stats);
    }

    public function test_dashboard_attendance_shortcut_hidden_without_attendance_permission(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);
        $courier = User::factory()->for($tenant)->withRole('courier')->create();
        $courier->branches()->attach($branch);

        $cashierShortcuts = function () use ($branch): array {
            Filament::setCurrentPanel('app');
            Filament::setTenant($branch);
            $widget = new CashierDashboardOverview;
            $method = new \ReflectionMethod($widget, 'getViewData');

            return collect($method->invoke($widget)['shortcuts'])->pluck('label')->all();
        };
        $courierStats = function (): array {
            $widget = new StaffDashboardOverview;
            $method = new \ReflectionMethod($widget, 'getStats');

            return collect($method->invoke($widget))->map(fn ($stat): string => $stat->getLabel())->all();
        };

        // Default role permissions include attendance.view; revoke it the
        // way an owner would in the permission matrix (UAT-076).
        RolePermission::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('role', ['cashier', 'courier'])
            ->whereHas('permission', fn ($query) => $query->where('slug', 'attendance.view'))
            ->delete();

        $this->actingAs($cashier);
        $this->assertNotContains('Presensi', $cashierShortcuts());

        $this->actingAs($courier);
        $this->assertNotContains('Presensi', $courierStats());

        $this->grantPermission($tenant, 'cashier', 'attendance.view');
        $this->grantPermission($tenant, 'courier', 'attendance.view');

        $this->actingAs($cashier);
        $this->assertContains('Presensi', $cashierShortcuts());

        $this->actingAs($courier);
        $this->assertContains('Presensi', $courierStats());
    }

    public function test_cashier_dashboard_attendance_section_hidden_without_attendance_permission(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);

        $renderWidget = function () use ($branch) {
            Filament::setCurrentPanel('app');
            Filament::setTenant($branch);

            return Livewire::test(CashierDashboardOverview::class);
        };

        // Revoke attendance.view the way an owner would in the permission
        // matrix (UAT-076): the attendance section and its button must go
        // too, not just the Presensi shortcut.
        RolePermission::query()
            ->where('tenant_id', $tenant->id)
            ->where('role', 'cashier')
            ->whereHas('permission', fn ($query) => $query->where('slug', 'attendance.view'))
            ->delete();

        $this->actingAs($cashier);
        $renderWidget()
            ->assertDontSee('Absensi Hari Ini')
            ->assertDontSee('Buka Presensi');

        $this->grantPermission($tenant, 'cashier', 'attendance.view');

        $this->actingAs($cashier);
        $renderWidget()
            ->assertSee('Absensi Hari Ini')
            ->assertSee('Buka Presensi');
    }
}
