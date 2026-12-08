<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->updateOrInsert(
            ['slug' => 'expenses.create'],
            ['name' => 'Ajukan Pengeluaran Biaya', 'group' => 'Keuangan', 'created_at' => now(), 'updated_at' => now()],
        );

        $permissionId = DB::table('permissions')->where('slug', 'expenses.create')->value('id');
        $requestPermissionId = DB::table('permissions')->where('slug', 'cash_drawer_requests.create')->value('id');

        if ($permissionId === null || $requestPermissionId === null) {
            return;
        }

        $assignments = DB::table('role_permissions')
            ->where('permission_id', $requestPermissionId)
            ->whereIn('role', ['cashier', 'branch_manager'])
            ->get(['tenant_id', 'role']);

        foreach ($assignments as $assignment) {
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
        $permissionId = DB::table('permissions')->where('slug', 'expenses.create')->value('id');

        if ($permissionId !== null) {
            DB::table('role_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }
    }
};
