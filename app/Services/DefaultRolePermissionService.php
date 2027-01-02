<?php

namespace App\Services;

use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

class DefaultRolePermissionService
{
    /**
     * Initial least-privilege access for each fixed staff role.
     *
     * Existing role matrices are intentionally left untouched. Defaults are
     * only applied when that tenant/role has no permission rows yet.
     *
     * @var array<string, array<int, string>>
     */
    private const DEFAULTS = [
        'branch_manager' => [
            'dashboard.view',
            'orders.view',
            'orders.create',
            'orders.update',
            'orders.handover',
            'orders.payment',
            'orders.cancel.request',
            'customers.view',
            'customers.manage',
            'memberships.view',
            'memberships.manage',
            'loyalty.view',
            'loyalty.redeem',
            'services.view',
            'inventory.view',
            'stock.view',
            'stock.manage',
            'workshop.queue.view',
            'workshop.queue.update',
            'courier_tasks.view',
            'courier_tasks.manage',
            'courier_tasks.update',
            'attendance.view',
            'staff.view',
            'staff.manage',
            'branches.view',
            'reports.view',
            'cash_drawer_requests.create',
            'cash_settlements.request',
        ],
        'cashier' => [
            'dashboard.view',
            'orders.view',
            'orders.create',
            'orders.update',
            'orders.payment',
            'orders.handover',
            'orders.cancel.request',
            'customers.view',
            'customers.manage',
            'memberships.view',
            'memberships.manage',
            'promotions.view',
            'loyalty.view',
            'loyalty.redeem',
            'services.view',
            'courier_tasks.view',
            'courier_tasks.manage',
            'attendance.view',
            'cash_drawer_requests.create',
            'expenses.create',
            'cash_settlements.request',
        ],
        'operator' => [
            'dashboard.view',
            'orders.view',
            'services.view',
            'workshop.queue.view',
            'workshop.queue.update',
            'attendance.view',
        ],
        'courier' => [
            'dashboard.view',
            'courier_tasks.view',
            'courier_tasks.update',
            'attendance.view',
        ],
    ];

    public function provision(Tenant $tenant): void
    {
        $tenantId = $tenant->getKey();

        $allSlugs = collect(self::DEFAULTS)->flatten()->unique()->values();
        $permissions = Permission::query()
            ->whereIn('slug', $allSlugs)
            ->pluck('id', 'slug');

        DB::transaction(function () use ($tenantId, $permissions): void {
            foreach (self::DEFAULTS as $role => $slugs) {
                $alreadyConfigured = RolePermission::query()
                    ->where('tenant_id', $tenantId)
                    ->where('role', $role)
                    ->exists();

                if ($alreadyConfigured) {
                    continue;
                }

                $rows = collect($slugs)
                    ->map(fn (string $slug): ?array => isset($permissions[$slug]) ? [
                        'tenant_id' => $tenantId,
                        'role' => $role,
                        'permission_id' => $permissions[$slug],
                        'created_at' => now(),
                        'updated_at' => now(),
                    ] : null)
                    ->filter()
                    ->values()
                    ->all();

                if ($rows !== []) {
                    RolePermission::query()->insertOrIgnore($rows);
                }
            }
        });
    }
}
