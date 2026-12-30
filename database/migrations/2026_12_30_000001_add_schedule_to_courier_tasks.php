<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courier_tasks', function (Blueprint $table): void {
            $table->dateTime('scheduled_at')->nullable()->after('address');
            $table->text('notes')->nullable()->after('scheduled_at');
        });
    }

    public function down(): void
    {
        Schema::table('courier_tasks', function (Blueprint $table): void {
            $table->dropColumn(['scheduled_at', 'notes']);
        });
    }
};
