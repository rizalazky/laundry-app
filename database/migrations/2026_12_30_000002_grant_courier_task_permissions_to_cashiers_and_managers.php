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

    /**
     * Permission catalog rows this migration depends on, mirroring
     * PermissionSeeder so the grants also land on installs where the
     * seeder has not run yet.
     *
     * @var array<string, array{name: string, group: string}>
     */
    private array $permissionCatalog = [
        'dashboard.view' => ['name' => 'Lihat Dashboard', 'group' => 'Dashboard'],
        'courier_tasks.view' => ['name' => 'Lihat Tugas Kurir', 'group' => 'Operasional'],
        'courier_tasks.manage' => ['name' => 'Kelola Penugasan Kurir', 'group' => 'Operasional'],
        'courier_tasks.update' => ['name' => 'Perbarui Status Tugas Kurir', 'group' => 'Operasional'],
        'attendance.view' => ['name' => 'Lihat Presensi', 'group' => 'Karyawan'],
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
            ->whereIn('slug', collect($this->grants)->flatten()->unique()->all())
            ->pluck('id', 'slug')
            ->map(fn ($id): int => (int) $id)
            ->all();

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            foreach ($this->grants as $role => $slugs) {
                foreach ($slugs as $slug) {
                    DB::table('role_permissions')->insertOrIgnore([
                        'tenant_id' => $tenantId,
                        'role' => $role,
                        'permission_id' => $permissionIds[$slug],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Remove exactly the grants up() creates, for every role it grants.
        // Permission catalog rows are left in place: they may predate this
        // migration or be referenced by other role assignments.
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', collect($this->grants)->flatten()->unique()->all())
            ->pluck('id', 'slug')
            ->map(fn ($id): int => (int) $id)
            ->all();

        foreach ($this->grants as $role => $slugs) {
            DB::table('role_permissions')
                ->where('role', $role)
                ->whereIn('permission_id', collect($slugs)
                    ->map(fn (string $slug): ?int => $permissionIds[$slug] ?? null)
                    ->filter()
                    ->all())
                ->delete();
        }
    }
};
