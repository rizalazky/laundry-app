<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Manual mass invoices are created by the owner from selected orders and
     * have no schedule; scheduled invoices keep their schedule reference.
     */
    public function up(): void
    {
        Schema::table('mass_invoices', function (Blueprint $table): void {
            $table->foreignId('mass_invoice_schedule_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('mass_invoices', function (Blueprint $table): void {
            $table->foreignId('mass_invoice_schedule_id')->nullable(false)->change();
        });
    }
};
