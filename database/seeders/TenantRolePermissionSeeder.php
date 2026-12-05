<?php

namespace Database\Seeders;

use App\Models\Tenant;
use App\Services\DefaultRolePermissionService;
use Illuminate\Database\Seeder;

class TenantRolePermissionSeeder extends Seeder
{
    public function run(DefaultRolePermissionService $defaults): void
    {
        Tenant::query()
            ->orderBy('id')
            ->chunkById(100, function ($tenants) use ($defaults): void {
                foreach ($tenants as $tenant) {
                    $defaults->provision($tenant);
                }
            });
    }
}
