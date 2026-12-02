<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->foreignId('default_workshop_id')
                ->nullable()
                ->after('is_workshop')
                ->constrained('branches')
                ->nullOnDelete();
        });

        // Preserve the existing single-workshop behavior during rollout.
        // Outlets with multiple mapped workshops must choose their default
        // explicitly in Branch Settings before accepting new orders.
        $mappings = DB::table('outlet_workshops')
            ->join('branches as workshops', 'workshops.id', '=', 'outlet_workshops.workshop_id')
            ->where('workshops.is_workshop', true)
            ->where('workshops.is_active', true)
            ->select('outlet_workshops.outlet_id', 'outlet_workshops.workshop_id')
            ->orderBy('outlet_workshops.outlet_id')
            ->get()
            ->groupBy('outlet_id');

        foreach ($mappings as $outletId => $workshops) {
            if ($workshops->count() !== 1) {
                continue;
            }

            DB::table('branches')
                ->where('id', $outletId)
                ->update(['default_workshop_id' => $workshops->first()->workshop_id]);
        }
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropForeign(['default_workshop_id']);
            $table->dropColumn('default_workshop_id');
        });
    }
};
