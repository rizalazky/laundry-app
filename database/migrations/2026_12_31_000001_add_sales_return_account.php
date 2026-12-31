<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Ensure existing tenants have the Retur Penjualan contra-revenue
        // account used when a refund of recognized service revenue is paid
        // out (UAT-027). New tenants get it from EnsureDefaultChartOfAccounts.
        $now = now();

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            $parentId = DB::table('chart_of_accounts')
                ->where('tenant_id', $tenantId)
                ->where('code', 'G410')
                ->where('is_group', true)
                ->value('id');

            DB::table('chart_of_accounts')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'parent_id' => $parentId,
                'code' => '4060',
                'name' => 'Retur Penjualan',
                'account_type' => 'revenue',
                'is_group' => false,
                'is_system' => true,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Do not delete an account that may already be referenced by journal entries.
    }
};
