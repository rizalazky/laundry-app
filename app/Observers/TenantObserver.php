<?php

namespace App\Observers;

use App\Actions\Accounting\EnsureDefaultChartOfAccounts;
use App\Models\Tenant;
use App\Services\DefaultRolePermissionService;
use App\Services\EnsureTenantPaymentMethods;
use Illuminate\Support\Facades\DB;

class TenantObserver
{
    public function __construct(
        private EnsureDefaultChartOfAccounts $ensureDefaultChartOfAccounts,
        private EnsureTenantPaymentMethods $ensureTenantPaymentMethods,
        private DefaultRolePermissionService $defaultRolePermissions,
    ) {}

    public function created(Tenant $tenant): void
    {
        $this->ensureDefaultChartOfAccounts->handle($tenant);
        $this->ensureTenantPaymentMethods->handle($tenant);
        $this->defaultRolePermissions->provision($tenant);
    }

    public function forceDeleting(Tenant $tenant): void
    {
        DB::table('location_stocks')
            ->where('tenant_id', $tenant->getKey())
            ->delete();
    }
}
