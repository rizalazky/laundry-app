<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Point redemption moved to its own "Tukar Poin" menu (Serasi
     * decision 2027-01-02): a discount reward is exchanged for a
     * single-use voucher bound to the redeeming customer, then entered
     * in POS like a normal voucher. vouchers.customer_id carries that
     * binding; null keeps legacy general vouchers usable by anyone.
     *
     * Redemption is a write action at the counter, so it gets its own
     * loyalty.redeem permission instead of reusing loyalty.manage
     * (which also edits rewards/rules and awards points manually).
     * Cashiers and branch managers get it by default; branch managers
     * also get loyalty.view so the loyalty menus are visible to them.
     * Existing tenants are backfilled additively, mirroring the
     * membership grant migration; owners can revoke per tenant from
     * the role permission matrix.
     *
     * @var array<string, array<int, string>>
     */
    private array $grants = [
        'cashier' => ['loyalty.redeem'],
        'branch_manager' => ['loyalty.view', 'loyalty.redeem'],
    ];

    /**
     * Permission catalog rows this migration depends on, mirroring
     * PermissionSeeder so the grants also land on installs where the
     * seeder has not run yet.
     *
     * @var array<string, array{name: string, group: string}>
     */
    private array $permissionCatalog = [
        'loyalty.view' => ['name' => 'Lihat Poin dan Hadiah', 'group' => 'Promosi'],
        'loyalty.redeem' => ['name' => 'Tukar Poin Pelanggan', 'group' => 'Promosi'],
    ];

    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table): void {
            $table->unsignedBigInteger('customer_id')->nullable()->after('promo_id');
            $table->index(['tenant_id', 'customer_id'], 'vouchers_tenant_customer_index');
            $table->foreign(['customer_id', 'tenant_id'], 'vouchers_customer_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('customers')->restrictOnDelete();
        });

        $now = now();

        foreach ($this->permissionCatalog as $slug => $attributes) {
            DB::table('permissions')->insertOrIgnore([
                'name' => $attributes['name'],
                'slug' => $slug,
                'group' => $attributes['group'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $permissionIds = DB::table('permissions')
            ->whereIn('slug', array_keys($this->permissionCatalog))
            ->pluck('id', 'slug');

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            foreach ($this->grants as $role => $slugs) {
                foreach ($slugs as $slug) {
                    DB::table('role_permissions')->insertOrIgnore([
                        'tenant_id' => $tenantId,
                        'role' => $role,
                        'permission_id' => (int) $permissionIds[$slug],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Remove exactly the grants up() creates. Permission catalog rows
        // are left in place: they may predate this migration or be
        // referenced by other role assignments.
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', array_keys($this->permissionCatalog))
            ->pluck('id', 'slug');

        foreach ($this->grants as $role => $slugs) {
            DB::table('role_permissions')
                ->where('role', $role)
                ->whereIn('permission_id', collect($slugs)->map(fn (string $slug): int => (int) $permissionIds[$slug])->all())
                ->delete();
        }

        Schema::table('vouchers', function (Blueprint $table): void {
            $table->dropForeign('vouchers_customer_tenant_foreign');
            $table->dropIndex('vouchers_tenant_customer_index');
            $table->dropColumn('customer_id');
        });
    }
};
