<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Support\\Facades\\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Ensure existing tenants have the clearing account used by gateway payments.
        $now = now();

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            DB::table('chart_of_accounts')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'code' => '1020',
                'name' => 'Saldo QRIS / E-Wallet',
                'account_type' => 'asset',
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
