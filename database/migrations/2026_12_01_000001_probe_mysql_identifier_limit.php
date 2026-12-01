<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_subscription_invoice_schedule_snapshots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('subscription_invoice_schedule_reference_id');
            $table->index(['tenant_id', 'subscription_invoice_schedule_reference_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_subscription_invoice_schedule_snapshots');
    }
};
