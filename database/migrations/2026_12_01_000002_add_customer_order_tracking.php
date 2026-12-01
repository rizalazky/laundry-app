<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->text('tracking_token')->nullable();
            $table->char('tracking_token_hash', 64)->nullable()->unique();
            $table->timestamp('tracking_expires_at')->nullable();
            $table->timestamp('tracking_revoked_at')->nullable();
        });

        DB::table('orders')->select('id')->orderBy('id')->chunkById(100, function ($orders): void {
            foreach ($orders as $order) {
                $token = Str::random(64);

                DB::table('orders')->where('id', $order->id)->update([
                    'tracking_token' => Crypt::encryptString($token),
                    'tracking_token_hash' => hash('sha256', $token),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique(['tracking_token_hash']);
            $table->dropColumn([
                'tracking_token',
                'tracking_token_hash',
                'tracking_expires_at',
                'tracking_revoked_at',
            ]);
        });
    }
};
