<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Couriers only need their tasks and attendance. Older tenants were
     * provisioned with a broad matrix (POS, customers, services, cash
     * requests) that the default role service never re-synced.
     *
     * @var array<int, string>
     */
    private array $revokedSlugs = [
        'orders.view',
        'orders.create',
        'orders.update',
        'orders.handover',
        'orders.payment',
        'orders.refund',
        'orders.cancel',
        'orders.cancel.request',
        'customers.view',
        'customers.manage',
        'memberships.view',
        'memberships.manage',
        'promotions.view',
        'promotions.manage',
        'loyalty.view',
        'loyalty.manage',
        'affiliates.view',
        'affiliates.manage',
        'services.view',
        'services.manage',
        'staff.view',
        'staff.manage',
        'employee_loans.view',
        'employee_loans.manage',
        'payroll.view',
        'payroll.manage',
        'branches.view',
        'branches.manage',
        'inventory.view',
        'inventory.manage',
        'stock.view',
        'stock.manage',
        'workshop.queue.view',
        'workshop.queue.update',
        'courier_tasks.manage',
        'reports.view',
        'finance.view',
        'finance.manage',
        'expenses.create',
        'cash_drawer_requests.create',
        'cash_settlements.request',
        'investors.view',
        'investors.manage',
    ];

    public function up(): void
    {
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', $this->revokedSlugs)
            ->pluck('id');

        DB::table('role_permissions')
            ->where('role', 'courier')
            ->whereIn('permission_id', $permissionIds)
            ->delete();
    }

    public function down(): void
    {
        // Intentionally not restored: the previous per-tenant matrix is
        // unknown, and owners can re-grant permissions from the matrix UI.
    }
};
