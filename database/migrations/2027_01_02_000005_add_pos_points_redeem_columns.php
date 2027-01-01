<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('point_rewards', function (Blueprint $table): void {
            // Rupiah discount granted when this reward is redeemed in POS.
            // Zero means the reward is a physical/item reward only and
            // cannot be redeemed as a POS discount (UAT-025).
            $table->decimal('discount_amount', 15, 2)->default(0)->after('points_required');
        });

        Schema::table('orders', function (Blueprint $table): void {
            // Snapshot id only (no FK): the reward may later be deleted,
            // the name/points/discount snapshots below stay authoritative.
            $table->unsignedBigInteger('point_reward_id')->nullable()->after('promo_discount');
            $table->string('point_reward_name_snapshot')->nullable()->after('point_reward_id');
            $table->unsignedInteger('points_redeemed')->default(0)->after('point_reward_name_snapshot');
            $table->decimal('point_discount', 15, 2)->default(0)->after('points_redeemed');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['point_reward_id', 'point_reward_name_snapshot', 'points_redeemed', 'point_discount']);
        });

        Schema::table('point_rewards', function (Blueprint $table): void {
            $table->dropColumn('discount_amount');
        });
    }
};
