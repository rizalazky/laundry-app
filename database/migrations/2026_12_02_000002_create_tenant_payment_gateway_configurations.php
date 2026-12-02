<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_payment_gateway_configurations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32)->default('midtrans');
            $table->string('environment', 16);
            $table->text('server_key')->nullable();
            $table->text('client_key')->nullable();
            $table->text('signature_secret_key')->nullable();
            $table->boolean('is_active')->default(false);
            $table->timestamp('last_connection_test_at')->nullable();
            $table->string('last_connection_test_status', 24)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'provider', 'environment'], 'tenant_gateway_environment_unique');
            $table->index(['tenant_id', 'provider', 'is_active'], 'tenant_gateway_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_payment_gateway_configurations');
    }
};
