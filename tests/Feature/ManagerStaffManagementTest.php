<?php

namespace Tests\Feature;

use App\Filament\App\Pages\RolePermissions;
use App\Filament\App\Resources\Users\Pages\CreateUser;
use App\Filament\App\Resources\Users\Pages\EditUser;
use App\Filament\App\Resources\Users\Pages\ListUsers;
use App\Filament\App\Resources\Users\UserResource;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class ManagerStaffManagementTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branchA;

    private Branch $branchB;

    private User $manager;

    private User $cashierA;

    private User $operatorB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);

        $this->tenant = Tenant::factory()->create();
        $this->branchA = Branch::factory()->for($this->tenant)->create(['name' => 'Outlet A']);
        $this->branchB = Branch::factory()->for($this->tenant)->create(['name' => 'Outlet B']);

        $this->manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $this->manager->branches()->attach($this->branchA);

        $this->cashierA = User::factory()->for($this->tenant)->withRole('cashier')->create([
            'name' => 'Kasir Cabang A',
        ]);
        $this->cashierA->branches()->attach($this->branchA);

        $this->operatorB = User::factory()->for($this->tenant)->withRole('operator')->create([
            'name' => 'Operator Cabang B',
        ]);
        $this->operatorB->branches()->attach($this->branchB);

        $this->actingAs($this->manager);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branchA);
    }

    public function test_manager_sees_only_staff_fully_inside_own_branches(): void
    {
        $owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        $otherManager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $otherManager->branches()->attach($this->branchA);
        $sharedCashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $sharedCashier->branches()->attach([$this->branchA->id, $this->branchB->id]);

        $this->assertTrue(UserResource::canAccess());
        $this->assertFalse(RolePermissions::canAccess());

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$this->cashierA])
            ->assertCanNotSeeTableRecords([
                $this->operatorB,
                $otherManager,
                $owner,
                $this->manager,
                $sharedCashier,
            ]);
    }

    public function test_manager_can_create_cashier_in_own_branch(): void
    {
        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Kasir Baru',
                'email' => 'kasir-baru@example.test',
                'password' => 'password123',
                'role' => 'cashier',
                'monthly_base_salary' => '2000000.00',
                'is_active' => true,
                'branches' => [$this->branchA->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $staff = User::query()->where('email', 'kasir-baru@example.test')->firstOrFail();

        $this->assertSame($this->tenant->id, $staff->tenant_id);
        $this->assertSame('cashier', $staff->role);
        $this->assertDatabaseHas('branch_user', [
            'tenant_id' => $this->tenant->id,
            'user_id' => $staff->id,
            'branch_id' => $this->branchA->id,
        ]);
    }

    public function test_manager_cannot_create_manager_or_assign_other_branch(): void
    {
        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Manager Baru',
                'email' => 'manager-baru@example.test',
                'password' => 'password123',
                'role' => 'branch_manager',
                'monthly_base_salary' => '3000000.00',
                'is_active' => true,
                'branches' => [$this->branchA->id],
            ])
            ->call('create')
            ->assertHasFormErrors(['role']);

        $this->assertDatabaseMissing('users', ['email' => 'manager-baru@example.test']);

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Kasir Cabang Lain',
                'email' => 'kasir-lain@example.test',
                'password' => 'password123',
                'role' => 'cashier',
                'monthly_base_salary' => '2000000.00',
                'is_active' => true,
                'branches' => [$this->branchB->id],
            ])
            ->call('create')
            ->assertHasFormErrors(['branches']);

        $this->assertDatabaseMissing('users', ['email' => 'kasir-lain@example.test']);
    }

    public function test_manager_can_deactivate_and_reset_password_of_own_branch_staff(): void
    {
        Livewire::test(EditUser::class, ['record' => $this->cashierA->getRouteKey()])
            ->fillForm(['is_active' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($this->cashierA->fresh()->is_active);

        Livewire::test(ListUsers::class)
            ->assertTableActionVisible('changePassword', $this->cashierA)
            ->callTableAction('changePassword', $this->cashierA, data: [
                'password' => 'password-baru-123',
                'password_confirmation' => 'password-baru-123',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertTrue(Hash::check('password-baru-123', $this->cashierA->fresh()->password));
    }

    public function test_manager_cannot_edit_other_branch_staff_or_themselves(): void
    {
        $this->assertFalse($this->manager->can('update', $this->operatorB));
        $this->assertFalse($this->manager->can('update', $this->manager));

        Livewire::test(EditUser::class, ['record' => $this->operatorB->getRouteKey()])
            ->assertNotFound();

        Livewire::test(EditUser::class, ['record' => $this->manager->getRouteKey()])
            ->assertNotFound();
    }
}
