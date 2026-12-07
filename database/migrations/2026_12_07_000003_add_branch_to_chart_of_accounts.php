<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->foreignId('branch_id')
                ->nullable()
                ->after('tenant_id')
                ->constrained('branches')
                ->nullOnDelete();

            $table->unique(['tenant_id', 'branch_id'], 'chart_of_accounts_tenant_branch_unique');
            $table->index(['tenant_id', 'branch_id', 'account_type'], 'chart_of_accounts_branch_type_index');
        });
    }

    public function down(): void
    {
        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->dropUnique('chart_of_accounts_tenant_branch_unique');
            $table->dropIndex('chart_of_accounts_branch_type_index');
            $table->dropColumn('branch_id');
        });
    }
};
