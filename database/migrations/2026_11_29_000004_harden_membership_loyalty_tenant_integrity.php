<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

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

        $invalidStockMovementActors = DB::table('stock_movements as records')
            ->leftJoin('users as actors', 'actors.id', '=', 'records.created_by')
            ->whereNotNull('records.created_by')
            ->where(function ($query): void {
                $query->whereNull('actors.id')
                    ->orWhereColumn('actors.tenant_id', '!=', 'records.tenant_id');
            })
            ->exists();

        $invalidStockOpnameActors = DB::table('stock_opnames as records')
            ->leftJoin('users as actors', 'actors.id', '=', 'records.created_by')
            ->whereNotNull('records.created_by')
            ->where(function ($query): void {
                $query->whereNull('actors.id')
                    ->orWhereColumn('actors.tenant_id', '!=', 'records.tenant_id');
            })
            ->exists();

        if (
            $invalidMembershipActors
            || $invalidMembershipBranches
            || $invalidMembershipReplacements
            || $invalidOrderMemberships
            || $invalidOrderTiers
            || $invalidPointLogRules
            || $invalidStockMovementActors
            || $invalidStockOpnameActors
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

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropForeign(['customer_membership_id']);
            $table->dropForeign(['member_tier_id']);

            $table->foreign(['customer_membership_id', 'tenant_id'], 'orders_membership_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('customer_memberships')->restrictOnDelete();
            $table->foreign(['member_tier_id', 'tenant_id'], 'orders_member_tier_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('member_tiers')->restrictOnDelete();
        });

        Schema::table('point_logs', function (Blueprint $table): void {
            $table->dropForeign('point_logs_rule_foreign');

            $table->foreign(['loyalty_point_rule_id', 'tenant_id'], 'point_logs_rule_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('loyalty_point_rules')->restrictOnDelete();
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropForeign(['created_by']);

            $table->foreign(['created_by', 'tenant_id'], 'stock_movements_creator_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });

        Schema::table('stock_opnames', function (Blueprint $table): void {
            $table->dropForeign(['created_by']);

            $table->foreign(['created_by', 'tenant_id'], 'stock_opnames_creator_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_opnames', function (Blueprint $table): void {
            $table->dropForeign('stock_opnames_creator_tenant_foreign');
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropForeign('stock_movements_creator_tenant_foreign');
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('point_logs', function (Blueprint $table): void {
            $table->dropForeign('point_logs_rule_tenant_foreign');
            $table->foreign('loyalty_point_rule_id', 'point_logs_rule_foreign')
                ->references('id')->on('loyalty_point_rules')->nullOnDelete();
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropForeign('orders_membership_tenant_foreign');
            $table->dropForeign('orders_member_tier_tenant_foreign');

            $table->foreign('customer_membership_id')->references('id')->on('customer_memberships')->restrictOnDelete();
            $table->foreign('member_tier_id')->references('id')->on('member_tiers')->restrictOnDelete();
        });

        Schema::table('customer_memberships', function (Blueprint $table): void {
            $table->dropForeign('customer_memberships_actor_tenant_foreign');
            $table->dropForeign('customer_memberships_branch_tenant_foreign');
            $table->dropForeign('customer_memberships_replacement_tenant_foreign');

            $table->foreign('activated_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('activated_at_branch_id')->references('id')->on('branches')->nullOnDelete();
            $table->foreign('replaced_by_membership_id')->references('id')->on('customer_memberships')->nullOnDelete();
            $table->dropUnique('customer_memberships_id_tenant_unique');
        });
    }
};
