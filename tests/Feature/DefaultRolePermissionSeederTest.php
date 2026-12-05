<?php

namespace Tests\Feature;

use App\Filament\App\Pages\PointOfSale;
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
}
