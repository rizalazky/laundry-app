<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->unsignedBigInteger('parent_id')->nullable()->after('tenant_id');
            $table->boolean('is_group')->default(false)->after('account_type');

            $table->index(['tenant_id', 'parent_id'], 'chart_of_accounts_tenant_parent_index');
            $table->foreign(['parent_id', 'tenant_id'], 'chart_of_accounts_parent_tenant_foreign')
                ->references(['id', 'tenant_id'])
                ->on('chart_of_accounts')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->dropForeign('chart_of_accounts_parent_tenant_foreign');
            $table->dropIndex('chart_of_accounts_tenant_parent_index');
            $table->dropColumn(['parent_id', 'is_group']);
        });
    }
};
