<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courier_tasks', function (Blueprint $table): void {
            // COD (UAT-055): cash the courier collected from the customer on
            // delivery, the balance-due snapshot at collection time, and the
            // cashier deposit confirmation that posts the cash payment.
            $table->decimal('cod_amount', 15, 2)->nullable()->after('proof_thumbnail_path');
            $table->decimal('cod_balance_due', 15, 2)->nullable()->after('cod_amount');
            $table->string('cod_deposit_status', 20)->default('not_required')->after('cod_balance_due');
            $table->decimal('cod_deposited_amount', 15, 2)->nullable()->after('cod_deposit_status');
            $table->timestamp('cod_deposited_at')->nullable()->after('cod_deposited_amount');
            $table->foreignId('cod_deposited_by')->nullable()->after('cod_deposited_at')
                ->constrained('users')->nullOnDelete();
            $table->foreignId('cod_payment_id')->nullable()->after('cod_deposited_by')
                ->constrained('payments')->nullOnDelete();

            $table->index(['tenant_id', 'cod_deposit_status'], 'courier_tasks_tenant_cod_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('courier_tasks', function (Blueprint $table): void {
            $table->dropIndex('courier_tasks_tenant_cod_status_idx');
            $table->dropConstrainedForeignId('cod_payment_id');
            $table->dropConstrainedForeignId('cod_deposited_by');
            $table->dropColumn([
                'cod_amount',
                'cod_balance_due',
                'cod_deposit_status',
                'cod_deposited_amount',
                'cod_deposited_at',
            ]);
        });
    }
};
