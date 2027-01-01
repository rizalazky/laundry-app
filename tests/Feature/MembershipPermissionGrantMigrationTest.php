<?php

namespace Tests\Feature;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MembershipPermissionGrantMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_grant_migration_adds_membership_permissions_for_cashiers_and_managers_without_touching_other_grants(): void
    {
        $tenant = Tenant::factory()->create();
        $otherTenant = Tenant::factory()->create();

        // Simulate an install where PermissionSeeder never ran, plus an
        // owner customization that must survive the migration untouched.
        DB::table('role_permissions')->delete();
        DB::table('permissions')->delete();

        $customPermissionId = DB::table('permissions')->insertGetId([
            'name' => 'Lihat Pesanan',
            'slug' => 'orders.view',
            'group' => 'Pesanan',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('role_permissions')->insert([
            'tenant_id' => $tenant->id,
            'role' => 'operator',
            'permission_id' => $customPermissionId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path(
            'migrations/2027_01_01_000004_grant_membership_permissions_to_cashiers_and_managers.php'
        );
        $migration->up();

        $granted = fn (int $tenantId, string $role, string $slug): bool => DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.tenant_id', $tenantId)
            ->where('role_permissions.role', $role)
            ->where('permissions.slug', $slug)
            ->exists();

        foreach ([$tenant->id, $otherTenant->id] as $tenantId) {
            $this->assertTrue($granted($tenantId, 'cashier', 'memberships.manage'));
            $this->assertTrue($granted($tenantId, 'branch_manager', 'memberships.view'));
            $this->assertTrue($granted($tenantId, 'branch_manager', 'memberships.manage'));
            $this->assertFalse($granted($tenantId, 'operator', 'memberships.manage'));
            $this->assertFalse($granted($tenantId, 'courier', 'memberships.manage'));
        }

        // Owner customization is preserved.
        $this->assertTrue($granted($tenant->id, 'operator', 'orders.view'));

        $migration->down();

        $this->assertFalse($granted($tenant->id, 'cashier', 'memberships.manage'));
        $this->assertFalse($granted($tenant->id, 'branch_manager', 'memberships.view'));
        $this->assertFalse($granted($tenant->id, 'branch_manager', 'memberships.manage'));
        $this->assertTrue($granted($tenant->id, 'operator', 'orders.view'));
        // Catalog rows stay; other assignments may reference them.
        $this->assertDatabaseHas('permissions', ['slug' => 'memberships.manage']);
    }
}
