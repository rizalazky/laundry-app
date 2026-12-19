<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->string('payment_source_type', 20)->nullable()->after('unit_cost');
            $table->unsignedBigInteger('bank_account_id')->nullable()->after('payment_source_type');
            $table->decimal('purchase_total_cost', 15, 2)->nullable()->after('bank_account_id');

            $table->index(
                ['tenant_id', 'payment_source_type', 'created_at'],
                'stock_movements_tenant_payment_source_created_index',
            );
            $table->foreign(['bank_account_id', 'tenant_id'], 'stock_movements_bank_account_tenant_foreign')
                ->references(['id', 'tenant_id'])
                ->on('bank_accounts')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropForeign('stock_movements_bank_account_tenant_foreign');
            $table->dropIndex('stock_movements_tenant_payment_source_created_index');
            $table->dropColumn(['payment_source_type', 'bank_account_id', 'purchase_total_cost']);
        });
    }
};
