<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courier_tasks', function (Blueprint $table): void {
            $table->string('recipient_name')->nullable()->after('notes');
            $table->string('proof_photo_path')->nullable()->after('recipient_name');
            $table->string('proof_thumbnail_path')->nullable()->after('proof_photo_path');
        });
    }

    public function down(): void
    {
        Schema::table('courier_tasks', function (Blueprint $table): void {
            $table->dropColumn(['recipient_name', 'proof_photo_path', 'proof_thumbnail_path']);
        });
    }
};
