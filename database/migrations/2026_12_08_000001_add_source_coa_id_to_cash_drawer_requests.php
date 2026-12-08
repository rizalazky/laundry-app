<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_drawer_requests', function (Blueprint $table) {
            $table->foreignId('source_coa_id')
                ->nullable()
                ->after('source_bank_id')
                ->constrained('chart_of_accounts')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cash_drawer_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_coa_id');
        });
    }
};
