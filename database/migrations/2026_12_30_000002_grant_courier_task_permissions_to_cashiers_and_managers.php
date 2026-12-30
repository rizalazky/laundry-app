<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<string, array<int, string>> */
    private array $grants = [
        'cashier' => ['courier_tasks.view', 'courier_tasks.manage', 'attendance.view'],
        'branch_manager' => ['courier_tasks.view', 'courier_tasks.manage', 'courier_tasks.update', 'attendance.view'],
        'operator' => ['attendance.view'],
        'courier' => ['dashboard.view', 'courier_tasks.view', 'courier_tasks.update', 'attendance.view'],
    ];

    public function up(): void
    {
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', collect($this->grants)->flatten()->unique()->all())
            ->pluck('id', 'slug')
            ->map(fn ($id): int => (int) $id)
            ->all();

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            foreach ($this->grants as $role => $slugs) {
                foreach ($slugs as $slug) {
                    if (! isset($permissionIds[$slug])) {
                        continue;
                    }

                    DB::table('role_permissions')->insertOrIgnore([
                        'tenant_id' => $tenantId,
                        'role' => $role,
                        'permission_id' => $permissionIds[$slug] ?? null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', ['courier_tasks.view', 'courier_tasks.manage'])
            ->pluck('id');

        DB::table('role_permissions')
            ->where('role', 'cashier')
            ->whereIn('permission_id', $permissionIds)
            ->delete();
    }
};
