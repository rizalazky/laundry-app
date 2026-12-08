<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSION = [
        'name' => 'Ajukan Setoran Kas',
        'slug' => 'cash_settlements.request',
        'group' => 'Keuangan',
    ];

    public function up(): void
    {
        DB::table('permissions')->updateOrInsert(
            ['slug' => self::PERMISSION['slug']],
            [...self::PERMISSION, 'created_at' => now(), 'updated_at' => now()],
        );

        $permissionId = DB::table('permissions')
            ->where('slug', self::PERMISSION['slug'])
            ->value('id');

        $existingRequestPermissionId = DB::table('permissions')
            ->where('slug', 'cash_drawer_requests.create')
            ->value('id');

        if ($permissionId === null || $existingRequestPermissionId === null) {
            return;
        }

        // Keep the new request permission aligned with the existing cash-lane
        // request permission for tenants that already configured staff roles.
        $existingAssignments = DB::table('role_permissions')
            ->where('permission_id', $existingRequestPermissionId)
            ->whereIn('role', ['cashier', 'branch_manager'])
            ->get(['tenant_id', 'role']);

        foreach ($existingAssignments as $assignment) {
            DB::table('role_permissions')->insertOrIgnore([
                'tenant_id' => $assignment->tenant_id,
                'role' => $assignment->role,
                'permission_id' => $permissionId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')
            ->where('slug', self::PERMISSION['slug'])
            ->value('id');

        if ($permissionId !== null) {
            DB::table('role_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }
    }
};
