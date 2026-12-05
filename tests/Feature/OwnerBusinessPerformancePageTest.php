<?php

namespace Tests\\Feature;

use App\\Filament\\Owner\\Pages\\BusinessPerformance;
use App\\Models\\Branch;
use App\\Models\\Permission;
use App\\Models\\RolePermission;
use App\\Models\\Tenant;
use App\\Models\\User;
use Filament\\Facades\\Filament;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Livewire\\Livewire;
use Tests\\TestCase;

class OwnerBusinessPerformancePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_open_company_wide_business_performance_page(): void
    {
        $tenant = Tenant::factory()->create();
        $otherTenant = Tenant::factory()->create();
        Branch::factory()->for($tenant)->create(['name' => 'Outlet Tenant A']);
        Branch::factory()->for($otherTenant)->create(['name' => 'Outlet Tenant B']);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');

        Livewire::test(BusinessPerformance::class)
            ->assertSet('branchId', 'all')
            ->assertSee('Ringkasan performa operasional')
            ->assertSee('Performa outlet')
            ->assertSee('Outlet Tenant A')
            ->assertDontSee('Outlet Tenant B');
    }

    public function test_owner_business_performance_requires_active_owner_and_report_permission(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        $this->assertTrue(BusinessPerformance::canAccess());

        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'reports.view'],
            ['name' => 'Lihat Laporan', 'group' => 'Laporan'],
        );

        RolePermission::query()
            ->where('tenant_id', $tenant->id)
            ->where('role', 'tenant_owner')
            ->where('permission_id', $permission->id)
            ->delete();

        $this->assertFalse(BusinessPerformance::canAccess());
    }

    public function test_non_owner_cannot_access_owner_business_performance_page(): void
    {
        $tenant = Tenant::factory()->create();
        $staff = User::factory()->for($tenant)->withRole('branch_manager')->create();

        $this->actingAs($staff);

        $this->assertFalse(BusinessPerformance::canAccess());
    }
}
