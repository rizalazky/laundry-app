<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $invalidMembershipActors = DB::table('customer_memberships as records')
            ->leftJoin('users as actors', 'actors.id', '=', 'records.activated_by')
            ->whereNotNull('records.activated_by')
            ->where(function ($query): void {
                $query->whereNull('actors.id')
                    ->orWhereColumn('actors.tenant_id', '!=', 'records.tenant_id');
            })
            ->exists();

        $invalidMembershipBranches = DB::table('customer_memberships as records')
            ->leftJoin('branches', 'branches.id', '=', 'records.activated_at_branch_id')
            ->whereNotNull('records.activated_at_branch_id')
            ->where(function ($query): void {
                $query->whereNull('branches.id')
                    ->orWhereColumn('branches.tenant_id', '!=', 'records.tenant_id');
            })
            ->exists();

        $invalidMembershipReplacements = DB::table('customer_memberships as records')
            ->leftJoin('customer_memberships as replacements', 'replacements.id', '=', 'records.replaced_by_membership_id')
            ->whereNotNull('records.replaced_by_membership_id')
            ->where(function ($query): void {
                $query->whereNull('replacements.id')
                    ->orWhereColumn('replacements.tenant_id', '!=', 'records.tenant_id');
            })
            ->exists();

        $invalidOrderMemberships = DB::table('orders as records')
            ->leftJoin('customer_memberships as memberships', 'memberships.id', '=', 'records.customer_membership_id')
            ->whereNotNull('records.customer_membership_id')
            ->where(function ($query): void {
                $query->whereNull('memberships.id')
                    ->orWhereColumn('memberships.tenant_id', '!=', 'records.tenant_id');
            })
            ->exists();

        $invalidOrderTiers = DB::table('orders as records')
            ->leftJoin('member_tiers as tiers', 'tiers.id', '=', 'records.member_tier_id')
            ->whereNotNull('records.member_tier_id')
            ->where(function ($query): void {
                $query->whereNull('tiers.id')
                    ->orWhereColumn('tiers.tenant_id', '!=', 'records.tenant_id');
            })
            ->exists();

        $invalidPointLogRules = DB::table('point_logs as records')
            ->leftJoin('loyalty_point_rules as rules', 'rules.id', '=', 'records.loyalty_point_rule_id')
            ->whereNotNull('records.loyalty_point_rule_id')
            ->where(function ($query): void {
                $query->whereNull('rules.id')
                    ->orWhereColumn('rules.tenant_id', '!=', 'records.tenant_id');
            })
            ->exists();

        if (
            $invalidMembershipActors
            || $invalidMembershipBranches
            || $invalidMembershipReplacements
            || $invalidOrderMemberships
            || $invalidOrderTiers
            || $invalidPointLogRules
        ) {
            throw new RuntimeException(
                'Cannot enforce membership and loyalty tenant integrity: existing records contain missing or cross-tenant references.'
            );
        }

        Schema::table('customer_memberships', function (Blueprint $table): void {
            $table->unique(['id', 'tenant_id'], 'customer_memberships_id_tenant_unique');
        });

        Schema::table('customer_memberships', function (Blueprint $table): void {
            $table->dropForeign(['activated_by']);
            $table->dropForeign(['activated_at_branch_id']);
            $table->dropForeign(['replaced_by_membership_id']);

            $table->foreign(['activated_by', 'tenant_id'], 'customer_memberships_actor_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
            $table->foreign(['activated_at_branch_id', 'tenant_id'], 'customer_memberships_branch_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('branches')->restrictOnDelete();
            $table->foreign(['replaced_by_membership_id', 'tenant_id'], 'customer_memberships_replacement_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('customer_memberships')->restrictOnDelete();
        });

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->dropSqliteOrderRelatedTriggers();
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropForeign(['customer_membership_id']);
            $table->dropForeign(['member_tier_id']);

            $table->foreign(['customer_membership_id', 'tenant_id'], 'orders_membership_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('customer_memberships')->restrictOnDelete();
            $table->foreign(['member_tier_id', 'tenant_id'], 'orders_member_tier_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('member_tiers')->restrictOnDelete();
        });

        if ($driver === 'sqlite') {
            $this->restoreSqliteOrderRelatedTriggers();
        }

        Schema::table('point_logs', function (Blueprint $table) use ($driver): void {
            if ($driver === 'sqlite') {
                $table->dropForeign(['loyalty_point_rule_id']);
            } else {
                $table->dropForeign('point_logs_rule_foreign');
            }

            $table->foreign(['loyalty_point_rule_id', 'tenant_id'], 'point_logs_rule_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('loyalty_point_rules')->restrictOnDelete();
        });

    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            $this->dropSqliteOrderRelatedTriggers();
        }

        Schema::table('point_logs', function (Blueprint $table) use ($driver): void {
            if ($driver === 'sqlite') {
                $table->dropForeign(['loyalty_point_rule_id', 'tenant_id']);
            } else {
                $table->dropForeign('point_logs_rule_tenant_foreign');
            }

            $table->foreign('loyalty_point_rule_id', 'point_logs_rule_foreign')
                ->references('id')->on('loyalty_point_rules')->nullOnDelete();
        });

        Schema::table('orders', function (Blueprint $table) use ($driver): void {
            if ($driver === 'sqlite') {
                $table->dropForeign(['customer_membership_id', 'tenant_id']);
                $table->dropForeign(['member_tier_id', 'tenant_id']);
            } else {
                $table->dropForeign('orders_membership_tenant_foreign');
                $table->dropForeign('orders_member_tier_tenant_foreign');
            }

            $table->foreign('customer_membership_id')->references('id')->on('customer_memberships')->restrictOnDelete();
            $table->foreign('member_tier_id')->references('id')->on('member_tiers')->restrictOnDelete();
        });

        if ($driver === 'sqlite') {
            $this->restoreSqliteOrderRelatedTriggers();
        }

        Schema::table('customer_memberships', function (Blueprint $table) use ($driver): void {
            if ($driver === 'sqlite') {
                $table->dropForeign(['activated_by', 'tenant_id']);
                $table->dropForeign(['activated_at_branch_id', 'tenant_id']);
                $table->dropForeign(['replaced_by_membership_id', 'tenant_id']);
            } else {
                $table->dropForeign('customer_memberships_actor_tenant_foreign');
                $table->dropForeign('customer_memberships_branch_tenant_foreign');
                $table->dropForeign('customer_memberships_replacement_tenant_foreign');
            }

            $table->foreign('activated_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('activated_at_branch_id')->references('id')->on('branches')->nullOnDelete();
            $table->foreign('replaced_by_membership_id')->references('id')->on('customer_memberships')->nullOnDelete();
            $table->dropUnique('customer_memberships_id_tenant_unique');
        });
    }

    private function dropSqliteOrderRelatedTriggers(): void
    {
        foreach ([
            'branches_prevent_delete_with_orders',
            'tenants_prevent_delete_with_orders',
            'orders_prevent_replace',
            'orders_prevent_delete',
            'orders_prevent_financial_snapshot_update',
        ] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
    }

    private function restoreSqliteOrderRelatedTriggers(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER branches_prevent_delete_with_orders
            BEFORE DELETE ON branches
            WHEN EXISTS (SELECT 1 FROM orders WHERE branch_id = OLD.id)
            BEGIN
                SELECT RAISE(ABORT, 'Branches with historical orders cannot be deleted.');
            END;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER tenants_prevent_delete_with_orders
            BEFORE DELETE ON tenants
            WHEN EXISTS (SELECT 1 FROM orders WHERE tenant_id = OLD.id)
            BEGIN
                SELECT RAISE(ABORT, 'Tenants with historical orders cannot be deleted.');
            END;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER orders_prevent_replace
            BEFORE INSERT ON orders
            WHEN EXISTS (SELECT 1 FROM orders WHERE id = NEW.id)
              OR EXISTS (
                  SELECT 1 FROM orders
                  WHERE tenant_id = NEW.tenant_id AND invoice_no = NEW.invoice_no
              )
            BEGIN
                SELECT RAISE(ABORT, 'Order financial snapshots cannot be replaced.');
            END;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER orders_prevent_delete
            BEFORE DELETE ON orders
            BEGIN
                SELECT RAISE(ABORT, 'Orders with historical snapshots cannot be deleted.');
            END;
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER orders_prevent_financial_snapshot_update
            BEFORE UPDATE ON orders
            WHEN OLD.invoice_no IS NOT NEW.invoice_no
              OR OLD.subtotal IS NOT NEW.subtotal
              OR OLD.discount IS NOT NEW.discount
              OR OLD.manual_discount IS NOT NEW.manual_discount
              OR OLD.customer_membership_id IS NOT NEW.customer_membership_id
              OR OLD.member_tier_id IS NOT NEW.member_tier_id
              OR OLD.member_tier_name_snapshot IS NOT NEW.member_tier_name_snapshot
              OR OLD.membership_discount_percent_snapshot IS NOT NEW.membership_discount_percent_snapshot
              OR OLD.membership_discount IS NOT NEW.membership_discount
              OR OLD.promo_discount IS NOT NEW.promo_discount
              OR OLD.total IS NOT NEW.total
            BEGIN
                SELECT RAISE(ABORT, 'Order financial snapshots cannot be modified.');
            END;
        SQL);
    }

};
