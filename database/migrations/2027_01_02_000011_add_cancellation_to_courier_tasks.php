<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record who cancelled a courier task and why. Pending tasks are
     * auto-cancelled when their order is cancelled (the actor is whoever
     * cancelled the order, the reason references the order cancellation);
     * manual task cancellations record the actor too. Nullable: tasks
     * cancelled before these columns existed have no recorded actor, and
     * the actor account may later be removed.
     */
    public function up(): void
    {
        Schema::table('courier_tasks', function (Blueprint $table): void {
            $table->timestamp('cancelled_at')->nullable()->after('completed_at');
            $table->unsignedBigInteger('cancelled_by')->nullable()->after('cancelled_at');
            $table->text('cancel_reason')->nullable()->after('cancelled_by');
        });

        // SQLite rebuilds the table to add a foreign key; keep the same
        // constraint as the orders.cancelled_by migration.
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('courier_tasks', function (Blueprint $table): void {
                $table->foreign('cancelled_by')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE courier_tasks DROP COLUMN cancel_reason');
            DB::statement('ALTER TABLE courier_tasks DROP COLUMN cancelled_by');
            DB::statement('ALTER TABLE courier_tasks DROP COLUMN cancelled_at');

            return;
        }

        Schema::table('courier_tasks', function (Blueprint $table): void {
            $table->dropForeign(['cancelled_by']);
            $table->dropColumn(['cancelled_at', 'cancelled_by', 'cancel_reason']);
        });
    }
};
