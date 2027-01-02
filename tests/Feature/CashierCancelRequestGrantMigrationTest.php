<?php

namespace Tests\Feature;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CashierCancelRequestGrantMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_grant_migration_lets_existing_tenant_cashiers_request_cancellation_without_touching_other_grants(): void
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
            'migrations/2027_01_02_000009_grant_cancel_request_permission_to_cashiers.php'
        );
        $migration->up();

        $granted = fn (int $tenantId, string $role, string $slug): bool => DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.tenant_id', $tenantId)
            ->where('role_permissions.role', $role)
            ->where('permissions.slug', $slug)
            ->exists();

        foreach ([$tenant->id, $otherTenant->id] as $tenantId) {
            // Cashiers may request cancellation; approving stays with the
            // owner / permitted branch manager, so orders.cancel is not
            // granted to cashiers or anyone else by this migration.
            $this->assertTrue($granted($tenantId, 'cashier', 'orders.cancel.request'));
            $this->assertFalse($granted($tenantId, 'cashier', 'orders.cancel'));
            $this->assertFalse($granted($tenantId, 'operator', 'orders.cancel.request'));
            $this->assertFalse($granted($tenantId, 'courier', 'orders.cancel.request'));
        }

        // Owner customization is preserved.
        $this->assertTrue($granted($tenant->id, 'operator', 'orders.view'));

        $migration->down();

        $this->assertFalse($granted($tenant->id, 'cashier', 'orders.cancel.request'));
        $this->assertFalse($granted($otherTenant->id, 'cashier', 'orders.cancel.request'));
        $this->assertTrue($granted($tenant->id, 'operator', 'orders.view'));
        // Catalog rows stay; other assignments may reference them.
        $this->assertDatabaseHas('permissions', ['slug' => 'orders.cancel.request']);
    }
}
