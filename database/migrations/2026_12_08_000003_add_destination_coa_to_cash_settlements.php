<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_deposit_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('target_coa_id')->nullable()->after('target_bank_id');
            $table->foreign(['target_coa_id', 'tenant_id'], 'cash_deposit_requests_coa_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('chart_of_accounts')->restrictOnDelete();
        });

        Schema::table('cash_settlements', function (Blueprint $table) {
            $table->unsignedBigInteger('target_coa_id')->nullable()->after('target_bank_id');
            $table->foreign(['target_coa_id', 'tenant_id'], 'cash_settlements_coa_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('chart_of_accounts')->restrictOnDelete();
            $table->unsignedBigInteger('target_bank_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('cash_settlements', function (Blueprint $table) {
            $table->dropForeign('cash_settlements_coa_tenant_foreign');
            $table->dropColumn('target_coa_id');
            $table->unsignedBigInteger('target_bank_id')->nullable(false)->change();
        });

        Schema::table('cash_deposit_requests', function (Blueprint $table) {
            $table->dropForeign('cash_deposit_requests_coa_tenant_foreign');
            $table->dropColumn('target_coa_id');
        });
    }
};
