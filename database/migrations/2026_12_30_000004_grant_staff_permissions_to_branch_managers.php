<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Branch managers run their outlet day to day, so they manage the
     * cashiers, operators, and couriers of their own branches. The staff
     * resource, form, and UserPolicy already scope that access; only the
     * permission grant was missing, which hid the employee menu entirely.
     *
     * This grant is additive only: it inserts the two staff permissions for
     * the branch_manager role of every existing tenant and never removes or
     * overwrites other role-matrix customization. Owners can still revoke
     * either permission per tenant from the role permission matrix.
     *
     * @var array<int, string>
     */
    private array $slugs = ['staff.view', 'staff.manage'];

    /**
     * Permission catalog rows this migration depends on, mirroring
     * PermissionSeeder so the grants also land on installs where the
     * seeder has not run yet.
     *
     * @var array<string, array{name: string, group: string}>
     */
    private array $permissionCatalog = [
        'staff.view' => ['name' => 'Lihat Karyawan', 'group' => 'Karyawan'],
        'staff.manage' => ['name' => 'Kelola Karyawan', 'group' => 'Karyawan'],
    ];

    public function up(): void
    {
        $now = now();

        foreach ($this->permissionCatalog as $slug => $attributes) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $attributes['name'],
                'slug' => $slug,
                'group' => $attributes['group'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $permissionIds = DB::table('permissions')
            ->whereIn('slug', $this->slugs)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            foreach ($permissionIds as $permissionId) {
                DB::table('role_permissions')->insertOrIgnore([
                    'tenant_id' => $tenantId,
                    'role' => 'branch_manager',
                    'permission_id' => $permissionId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Remove exactly the grants up() creates. Permission catalog rows
        // are left in place: they may predate this migration or be
        // referenced by other role assignments.
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', $this->slugs)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        DB::table('role_permissions')
            ->where('role', 'branch_manager')
            ->whereIn('permission_id', $permissionIds)
            ->delete();
    }
};
