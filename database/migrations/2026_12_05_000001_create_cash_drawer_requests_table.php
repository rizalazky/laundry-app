<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_drawer_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('requested_by');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->unsignedBigInteger('fulfilled_by')->nullable();
            $table->unsignedBigInteger('source_bank_id')->nullable();
            $table->decimal('amount', 15, 2);
            $table->text('purpose');
            $table->string('status', 20)->default('pending');
            $table->text('review_note')->nullable();
            $table->string('reference_number', 100)->nullable();
            $table->timestamp('requested_at');
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('fulfilled_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'reference_number'], 'cash_drawer_requests_tenant_reference_unique');
            $table->index(['tenant_id', 'status', 'requested_at'], 'cash_drawer_requests_status_date_index');
            $table->index(['tenant_id', 'branch_id', 'requested_at'], 'cash_drawer_requests_branch_date_index');

            $table->foreign(['branch_id', 'tenant_id'], 'cash_drawer_requests_branch_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('branches')->restrictOnDelete();
            $table->foreign(['source_bank_id', 'tenant_id'], 'cash_drawer_requests_bank_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('bank_accounts')->restrictOnDelete();
            $table->foreign('requested_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('approved_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('fulfilled_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_drawer_requests');
    }
};
