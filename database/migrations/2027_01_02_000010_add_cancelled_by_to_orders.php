<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record who executed a cancellation (the approver for an approved
     * request, or the owner / permitted manager for a direct cancel) so
     * the order detail can show who cancelled it and why. Nullable:
     * orders cancelled before this column existed have no recorded actor,
     * and the actor account may later be removed.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('cancelled_by')->nullable()->after('cancelled_at');
        });

        // SQLite rebuilds the table to add a foreign key. That rebuild is
        // incompatible with the existing order-protection triggers (same
        // constraint as the workshop_id migration).
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('orders', function (Blueprint $table): void {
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
            DB::statement('ALTER TABLE orders DROP COLUMN cancelled_by');

            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropForeign(['cancelled_by']);
            $table->dropColumn('cancelled_by');
        });
    }
};
