<?php

namespace Tests\Feature;

use App\Filament\App\Pages\PointOfSale;
use App\Filament\App\Resources\CourierTasks\CourierTaskResource;
use App\Filament\App\Resources\CustomerMemberships\CustomerMembershipResource;
use App\Models\Branch;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DefaultRolePermissionService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TenantRolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DefaultRolePermissionSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_tenant_receives_default_role_permissions_including_cashier_pos_access(): void
    {
        $this->seed(PermissionSeeder::class);

        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();

        $this->actingAs($cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        $this->assertTrue(PointOfSale::canAccess());

        $this->assertDatabaseHas('role_permissions', [
            'tenant_id' => $tenant->getKey(),
            'role' => 'cashier',
            'permission_id' => Permission::query()->where('slug', 'orders.handover')->value('id'),
        ]);

        $this->assertDatabaseHas('role_permissions', [
            'tenant_id' => $tenant->getKey(),
            'role' => 'operator',
            'permission_id' => Permission::query()->where('slug', 'workshop.queue.update')->value('id'),
        ]);

        $this->assertDatabaseHas('role_permissions', [
            'tenant_id' => $tenant->getKey(),
            'role' => 'courier',
            'permission_id' => Permission::query()->where('slug', 'courier_tasks.update')->value('id'),
        ]);

        foreach (['staff.view', 'staff.manage'] as $slug) {
            $this->assertDatabaseHas('role_permissions', [
                'tenant_id' => $tenant->getKey(),
                'role' => 'branch_manager',
                'permission_id' => Permission::query()->where('slug', $slug)->value('id'),
            ]);
        }
    }

    public function test_seeder_backfills_existing_tenants_without_overwriting_customized_role_permissions(): void
    {
        $this->seed(PermissionSeeder::class);

        $tenant = Tenant::factory()->create();
        $cashierPermission = Permission::query()->where('slug', 'orders.view')->firstOrFail();

        RolePermission::withoutGlobalScopes()
            ->where('tenant_id', $tenant->getKey())
            ->where('role', 'cashier')
            ->delete();

        RolePermission::query()->create([
            'tenant_id' => $tenant->getKey(),
            'role' => 'cashier',
            'permission_id' => $cashierPermission->getKey(),
        ]);

        $this->seed(TenantRolePermissionSeeder::class);

        $this->assertSame(
            [$cashierPermission->getKey()],
            RolePermission::query()
                ->where('tenant_id', $tenant->getKey())
                ->where('role', 'cashier')
                ->orderBy('permission_id')
                ->pluck('permission_id')
                ->all(),
        );

        $operatorPermission = Permission::query()->where('slug', 'workshop.queue.update')->firstOrFail();

        $this->assertDatabaseHas('role_permissions', [
            'tenant_id' => $tenant->getKey(),
            'role' => 'operator',
            'permission_id' => $operatorPermission->getKey(),
        ]);

        app(DefaultRolePermissionService::class)->provision($tenant->fresh());

        $this->assertSame(
            [$cashierPermission->getKey()],
            RolePermission::query()
                ->where('tenant_id', $tenant->getKey())
                ->where('role', 'cashier')
                ->orderBy('permission_id')
                ->pluck('permission_id')
                ->all(),
        );
    }

    public function test_cashier_and_branch_manager_defaults_include_membership_management(): void
    {
        $this->seed(PermissionSeeder::class);

        $tenant = Tenant::factory()->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $operator = User::factory()->for($tenant)->withRole('operator')->create();
        $courier = User::factory()->for($tenant)->withRole('courier')->create();

        // Membership activation lives in the app panel and is guarded by
        // memberships.view (access) + memberships.manage (activate), so
        // both front-line roles need the pair by default.
        foreach ([$cashier, $manager] as $user) {
            $this->assertTrue($user->hasPermissionTo('memberships.view'), $user->role);
            $this->assertTrue($user->hasPermissionTo('memberships.manage'), $user->role);

            $this->actingAs($user);
            $this->assertTrue(CustomerMembershipResource::canAccess(), $user->role);
            $this->assertTrue(CustomerMembershipResource::canCreate(), $user->role);
        }

        foreach ([$operator, $courier] as $user) {
            $this->assertFalse($user->hasPermissionTo('memberships.manage'), $user->role);
        }
    }

    public function test_cashier_and_branch_manager_defaults_include_cancellation_request_but_not_direct_cancel(): void
    {
        $this->seed(PermissionSeeder::class);

        $tenant = Tenant::factory()->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $operator = User::factory()->for($tenant)->withRole('operator')->create();
        $courier = User::factory()->for($tenant)->withRole('courier')->create();

        // Cashiers face the customer who wants to cancel, so they may file
        // a cancellation request by default; approval (orders.cancel)
        // stays with the owner / permitted branch manager.
        foreach ([$cashier, $manager] as $user) {
            $this->assertTrue($user->hasPermissionTo('orders.cancel.request'), $user->role);
            $this->assertFalse($user->hasPermissionTo('orders.cancel'), $user->role);
        }

        foreach ([$operator, $courier] as $user) {
            $this->assertFalse($user->hasPermissionTo('orders.cancel.request'), $user->role);
            $this->assertFalse($user->hasPermissionTo('orders.cancel'), $user->role);
        }
    }

    public function test_courier_defaults_are_least_privilege_and_cashier_can_manage_courier_tasks(): void
    {
        $this->seed(PermissionSeeder::class);

        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $courier = User::factory()->for($tenant)->withRole('courier')->create();
        $courier->branches()->attach($branch);
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);

        foreach (['orders.create', 'orders.view', 'customers.manage', 'services.manage', 'expenses.create', 'cash_drawer_requests.create', 'courier_tasks.manage'] as $slug) {
            $this->assertFalse($courier->hasPermissionTo($slug), $slug);
        }

        $this->assertTrue($courier->hasPermissionTo('courier_tasks.view'));
        $this->assertTrue($courier->hasPermissionTo('courier_tasks.update'));
        $this->assertTrue($courier->hasPermissionTo('attendance.view'));
        $this->assertTrue($cashier->hasPermissionTo('courier_tasks.manage'));
        $this->assertTrue($cashier->hasPermissionTo('attendance.view'));

        $this->actingAs($courier);
        $this->assertFalse(PointOfSale::canAccess());
        $this->assertTrue(CourierTaskResource::canAccess());

        $this->actingAs($cashier);
        $this->assertTrue(CourierTaskResource::canAccess());
    }
}
