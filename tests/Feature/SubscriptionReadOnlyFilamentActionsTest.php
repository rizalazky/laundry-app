<?php

namespace Tests\Feature;

use App\Actions\EmployeeLoans\CreateEmployeeLoan;
use App\Actions\Payroll\CreatePayroll;
use App\Filament\App\Resources\EmployeeLoans\EmployeeLoanResource;
use App\Filament\App\Resources\EmployeeLoans\Pages\ListEmployeeLoans;
use App\Filament\App\Resources\Payrolls\Pages\ListPayrolls;
use App\Filament\App\Resources\Payrolls\PayrollResource;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\Permission;
use App\Models\Plan;
use App\Models\RolePermission;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SubscriptionReadOnlyFilamentActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_payroll_and_employee_loan_actions_are_visible_while_tenant_subscription_is_writable(): void
    {
        [$tenant, $branch, $owner, $payroll, $loan] = $this->contextWithRecords();

        $this->mountTenantPanel($owner, $branch);

        $this->assertTrue(PayrollResource::canManage());
        $this->assertTrue(EmployeeLoanResource::canManage());

        Livewire::test(ListPayrolls::class)
            ->assertActionVisible(TestAction::make('createPayroll'))
            ->assertActionVisible(TestAction::make('markPaid')->table($payroll));

        Livewire::test(ListEmployeeLoans::class)
            ->assertActionVisible(TestAction::make('grantLoan'))
            ->assertActionVisible(TestAction::make('recordRepayment')->table($loan));
    }

    public function test_payroll_and_employee_loan_actions_are_hidden_when_tenant_subscription_is_read_only(): void
    {
        [$tenant, $branch, $owner, $payroll, $loan] = $this->contextWithRecords();

        $subscription = $this->subscription($tenant);
        $subscription->forceFill(['trial_ends_at' => now()->subSecond()])->save();

        $this->mountTenantPanel($owner, $branch);

        $this->assertFalse(PayrollResource::canManage());
        $this->assertFalse(EmployeeLoanResource::canManage());

        Livewire::test(ListPayrolls::class)
            ->assertActionHidden(TestAction::make('createPayroll'))
            ->assertActionHidden(TestAction::make('markPaid')->table($payroll));

        Livewire::test(ListEmployeeLoans::class)
            ->assertActionHidden(TestAction::make('grantLoan'))
            ->assertActionHidden(TestAction::make('recordRepayment')->table($loan));
    }

    private function contextWithRecords(): array
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $employee = User::factory()->for($tenant)->withRole('operator')->create([
            'monthly_base_salary' => '5000000.00',
        ]);

        $owner->branches()->attach($branch);
        $employee->branches()->attach($branch);

        $this->grantPermission($tenant, 'tenant_owner', 'payroll.view');
        $this->grantPermission($tenant, 'tenant_owner', 'payroll.manage');
        $this->grantPermission($tenant, 'tenant_owner', 'staff.view');
        $this->grantPermission($tenant, 'tenant_owner', 'staff.manage');

        $cashAccountId = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->getKey())
            ->whereNull('branch_id')
            ->where('code', '1000')
            ->value('id');

        $loan = app(CreateEmployeeLoan::class)->handle(
            $owner,
            (int) $employee->getKey(),
            '500000.00',
            null,
            (int) $cashAccountId,
            (string) Str::uuid(),
        );

        $payroll = app(CreatePayroll::class)->handle(
            $owner,
            (int) $employee->getKey(),
            now()->format('Y-m'),
            '0.00',
        );

        return [$tenant, $branch, $owner, $payroll, $loan];
    }

    private function mountTenantPanel(User $owner, Branch $branch): void
    {
        $this->actingAs($owner);

        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);
        Filament::bootCurrentPanel();
    }

    private function grantPermission(Tenant $tenant, string $role, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'Karyawan'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $tenant->getKey(),
            'role' => $role,
            'permission_id' => $permission->getKey(),
        ]);
    }

    private function subscription(Tenant $tenant): Subscription
    {
        $plan = Plan::query()->create([
            'code' => 'plan-' . fake()->unique()->lexify('??????'),
            'name' => 'Filament Test Plan',
            'monthly_price' => 99000,
            'is_active' => true,
        ]);

        return Subscription::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->getKey(),
            'plan_id' => $plan->getKey(),
            'status' => 'trialing',
            'trial_ends_at' => now()->addDay(),
        ]);
    }
}
