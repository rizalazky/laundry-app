<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_deposit_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('requested_by');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->unsignedBigInteger('target_bank_id')->nullable();
            $table->unsignedBigInteger('settlement_id')->nullable();
            $table->decimal('amount', 15, 2);
            $table->decimal('verified_amount', 15, 2)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('review_note')->nullable();
            $table->string('reference_number', 100)->nullable();
            $table->timestamp('requested_at');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'settlement_id'], 'cash_deposit_requests_tenant_settlement_unique');
            $table->index(['tenant_id', 'status', 'requested_at'], 'cash_deposit_requests_status_date_index');
            $table->index(['tenant_id', 'branch_id', 'requested_at'], 'cash_deposit_requests_branch_date_index');

            $table->foreign(['branch_id', 'tenant_id'], 'cash_deposit_requests_branch_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('branches')->restrictOnDelete();
            $table->foreign(['target_bank_id', 'tenant_id'], 'cash_deposit_requests_bank_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('bank_accounts')->restrictOnDelete();
            $table->foreign('requested_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_deposit_requests');
    }
};
