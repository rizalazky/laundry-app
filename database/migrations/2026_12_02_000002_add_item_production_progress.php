<?php

use App\Enums\OrderStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_item_progress', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->unique()->constrained()->restrictOnDelete();
            $table->string('status', 20)->default(OrderStatus::Received->value);
            $table->timestamps();

            $table->index(['tenant_id', 'order_id', 'status'], 'order_item_progress_tenant_order_status_idx');
        });

        Schema::create('order_item_status_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'order_item_id', 'created_at'], 'order_item_status_logs_item_created_idx');
            $table->index(['tenant_id', 'order_id', 'created_at'], 'order_item_status_logs_order_created_idx');
        });

        Schema::table('production_logs', function (Blueprint $table): void {
            $table->foreignId('order_item_id')->nullable()->after('order_id')
                ->constrained('order_items')->nullOnDelete();
            $table->index(
                ['tenant_id', 'order_item_id', 'started_at'],
                'production_logs_tenant_item_started_idx',
            );
        });

        DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->select([
                'orders.tenant_id',
                'orders.id as order_id',
                'order_items.id as order_item_id',
                'orders.status',
            ])
            ->orderBy('order_items.id')
            ->chunk(500, function ($items): void {
                $now = now();

                DB::table('order_item_progress')->insert(
                    $items->map(fn ($item): array => [
                        'tenant_id' => $item->tenant_id,
                        'order_id' => $item->order_id,
                        'order_item_id' => $item->order_item_id,
                        'status' => $item->status,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all(),
                );
            });
    }

    public function down(): void
    {
        Schema::table('production_logs', function (Blueprint $table): void {
            $table->dropIndex('production_logs_tenant_item_started_idx');
            $table->dropConstrainedForeignId('order_item_id');
        });

        Schema::dropIfExists('order_item_status_logs');
        Schema::dropIfExists('order_item_progress');
    }
};
