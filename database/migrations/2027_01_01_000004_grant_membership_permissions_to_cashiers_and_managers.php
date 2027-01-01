<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Membership activation lives in the app panel and is guarded by
     * memberships.view (resource access) + memberships.manage (activate
     * action). Cashiers only had view by default and branch managers had
     * neither, while the owner panel is read-only for memberships — so no
     * default role could activate a membership without a manual grant.
     * New tenants get the pair from DefaultRolePermissionService; existing
     * tenants need it backfilled because their role matrix is never
     * re-synced automatically.
     *
     * This grant is additive only: it inserts the membership permissions
     * for the cashier and branch_manager roles of every existing tenant
     * and never removes or overwrites other role-matrix customization.
     * Owners can still revoke either permission per tenant from the role
     * permission matrix.
     *
     * @var array<string, array<int, string>>
     */
    private array $grants = [
        'cashier' => ['memberships.manage'],
        'branch_manager' => ['memberships.view', 'memberships.manage'],
    ];

    /**
     * Permission catalog rows this migration depends on, mirroring
     * PermissionSeeder so the grants also land on installs where the
     * seeder has not run yet.
     *
     * @var array<string, array{name: string, group: string}>
     */
    private array $permissionCatalog = [
        'memberships.view' => ['name' => 'Lihat Membership Pelanggan', 'group' => 'Pelanggan'],
        'memberships.manage' => ['name' => 'Kelola Membership Pelanggan', 'group' => 'Pelanggan'],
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
            ->whereIn('slug', array_keys($this->permissionCatalog))
            ->pluck('id', 'slug');

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            foreach ($this->grants as $role => $slugs) {
                foreach ($slugs as $slug) {
                    DB::table('role_permissions')->insertOrIgnore([
                        'tenant_id' => $tenantId,
                        'role' => $role,
                        'permission_id' => (int) $permissionIds[$slug],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Remove exactly the grants up() creates. Permission catalog rows
        // are left in place: they may predate this migration or be
        // referenced by other role assignments.
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', array_keys($this->permissionCatalog))
            ->pluck('id', 'slug');

        foreach ($this->grants as $role => $slugs) {
            DB::table('role_permissions')
                ->where('role', $role)
                ->whereIn('permission_id', collect($slugs)->map(fn (string $slug): int => (int) $permissionIds[$slug])->all())
                ->delete();
        }
    }
};
