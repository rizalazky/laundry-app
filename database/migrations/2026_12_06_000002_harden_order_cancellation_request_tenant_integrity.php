<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $invalid = DB::table('order_cancellation_requests as requests')
            ->leftJoin('orders as orders', 'orders.id', '=', 'requests.order_id')
            ->leftJoin('users as requesters', 'requesters.id', '=', 'requests.requested_by')
            ->leftJoin('branches as branches', 'branches.id', '=', 'requests.branch_id')
            ->leftJoin('users as reviewers', 'reviewers.id', '=', 'requests.reviewed_by')
            ->where(function ($query): void {
                $query->whereNull('orders.id')
                    ->orWhereColumn('orders.tenant_id', '!=', 'requests.tenant_id')
                    ->orWhereColumn('orders.branch_id', '!=', 'requests.branch_id')
                    ->orWhereNull('branches.id')
                    ->orWhereColumn('branches.tenant_id', '!=', 'requests.tenant_id')
                    ->orWhereNull('requesters.id')
                    ->orWhereColumn('requesters.tenant_id', '!=', 'requests.tenant_id')
                    ->orWhere(function ($query): void {
                        $query->whereNotNull('requests.reviewed_by')
                            ->where(function ($query): void {
                                $query->whereNull('reviewers.id')
                                    ->orWhereColumn('reviewers.tenant_id', '!=', 'requests.tenant_id');
                            });
                    });
            })
            ->exists();

        if ($invalid) {
            throw new RuntimeException('Cannot enforce order cancellation request tenant integrity: existing records contain cross-tenant references.');
        }

        Schema::table('order_cancellation_requests', function (Blueprint $table): void {
            $table->dropForeign(['branch_id']);
            $table->dropForeign(['order_id']);
            $table->dropForeign(['requested_by']);
            $table->dropForeign(['reviewed_by']);

            $table->foreign(['branch_id', 'tenant_id'], 'order_cancel_requests_branch_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('branches')->restrictOnDelete();
            $table->foreign(['order_id', 'branch_id', 'tenant_id'], 'order_cancel_requests_order_branch_tenant_foreign')
                ->references(['id', 'branch_id', 'tenant_id'])->on('orders')->restrictOnDelete();
            $table->foreign(['requested_by', 'tenant_id'], 'order_cancel_requests_requester_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
            $table->foreign(['reviewed_by', 'tenant_id'], 'order_cancel_requests_reviewer_tenant_foreign')
                ->references(['id', 'tenant_id'])->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_cancellation_requests', function (Blueprint $table): void {
            $table->dropForeign('order_cancel_requests_branch_tenant_foreign');
            $table->dropForeign('order_cancel_requests_order_branch_tenant_foreign');
            $table->dropForeign('order_cancel_requests_requester_tenant_foreign');
            $table->dropForeign('order_cancel_requests_reviewer_tenant_foreign');

            $table->foreign('branch_id')->references('id')->on('branches')->restrictOnDelete();
            $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
            $table->foreign('requested_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
        });
    }
};
