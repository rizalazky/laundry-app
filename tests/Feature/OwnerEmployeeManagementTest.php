<?php

namespace Tests\Feature;

use App\Filament\Owner\Pages\RolePermissions;
use App\Filament\Owner\Resources\Users\Pages\CreateUser;
use App\Filament\Owner\Resources\Users\Pages\ListUsers;
use App\Filament\Owner\Resources\Users\UserResource;
use App\Models\Branch;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class OwnerEmployeeManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_resource_is_available_only_to_active_tenant_owners(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $inactiveOwner = User::factory()->for($tenant)->withRole('tenant_owner')->create([
            'is_active' => false,
        ]);

        $this->actingAs($owner);
        $this->assertTrue(UserResource::canAccess());

        $this->actingAs($manager);
        $this->assertFalse(UserResource::canAccess());

        $this->actingAs($inactiveOwner);
        $this->assertFalse(UserResource::canAccess());
    }

    public function test_owner_employee_query_is_limited_to_own_tenant_and_staff_roles(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $localStaff = User::factory()->for($tenant)->withRole('cashier')->create();
        $localOwner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $foreignStaff = User::factory()->for($foreignTenant)->withRole('cashier')->create();

        $this->actingAs($owner);

        $ids = UserResource::getEloquentQuery()->pluck('id')->all();

        $this->assertContains($localStaff->id, $ids);
        $this->assertNotContains($owner->id, $ids);
        $this->assertNotContains($localOwner->id, $ids);
        $this->assertNotContains($foreignStaff->id, $ids);
    }

    public function test_owner_can_create_staff_and_assign_them_to_multiple_company_locations(): void
    {
        $tenant = Tenant::factory()->create();
        $outlet = Branch::factory()->for($tenant)->create(['name' => 'Outlet A']);
        $workshop = Branch::factory()->for($tenant)->create([
            'name' => 'Workshop A',
            'is_workshop' => true,
        ]);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Operator Laundry',
                'email' => 'operator@example.test',
                'password' => 'password123',
                'phone_whatsapp' => '628123456789',
                'role' => 'operator',
                'monthly_base_salary' => '2500000.00',
                'is_active' => true,
                'branches' => [$outlet->id, $workshop->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $staff = User::query()->where('email', 'operator@example.test')->firstOrFail();

        $this->assertSame($tenant->id, $staff->tenant_id);
        $this->assertSame('operator', $staff->role);
        $this->assertDatabaseHas('branch_user', [
            'tenant_id' => $tenant->id,
            'user_id' => $staff->id,
            'branch_id' => $outlet->id,
        ]);
        $this->assertDatabaseHas('branch_user', [
            'tenant_id' => $tenant->id,
            'user_id' => $staff->id,
            'branch_id' => $workshop->id,
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'action' => 'staff.created',
            'subject_id' => $staff->id,
        ]);
    }

    public function test_owner_role_matrix_page_is_registered_for_owner_panel(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);

        $this->assertTrue(RolePermissions::canAccess());
        $this->assertTrue(RolePermissions::shouldRegisterNavigation());
    }

    public function test_owner_can_update_role_permissions_without_changing_other_tenants(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $permission = Permission::query()->create([
            'name' => 'Lihat Pesanan',
            'slug' => 'orders.view',
            'group' => 'Pesanan',
        ]);
        RolePermission::query()->create([
            'tenant_id' => $foreignTenant->id,
            'role' => 'cashier',
            'permission_id' => $permission->id,
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(RolePermissions::class)
            ->set('role', 'cashier')
            ->set('selectedPermissions', [(string) $permission->id])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('role_permissions', [
            'tenant_id' => $tenant->id,
            'role' => 'cashier',
            'permission_id' => $permission->id,
        ]);
        $this->assertDatabaseHas('role_permissions', [
            'tenant_id' => $foreignTenant->id,
            'role' => 'cashier',
            'permission_id' => $permission->id,
        ]);
    }

    public function test_owner_can_change_employee_password_from_employee_list(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $staff = User::factory()->for($tenant)->withRole('cashier')->create([
            'password' => 'password-lama',
        ]);
        DB::table('sessions')->insert([
            'id' => 'staff-session',
            'user_id' => $staff->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => 'test',
            'last_activity' => now()->timestamp,
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(ListUsers::class)
            ->assertTableActionVisible('changePassword', $staff)
            ->callTableAction('changePassword', $staff, data: [
                'password' => 'password-baru-123',
                'password_confirmation' => 'password-baru-123',
            ])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Kata sandi karyawan berhasil diubah');

        $this->assertTrue(Hash::check('password-baru-123', $staff->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'staff-session']);
        $this->assertDatabaseHas('activity_logs', [
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'action' => 'staff.password_changed',
            'subject_id' => $staff->id,
        ]);
    }

    public function test_owner_cannot_change_password_of_other_tenant_employee(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $foreignStaff = User::factory()->for($foreignTenant)->withRole('cashier')->create([
            'password' => 'password-lama',
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        Livewire::test(ListUsers::class)
            ->assertCanNotSeeTableRecords([$foreignStaff]);

        $this->assertFalse($owner->can('update', $foreignStaff));
        $this->assertTrue(Hash::check('password-lama', $foreignStaff->fresh()->password));
    }
}
