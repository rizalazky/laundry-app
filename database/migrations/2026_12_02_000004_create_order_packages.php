<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_packages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->timestamps();

            $table->unique(['order_id', 'code'], 'order_packages_order_code_unique');
            $table->index(['tenant_id', 'order_id'], 'order_packages_tenant_order_idx');
        });

        Schema::create('order_package_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_package_id')->constrained('order_packages')->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->restrictOnDelete();
            $table->timestamps();

            // Release 1: a whole OrderItem can belong to at most one package.
            // Future quantity allocations can replace this constraint with portions.
            $table->unique('order_item_id', 'order_package_items_item_unique');
            $table->unique(['order_package_id', 'order_item_id'], 'order_package_items_package_item_unique');
            $table->index(['tenant_id', 'order_id', 'order_package_id'], 'order_package_items_order_package_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_package_items');
        Schema::dropIfExists('order_packages');
    }
};
