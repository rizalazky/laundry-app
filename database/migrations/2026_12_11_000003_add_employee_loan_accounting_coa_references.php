<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_loans', function (Blueprint $table): void {
            $table->unsignedBigInteger('funding_coa_id')->nullable()->after('created_by');
            $table->string('idempotency_key', 128)->nullable()->after('funding_coa_id');
            $table->char('payload_hash', 64)->nullable()->after('idempotency_key');
            $table->unique(['tenant_id', 'idempotency_key'], 'employee_loans_tenant_idempotency_unique');
            $table->foreign(['funding_coa_id', 'tenant_id'], 'employee_loans_funding_coa_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('chart_of_accounts')
                ->restrictOnDelete();
        });

        Schema::table('employee_loan_repayments', function (Blueprint $table): void {
            $table->unsignedBigInteger('receiving_coa_id')->nullable()->after('recorded_by');
            $table->string('idempotency_key', 128)->nullable()->after('receiving_coa_id');
            $table->char('payload_hash', 64)->nullable()->after('idempotency_key');
            $table->unique(['tenant_id', 'idempotency_key'], 'employee_loan_repayments_tenant_idempotency_unique');
            $table->foreign(['receiving_coa_id', 'tenant_id'], 'employee_loan_repayments_receiving_coa_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('chart_of_accounts')
                ->restrictOnDelete();
        });

        Schema::table('payrolls', function (Blueprint $table): void {
            $table->unsignedBigInteger('payment_coa_id')->nullable()->after('net_salary');
            $table->foreign(['payment_coa_id', 'tenant_id'], 'payrolls_payment_coa_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('chart_of_accounts')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payrolls', function (Blueprint $table): void {
            $table->dropForeign('payrolls_payment_coa_tenant_fk');
            $table->dropColumn('payment_coa_id');
        });

        Schema::table('employee_loan_repayments', function (Blueprint $table): void {
            $table->dropUnique('employee_loan_repayments_tenant_idempotency_unique');
            $table->dropForeign('employee_loan_repayments_receiving_coa_tenant_fk');
            $table->dropColumn(['receiving_coa_id', 'idempotency_key', 'payload_hash']);
        });

        Schema::table('employee_loans', function (Blueprint $table): void {
            $table->dropUnique('employee_loans_tenant_idempotency_unique');
            $table->dropForeign('employee_loans_funding_coa_tenant_fk');
            $table->dropColumn(['funding_coa_id', 'idempotency_key', 'payload_hash']);
        });
    }
};
