<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promos', function (Blueprint $table): void {
            // Structured minimum order total (UAT-077, Serasi 2027-01-02):
            // optional rupiah amount; null means no minimum. Replaces the
            // free-text Ketentuan rules that made checkout reject promos.
            $table->decimal('minimum_order_amount', 15, 2)->nullable()->after('reward_value');
        });

        // Backfill from the legacy rules.minimum_order free text where it
        // holds a valid non-negative number, so existing promos keep the
        // minimum their owner intended.
        DB::table('promos')->whereNotNull('rules')->orderBy('id')->chunkById(200, function ($promos): void {
            foreach ($promos as $promo) {
                $rules = json_decode((string) $promo->rules, true);
                $minimum = is_array($rules) ? ($rules['minimum_order'] ?? null) : null;

                if (is_string($minimum)) {
                    $minimum = trim($minimum);
                }

                if (is_numeric($minimum) && (float) $minimum >= 0) {
                    DB::table('promos')->where('id', $promo->id)
                        ->update(['minimum_order_amount' => $minimum]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('promos', function (Blueprint $table): void {
            $table->dropColumn('minimum_order_amount');
        });
    }
};
