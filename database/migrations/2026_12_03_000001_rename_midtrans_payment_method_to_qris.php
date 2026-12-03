<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('payment_methods')
            ->where('code', 'midtrans')
            ->where('is_builtin', true)
            ->update([
                'name' => 'QRIS (Midtrans)',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        DB::table('payment_methods')
            ->where('code', 'midtrans')
            ->where('is_builtin', true)
            ->update([
                'name' => 'Pembayaran Online (Midtrans)',
                'updated_at' => now(),
            ]);
    }
};
