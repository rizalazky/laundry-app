<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promos', function (Blueprint $table): void {
            // Opt-in (UAT-026): only promos the owner explicitly marks
            // auto-apply are applied in POS without a voucher code, so
            // existing promos keep their current behavior.
            $table->boolean('auto_apply')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('promos', function (Blueprint $table): void {
            $table->dropColumn('auto_apply');
        });
    }
};
