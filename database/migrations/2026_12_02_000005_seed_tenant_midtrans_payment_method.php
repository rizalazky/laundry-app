<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        foreach (DB::table('tenants')->select('id')->orderBy('id')->cursor() as $tenant) {
            DB::table('payment_methods')->insertOrIgnore([
                'tenant_id' => $tenant->id,
                'code' => 'midtrans',
                'name' => 'Pembayaran Online (Midtrans)',
                'category' => 'gateway',
                'processing_type' => 'gateway',
                'available_to_all_branches' => true,
                'is_builtin' => true,
                'is_active' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Payment method rows may already be referenced by append-only ledger entries.
        // Keep them in place rather than attempting to delete historical references.
    }
};
