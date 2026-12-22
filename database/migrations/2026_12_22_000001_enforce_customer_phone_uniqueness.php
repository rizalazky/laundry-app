<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $normalizedPhoneSql = $this->normalizedPhoneSql();

        $duplicate = DB::table('customers')
            ->select('tenant_id')
            ->selectRaw("{$normalizedPhoneSql} as normalized_phone")
            ->whereNull('deleted_at')
            ->whereNotNull('phone')
            ->whereRaw("{$normalizedPhoneSql} IS NOT NULL")
            ->groupBy('tenant_id')
            ->groupByRaw($normalizedPhoneSql)
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($duplicate !== null) {
            throw new RuntimeException(
                'Cannot enforce customer phone uniqueness: duplicate active phone numbers exist for tenant '
                . $duplicate->tenant_id . '. Resolve duplicate customer records before migrating.',
            );
        }

        Schema::table('customers', function (Blueprint $table) use ($normalizedPhoneSql): void {
            $table->string('phone_unique', 25)
                ->virtualAs("CASE WHEN deleted_at IS NULL THEN ({$normalizedPhoneSql}) ELSE NULL END");
        });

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

    /**
     * Keep the database key aligned with Customer::normalizePhone() by
     * stripping non-digits and normalizing Indonesian 0/0062 prefixes.
     */
    private function normalizedPhoneSql(): string
    {
        $driver = DB::connection()->getDriverName();

        $phone = match ($driver) {
            'mysql', 'mariadb' => "REGEXP_REPLACE(phone, '[^0-9]', '')",
            'pgsql' => "REGEXP_REPLACE(phone, '[^0-9]', '', 'g')",
            'sqlite' => $this->sqliteDigitsOnlySql(),
            default => throw new RuntimeException(
                "Customer phone uniqueness is not supported for database driver [{$driver}].",
            ),
        };

        $prefix = in_array($driver, ['mysql', 'mariadb'], true)
            ? "CONCAT('62', SUBSTRING({$phone}, 2))"
            : "'62' || SUBSTRING({$phone}, 2)";

        return "CASE
            WHEN {$phone} = '' THEN NULL
            WHEN {$phone} LIKE '0062%' THEN SUBSTRING({$phone}, 3)
            WHEN {$phone} LIKE '0%' THEN {$prefix}
            ELSE {$phone}
        END";
    }

    /**
     * SQLite has no built-in REGEXP_REPLACE. Remove ASCII non-digits and
     * Unicode whitespace separators using deterministic built-in functions,
     * keeping the expression valid in a generated column.
     */
    private function sqliteDigitsOnlySql(): string
    {
        $expression = 'phone';

        // ASCII control characters and punctuation.
        foreach ([...range(1, 47), ...range(58, 127)] as $code) {
            $expression = "REPLACE({$expression}, CHAR({$code}), '')";
        }

        // Unicode separator characters (Zs, Zl, and Zp), including NBSP.
        foreach ([160, 5760, ...range(8192, 8202), 8232, 8233, 8239, 8287, 12288] as $code) {
            $expression = "REPLACE({$expression}, CHAR({$code}), '')";
        }

        return $expression;
    }
};
