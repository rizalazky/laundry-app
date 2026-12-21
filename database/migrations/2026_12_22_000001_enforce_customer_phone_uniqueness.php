<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

return new class extends Migration
{
    public function up(): void
    {
        $duplicate = DB::table('customers')
            ->select('tenant_id', 'phone')
            ->selectRaw('COUNT(*) as duplicate_count')
            ->whereNull('deleted_at')
            ->whereNotNull('phone')
            ->groupBy('tenant_id', 'phone')
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($duplicate !== null) {
            throw new RuntimeException(
                'Cannot enforce customer phone uniqueness: duplicate active phone numbers exist for tenant '
                . $duplicate->tenant_id . '. Resolve duplicate customer records before migrating.',
            );
        }

        Schema::table('customers', function (Blueprint $table): void {
            $table->string('phone_unique', 25)->nullable()->after('phone');
        });

        DB::table('customers')
            ->whereNull('deleted_at')
            ->whereNotNull('phone')
            ->update(['phone_unique' => DB::raw('phone')]);

        Schema::table('customers', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'phone_unique'], 'customers_tenant_phone_unique');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropUnique('customers_tenant_phone_unique');
            $table->dropColumn('phone_unique');
        });
    }
};
