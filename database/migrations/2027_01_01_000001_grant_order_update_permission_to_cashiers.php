<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Cashiers may correct an order before production starts (UAT-052),
     * which is guarded by the existing orders.update permission. New
     * tenants get it from DefaultRolePermissionService; existing tenants
     * need the grant backfilled because their role matrix is never
     * re-synced automatically.
     */
    public function up(): void
    {
        $now = now();

        DB::table('permissions')->insertOrIgnore([
            'name' => 'Ubah Status Pesanan',
            'slug' => 'orders.update',
            'group' => 'Pesanan',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $permissionId = DB::table('permissions')
            ->where('slug', 'orders.update')
            ->value('id');

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            DB::table('role_permissions')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'role' => 'cashier',
                'permission_id' => $permissionId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Intentionally not revoked: some tenants may have granted
        // orders.update to cashiers themselves before this migration,
        // and owners can revoke it from the permission matrix UI.
    }
};
