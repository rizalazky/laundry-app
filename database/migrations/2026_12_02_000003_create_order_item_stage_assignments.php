<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_item_stage_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained()->restrictOnDelete();
            $table->string('stage', 20);
            $table->foreignId('worker_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('worker_name_snapshot');
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('assigned_by_name_snapshot')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'order_item_id', 'stage', 'started_at'],
                'item_stage_assignments_item_stage_started_idx',
            );
            $table->index(
                ['tenant_id', 'worker_id', 'finished_at'],
                'item_stage_assignments_worker_active_idx',
            );
        });

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::statement(
                'CREATE UNIQUE INDEX item_stage_assignments_one_active_idx '
                .'ON order_item_stage_assignments (order_item_id, stage) WHERE finished_at IS NULL',
            );
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement(
                'ALTER TABLE order_item_stage_assignments '
                .'ADD active_slot TINYINT GENERATED ALWAYS AS '
                .'(CASE WHEN finished_at IS NULL THEN 1 ELSE NULL END) STORED',
            );
            DB::statement(
                'CREATE UNIQUE INDEX item_stage_assignments_one_active_idx '
                .'ON order_item_stage_assignments (order_item_id, stage, active_slot)',
            );
        } else {
            throw new RuntimeException("Item stage assignment constraints are not implemented for [{$driver}].");
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        DB::statement('DROP INDEX item_stage_assignments_one_active_idx'.($driver === 'mysql' || $driver === 'mariadb' ? ' ON order_item_stage_assignments' : ''));

        if ($driver === 'mysql' || $driver === 'mariadb') {
            Schema::table('order_item_stage_assignments', function (Blueprint $table): void {
                $table->dropColumn('active_slot');
            });
        }

        Schema::dropIfExists('order_item_stage_assignments');
    }
};
