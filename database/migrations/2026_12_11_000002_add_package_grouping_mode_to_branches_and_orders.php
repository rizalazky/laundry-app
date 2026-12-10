<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->string('package_grouping_mode', 20)->default('operator')->after('is_workshop');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('package_grouping_mode_snapshot', 20)->default('operator')->after('branch_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('package_grouping_mode_snapshot');
        });

        Schema::table('branches', function (Blueprint $table): void {
            $table->dropColumn('package_grouping_mode');
        });
    }
};
