<?php

namespace Tests\Feature;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CourierPermissionGrantMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_grant_migration_creates_missing_permission_rows_and_down_removes_its_grants(): void
    {
        $tenant = Tenant::factory()->create();

        // Simulate an install where PermissionSeeder never ran.
        DB::table('role_permissions')->delete();
        DB::table('permissions')->delete();

        $migration = require database_path(
            'migrations/2026_12_30_000002_grant_courier_task_permissions_to_cashiers_and_managers.php'
        );
        $migration->up();

        foreach (['dashboard.view', 'courier_tasks.view', 'courier_tasks.manage', 'courier_tasks.update', 'attendance.view'] as $slug) {
            $this->assertDatabaseHas('permissions', ['slug' => $slug]);
        }

        $granted = fn (string $role, string $slug): bool => DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.tenant_id', $tenant->id)
            ->where('role_permissions.role', $role)
            ->where('permissions.slug', $slug)
            ->exists();

        $this->assertTrue($granted('cashier', 'courier_tasks.manage'));
        $this->assertTrue($granted('branch_manager', 'courier_tasks.update'));
        $this->assertTrue($granted('operator', 'attendance.view'));
        $this->assertTrue($granted('courier', 'attendance.view'));

        $migration->down();

        $this->assertFalse($granted('cashier', 'courier_tasks.manage'));
        $this->assertFalse($granted('branch_manager', 'courier_tasks.update'));
        $this->assertFalse($granted('operator', 'attendance.view'));
        $this->assertFalse($granted('courier', 'attendance.view'));
        // Catalog rows stay; other assignments may reference them.
        $this->assertDatabaseHas('permissions', ['slug' => 'attendance.view']);
    }
}
