<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('scheduled_subscription_plan_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->foreignId('to_plan_id')->constrained('plans')->restrictOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('subscription_invoices')->nullOnDelete();
            $table->string('billing_interval', 20);
            $table->timestamp('effective_at');
            $table->string('status', 24)->default('scheduled');
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->index(['subscription_id', 'status', 'effective_at'], 'scheduled_plan_change_due_idx');
            $table->index(['tenant_id', 'status'], 'scheduled_plan_tenant_status_idx');
        });

        Schema::create('subscription_checkout_sessions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('plan_id')->constrained('plans')->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('subscription_invoices')->nullOnDelete();
            $table->foreignId('scheduled_plan_change_id')->nullable()->constrained('scheduled_subscription_plan_changes')->nullOnDelete();
            $table->string('billing_interval', 20);
            $table->string('change_type', 24);
            $table->string('status', 24)->default('review');
            $table->json('quote_snapshot');
            $table->timestamp('expires_at');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'created_at'], 'checkout_tenant_status_created_idx');
            $table->index(['status', 'expires_at'], 'checkout_status_expiry_idx');
            $table->index(['subscription_id', 'created_at'], 'checkout_sessions_subscription_created_idx');
        });

        Schema::create('subscription_checkout_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('checkout_session_id')->constrained('subscription_checkout_sessions')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 40);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['checkout_session_id', 'occurred_at'], 'checkout_events_session_occurred_idx');
            $table->index(['tenant_id', 'event_type', 'occurred_at'], 'checkout_events_tenant_type_occurred_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_checkout_events');
        Schema::dropIfExists('subscription_checkout_sessions');
        Schema::dropIfExists('scheduled_subscription_plan_changes');
    }
};
