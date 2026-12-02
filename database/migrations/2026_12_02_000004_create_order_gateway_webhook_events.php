<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_gateway_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider', 32);
            $table->string('provider_event_id', 64);
            $table->string('provider_reference', 50)->nullable();
            $table->string('event_type', 40)->nullable();
            $table->json('payload');
            $table->string('status', 20)->default('received');
            $table->unsignedInteger('processing_attempts')->default(0);
            $table->timestamp('processed_at')->nullable();
            $table->string('last_error', 100)->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_event_id'], 'order_gateway_webhook_event_unique');
            $table->index(['tenant_id', 'provider_reference'], 'order_gateway_webhook_ref_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_gateway_webhook_events');
    }
};
