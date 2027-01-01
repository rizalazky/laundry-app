<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Records how many points of a lot already expired, so a later full
     * refund withdraws only the rest and never subtracts twice (UAT-093).
     */
    public function up(): void
    {
        Schema::table('loyalty_point_lots', function (Blueprint $table): void {
            $table->unsignedInteger('points_expired')->default(0)->after('points_remaining');
        });

        // A reversal entry shares the order + rule of the earn entry it
        // withdraws, so the uniqueness guard must include the entry type.
        Schema::table('point_logs', function (Blueprint $table): void {
            $table->dropUnique('point_logs_order_rule_unique');
            $table->unique(
                ['transaction_id', 'loyalty_point_rule_id', 'type'],
                'point_logs_order_rule_type_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('point_logs', function (Blueprint $table): void {
            $table->dropUnique('point_logs_order_rule_type_unique');
            $table->unique(['transaction_id', 'loyalty_point_rule_id'], 'point_logs_order_rule_unique');
        });

        Schema::table('loyalty_point_lots', function (Blueprint $table): void {
            $table->dropColumn('points_expired');
        });
    }
};
