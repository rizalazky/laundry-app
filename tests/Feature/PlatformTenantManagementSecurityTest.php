<?php

namespace Tests\Feature;

use App\Filament\Resources\Tenants\TenantResource;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformTenantManagementSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_panel_requires_a_tenantless_super_admin(): void
    {
        $tenant = Tenant::factory()->create();
        $validAdmin = User::factory()->superAdmin()->create();
        $tenantBoundAdmin = User::factory()->superAdmin()->create([
            'tenant_id' => $tenant->id,
        ]);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $inactiveAdmin = User::factory()->superAdmin()->create([
            'is_active' => false,
        ]);

        $panel = app(\App\Providers\Filament\AdminPanelProvider::class)->panel(
            \Filament\Facades\Filament::getPanel('admin'),
        );

        $this->assertTrue($validAdmin->canAccessPanel($panel));
        $this->assertFalse($tenantBoundAdmin->canAccessPanel($panel));
        $this->assertFalse($owner->canAccessPanel($panel));
        $this->assertFalse($inactiveAdmin->canAccessPanel($panel));
    }

    public function test_tenant_resource_is_restricted_to_active_tenantless_platform_admins(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->superAdmin()->create();
        $tenantBoundAdmin = User::factory()->superAdmin()->create([
            'tenant_id' => $tenant->id,
        ]);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($admin);

        $this->assertTrue(TenantResource::canAccess());
        $this->assertTrue(TenantResource::canViewAny());
        $this->assertTrue(TenantResource::canCreate());
        $this->assertTrue(TenantResource::canEdit($tenant));

        foreach ([$tenantBoundAdmin, $owner] as $unauthorizedUser) {
            auth()->logout();
            $this->actingAs($unauthorizedUser);

            $this->assertFalse(TenantResource::canAccess());
            $this->assertFalse(TenantResource::canViewAny());
            $this->assertFalse(TenantResource::canCreate());
            $this->assertFalse(TenantResource::canEdit($tenant));
        }
    }

    public function test_tenants_cannot_be_deleted_restored_or_force_deleted_from_resource_actions(): void
    {
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin);

        $this->assertFalse(TenantResource::canDelete($tenant));
        $this->assertFalse(TenantResource::canDeleteAny());
        $this->assertFalse(TenantResource::canForceDelete($tenant));
        $this->assertFalse(TenantResource::canForceDeleteAny());
        $this->assertFalse(TenantResource::canRestore($tenant));
        $this->assertFalse(TenantResource::canRestoreAny());
    }
}
