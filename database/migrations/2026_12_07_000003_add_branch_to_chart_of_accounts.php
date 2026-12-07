<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->unsignedBigInteger('branch_id')->nullable()->after('tenant_id');

            $table->unique(['tenant_id', 'branch_id'], 'chart_of_accounts_tenant_branch_unique');
            $table->index(['tenant_id', 'branch_id', 'account_type'], 'chart_of_accounts_branch_type_index');
            $table->foreign(['branch_id', 'tenant_id'], 'chart_of_accounts_branch_tenant_foreign')
                ->references(['id', 'tenant_id'])
                ->on('branches')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->dropForeign('chart_of_accounts_branch_tenant_foreign');
            $table->dropUnique('chart_of_accounts_tenant_branch_unique');
            $table->dropIndex('chart_of_accounts_branch_type_index');
            $table->dropColumn('branch_id');
        });
    }
};
