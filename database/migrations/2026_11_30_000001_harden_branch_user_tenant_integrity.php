<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $hasInvalidAssignments = DB::table('branch_user as assignments')
            ->leftJoin('branches', 'branches.id', '=', 'assignments.branch_id')
            ->leftJoin('users', 'users.id', '=', 'assignments.user_id')
            ->where(function ($query): void {
                $query->whereNull('branches.id')
                    ->orWhereNull('users.id')
                    ->orWhereNull('users.tenant_id')
                    ->orWhereColumn('branches.tenant_id', '!=', 'users.tenant_id');
            })
            ->exists();

        if ($hasInvalidAssignments) {
            throw new RuntimeException(
                'Cannot enforce branch assignment tenant integrity: existing user assignments contain missing or cross-tenant references.'
            );
        }

        Schema::table('branch_user', function (Blueprint $table): void {
            $table->unsignedBigInteger('tenant_id')->nullable()->after('user_id');
        });

        DB::statement(<<<'SQL'
            UPDATE branch_user
            SET tenant_id = (
                SELECT branches.tenant_id
                FROM branches
                WHERE branches.id = branch_user.branch_id
            )
        SQL);

        Schema::table('branch_user', function (Blueprint $table): void {
            $table->unsignedBigInteger('tenant_id')->nullable(false)->change();

            $table->dropForeign(['branch_id']);
            $table->dropForeign(['user_id']);

            $table->foreign(['branch_id', 'tenant_id'], 'branch_user_branch_tenant_foreign')
                ->references(['id', 'tenant_id'])
                ->on('branches')
                ->cascadeOnDelete();

            $table->foreign(['user_id', 'tenant_id'], 'branch_user_user_tenant_foreign')
                ->references(['id', 'tenant_id'])
                ->on('users')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('branch_user', function (Blueprint $table): void {
            $table->dropForeign('branch_user_branch_tenant_foreign');
            $table->dropForeign('branch_user_user_tenant_foreign');

            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();

            $table->dropColumn('tenant_id');
        });
    }
};
