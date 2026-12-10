<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_packages', function (Blueprint $table): void {
            $table->timestamp('handed_over_at')->nullable()->after('name');
            $table->foreignId('handed_over_by')->nullable()->after('handed_over_at')
                ->constrained('users')->nullOnDelete();
        });

        Schema::create('order_package_handovers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_package_id')->constrained('order_packages')->restrictOnDelete();
            $table->foreignId('handed_over_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handed_over_at');
            $table->json('items_snapshot');
            $table->timestamps();
            $table->unique('order_package_id', 'order_package_handovers_package_unique');
            $table->index(['tenant_id', 'order_id', 'handed_over_at'], 'order_package_handovers_order_idx');
        });

        Schema::create('order_package_handover_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_package_handover_id')->constrained('order_package_handovers')->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->restrictOnDelete();
            $table->timestamps();
            $table->unique('order_item_id', 'order_package_handover_items_item_unique');
            $table->index(['tenant_id', 'order_id'], 'order_package_handover_items_order_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_package_handover_items');
        Schema::dropIfExists('order_package_handovers');
        Schema::table('order_packages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('handed_over_by');
            $table->dropColumn('handed_over_at');
        });
    }
};
