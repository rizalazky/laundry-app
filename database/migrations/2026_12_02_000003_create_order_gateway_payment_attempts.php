<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_gateway_payment_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_method_id')->constrained('payment_methods')->restrictOnDelete();
            $table->string('provider', 32)->default('midtrans');
            $table->string('environment', 16);
            $table->string('provider_reference', 50)->unique();
            $table->string('provider_transaction_id')->nullable();
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3)->default('IDR');
            $table->string('status', 20)->default('creating');
            $table->string('payment_type', 40)->nullable();
            $table->string('redirect_url', 500)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->string('failure_reason', 500)->nullable();
            $table->json('provider_metadata')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'order_id', 'status'], 'order_gateway_order_status_idx');
            $table->index(['tenant_id', 'provider', 'environment', 'status'], 'order_gateway_attempt_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_gateway_payment_attempts');
    }
};
