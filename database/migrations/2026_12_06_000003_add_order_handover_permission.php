<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSION = [
        'name' => 'Serahkan Pesanan ke Pelanggan',
        'slug' => 'orders.handover',
        'group' => 'Pesanan',
    ];

    public function up(): void
    {
        DB::table('permissions')->updateOrInsert(
            ['slug' => self::PERMISSION['slug']],
            [...self::PERMISSION, 'created_at' => now(), 'updated_at' => now()],
        );

        $permissionId = DB::table('permissions')->where('slug', self::PERMISSION['slug'])->value('id');

        $cashierPrerequisites = DB::table('permissions')
            ->whereIn('slug', ['orders.view', 'orders.payment'])
            ->pluck('id', 'slug');

        if (isset($cashierPrerequisites['orders.view'], $cashierPrerequisites['orders.payment'])) {
            $tenantIds = DB::table('role_permissions as view_permission')
                ->join('role_permissions as payment_permission', function ($join): void {
                    $join->on('payment_permission.tenant_id', '=', 'view_permission.tenant_id')
                        ->on('payment_permission.role', '=', 'view_permission.role');
                })
                ->where('view_permission.role', 'cashier')
                ->where('view_permission.permission_id', $cashierPrerequisites['orders.view'])
                ->where('payment_permission.permission_id', $cashierPrerequisites['orders.payment'])
                ->pluck('view_permission.tenant_id')
                ->unique();

            foreach ($tenantIds as $tenantId) {
                DB::table('role_permissions')->insertOrIgnore([
                    'tenant_id' => $tenantId,
                    'role' => 'cashier',
                    'permission_id' => $permissionId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $managerPrerequisites = DB::table('permissions')
            ->whereIn('slug', ['orders.view', 'orders.update'])
            ->pluck('id', 'slug');

        if (isset($managerPrerequisites['orders.view'], $managerPrerequisites['orders.update'])) {
            $tenantIds = DB::table('role_permissions as view_permission')
                ->join('role_permissions as update_permission', function ($join): void {
                    $join->on('update_permission.tenant_id', '=', 'view_permission.tenant_id')
                        ->on('update_permission.role', '=', 'view_permission.role');
                })
                ->where('view_permission.role', 'branch_manager')
                ->where('view_permission.permission_id', $managerPrerequisites['orders.view'])
                ->where('update_permission.permission_id', $managerPrerequisites['orders.update'])
                ->pluck('view_permission.tenant_id')
                ->unique();

            foreach ($tenantIds as $tenantId) {
                DB::table('role_permissions')->insertOrIgnore([
                    'tenant_id' => $tenantId,
                    'role' => 'branch_manager',
                    'permission_id' => $permissionId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('slug', self::PERMISSION['slug'])->value('id');

        if ($permissionId !== null) {
            DB::table('role_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }
    }
};
