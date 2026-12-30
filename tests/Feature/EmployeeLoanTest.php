<?php

namespace Tests\Feature;

use App\Actions\Accounting\EnsureBranchCashAccount;
use App\Models\ChartOfAccount;
use App\Models\Journal;

use App\Actions\EmployeeLoans\CreateEmployeeLoan;
use App\Actions\EmployeeLoans\RecordEmployeeLoanRepayment;
use App\Filament\App\Resources\EmployeeLoans\EmployeeLoanResource;
use App\Models\Branch;
use App\Models\BankAccount;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmployeeLoanTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_issue_loan_and_record_partial_and_final_repayments(): void
    {
        [$tenant, $owner, $employee] = $this->context();
        $this->actingAs($owner);

        $loanIdempotencyKey = $this->idempotencyKey();
        $loan = app(CreateEmployeeLoan::class)->handle($owner, $employee->id, '1000.00', 'Keperluan mendesak', $this->postingAccountId($owner), $loanIdempotencyKey);

        $this->assertSame($tenant->id, $loan->tenant_id);
        $this->assertSame($employee->id, $loan->user_id);
        $this->assertSame('1000.00', $loan->amount);
        $this->assertSame('1000.00', $loan->remaining_amount);
        $this->assertSame('active', $loan->status);
        $this->assertDatabaseHas('journals', ['reference_type' => 'employee_loan', 'reference_id' => $loan->id]);

        $retriedLoan = app(CreateEmployeeLoan::class)->handle($owner, $employee->id, '1000.00', 'Keperluan mendesak', $this->postingAccountId($owner), $loanIdempotencyKey);
        $this->assertSame($loan->id, $retriedLoan->id);
        $this->assertDatabaseCount('journals', 1);

        $repaymentIdempotencyKey = $this->idempotencyKey();
        $firstRepayment = app(RecordEmployeeLoanRepayment::class)->handle($owner, $loan->id, '250.00', null, null, $this->postingAccountId($owner), $repaymentIdempotencyKey);
        $loan->refresh();

        $this->assertSame('250.00', $firstRepayment->amount);
        $this->assertSame($owner->id, $firstRepayment->recorded_by);
        $this->assertSame('750.00', $loan->remaining_amount);
        $this->assertSame('active', $loan->status);
        $this->assertDatabaseHas('journals', ['reference_type' => 'employee_loan_repayment', 'reference_id' => $firstRepayment->id]);

        $retriedRepayment = app(RecordEmployeeLoanRepayment::class)->handle($owner, $loan->id, '250.00', null, null, $this->postingAccountId($owner), $repaymentIdempotencyKey);
        $this->assertSame($firstRepayment->id, $retriedRepayment->id);
        $this->assertDatabaseCount('journals', 2);

        app(RecordEmployeeLoanRepayment::class)->handle($owner, $loan->id, '750.00', null, null, $this->postingAccountId($owner), $this->idempotencyKey());
        $loan->refresh();

        $this->assertSame('0.00', $loan->remaining_amount);
        $this->assertSame('paid', $loan->status);
        $this->assertDatabaseCount('employee_loan_repayments', 2);
        $this->assertDatabaseCount('journals', 3);
    }

    public function test_workshop_cash_and_registered_bank_accounts_are_used_for_loan_events(): void
    {
        [$tenant, $owner, $employee] = $this->context();
        $this->actingAs($owner);

        $workshop = Branch::factory()->for($tenant)->create(['is_workshop' => true]);
        $workshopCash = app(EnsureBranchCashAccount::class)->handle($workshop);

        $loan = app(CreateEmployeeLoan::class)->handle(
            $owner,
            (int) $employee->getKey(),
            '1000.00',
            null,
            (int) $workshopCash->getKey(),
            $this->idempotencyKey(),
        );

        $disbursementJournal = Journal::query()
            ->where('reference_type', 'employee_loan')
            ->where('reference_id', $loan->id)
            ->firstOrFail();

        $this->assertSame($workshop->id, $disbursementJournal->branch_id);
        $this->assertDatabaseHas('journal_entries', [
            'journal_id' => $disbursementJournal->id,
            'coa_id' => $workshopCash->id,
            'debit' => '0.00',
            'credit' => '1000.00',
        ]);

        $bankCoa = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', '1010')
            ->firstOrFail();

        $bankAccount = BankAccount::query()->create([
            'tenant_id' => $tenant->id,
            'coa_id' => $bankCoa->id,
            'bank_name' => 'Bank Test',
            'account_number' => '1234567890',
            'holder_name' => 'Laundry Test',
            'is_active' => true,
        ]);

        $repayment = app(RecordEmployeeLoanRepayment::class)->handle(
            $owner,
            (int) $loan->getKey(),
            '250.00',
            null,
            null,
            (int) $bankCoa->getKey(),
            $this->idempotencyKey(),
        );

        $repaymentJournal = Journal::query()
            ->where('reference_type', 'employee_loan_repayment')
            ->where('reference_id', $repayment->id)
            ->firstOrFail();

        $this->assertSame($bankCoa->id, $repayment->receiving_coa_id);
        $this->assertNull($repaymentJournal->branch_id);
        $this->assertDatabaseHas('journal_entries', [
            'journal_id' => $repaymentJournal->id,
            'coa_id' => $bankAccount->coa_id,
            'debit' => '250.00',
            'credit' => '0.00',
        ]);
    }

    public function test_loan_disbursement_rolls_back_when_receivable_coa_is_unavailable(): void
    {
        [$tenant, $owner, $employee] = $this->context();
        $this->actingAs($owner);

        DB::table('chart_of_accounts')
            ->where('tenant_id', $tenant->id)
            ->where('code', '1110')
            ->delete();

        try {
            app(CreateEmployeeLoan::class)->handle(
                $owner,
                (int) $employee->getKey(),
                '100.00',
                null,
                $this->postingAccountId($owner),
                $this->idempotencyKey(),
            );
            $this->fail('A loan must not be saved when its receivable account cannot be posted.');
        } catch (DomainException) {
            $this->assertDatabaseCount('employee_loans', 0);
            $this->assertDatabaseCount('journals', 0);
        }
    }

    public function test_employee_loan_rejects_non_cash_asset_funding_account_without_partial_records(): void
    {
        [$tenant, $owner, $employee] = $this->context();
        $this->actingAs($owner);

        $expenseAccount = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', '5100')
            ->firstOrFail();

        try {
            app(CreateEmployeeLoan::class)->handle(
                $owner,
                (int) $employee->getKey(),
                '100.00',
                null,
                (int) $expenseAccount->getKey(),
                $this->idempotencyKey(),
            );
            $this->fail('An expense account cannot be used as the source of a cash advance.');
        } catch (DomainException) {
            $this->assertDatabaseCount('employee_loans', 0);
            $this->assertDatabaseCount('journals', 0);
        }
    }

    public function test_repayment_cannot_exceed_remaining_balance_or_be_recorded_after_full_payment(): void
    {
        [, $owner, $employee] = $this->context();
        $this->actingAs($owner);

        $loan = app(CreateEmployeeLoan::class)->handle($owner, $employee->id, '500.00', null, $this->postingAccountId($owner), $this->idempotencyKey());

        try {
            app(RecordEmployeeLoanRepayment::class)->handle($owner, $loan->id, '500.01', null, null, $this->postingAccountId($owner), $this->idempotencyKey());
            $this->fail('Repayment above the remaining balance must be rejected.');
        } catch (DomainException) {
            $this->assertSame('500.00', $loan->fresh()->remaining_amount);
            $this->assertDatabaseCount('employee_loan_repayments', 0);
        }

        app(RecordEmployeeLoanRepayment::class)->handle($owner, $loan->id, '500.00', null, null, $this->postingAccountId($owner), $this->idempotencyKey());

        try {
            app(RecordEmployeeLoanRepayment::class)->handle($owner, $loan->id, '1.00', null, null, $this->postingAccountId($owner), $this->idempotencyKey());
            $this->fail('A fully paid loan must reject additional repayments.');
        } catch (DomainException) {
            $this->assertDatabaseCount('employee_loan_repayments', 1);
            $this->assertDatabaseCount('journals', 2);
        }
    }

    public function test_employee_loan_is_tenant_scoped_and_rejects_foreign_employee(): void
    {
        [, $owner] = $this->context();
        [, , $foreignEmployee] = $this->context();
        $this->actingAs($owner);

        try {
            app(CreateEmployeeLoan::class)->handle($owner, $foreignEmployee->id, '100.00', null, $this->postingAccountId($owner), $this->idempotencyKey());
            $this->fail('An employee from another tenant must be rejected.');
        } catch (DomainException) {
            $this->assertDatabaseCount('employee_loans', 0);
        }
    }

    public function test_branch_manager_needs_staff_manage_and_can_only_issue_to_assigned_branch_staff(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $otherBranch = Branch::factory()->for($tenant)->create();
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($branch);

        $assignedEmployee = User::factory()->for($tenant)->withRole('cashier')->create();
        $assignedEmployee->branches()->attach($branch);

        $outsideEmployee = User::factory()->for($tenant)->withRole('cashier')->create();
        $outsideEmployee->branches()->attach($otherBranch);

        $this->grantPermission($tenant, 'branch_manager', 'staff.view');
        // Managers receive staff.manage by default; an owner can revoke it.
        RolePermission::query()
            ->where('tenant_id', $tenant->id)
            ->where('role', 'branch_manager')
            ->whereHas('permission', fn ($query) => $query->where('slug', 'staff.manage'))
            ->delete();
        $this->actingAs($manager);

        $this->assertTrue(EmployeeLoanResource::canAccess());
        $this->assertFalse(EmployeeLoanResource::canManage());

        try {
            app(CreateEmployeeLoan::class)->handle($manager, $assignedEmployee->id, '100.00', null, $this->postingAccountId($manager), $this->idempotencyKey());
            $this->fail('Viewing staff does not grant permission to manage loans.');
        } catch (DomainException) {
            $this->assertDatabaseCount('employee_loans', 0);
        }

        $this->grantPermission($tenant, 'branch_manager', 'staff.manage');

        $outsideCash = app(EnsureBranchCashAccount::class)->handle($otherBranch);

        try {
            app(CreateEmployeeLoan::class)->handle(
                $manager,
                (int) $assignedEmployee->getKey(),
                '100.00',
                null,
                (int) $outsideCash->getKey(),
                $this->idempotencyKey(),
            );
            $this->fail('A branch manager cannot post a loan from another branch cash account.');
        } catch (DomainException) {
            $this->assertDatabaseCount('employee_loans', 0);
        }

        $loan = app(CreateEmployeeLoan::class)->handle($manager, $assignedEmployee->id, '100.00', null, $this->postingAccountId($manager), $this->idempotencyKey());
        $this->assertSame($assignedEmployee->id, $loan->user_id);

        try {
            app(CreateEmployeeLoan::class)->handle($manager, $outsideEmployee->id, '100.00', null, $this->postingAccountId($manager), $this->idempotencyKey());
            $this->fail('A branch manager cannot issue loans outside assigned branches.');
        } catch (DomainException) {
            $this->assertDatabaseCount('employee_loans', 1);
        }
    }

    public function test_branch_manager_cannot_manage_an_employee_also_assigned_to_an_inactive_unmanaged_branch(): void
    {
        $tenant = Tenant::factory()->create();
        $managedBranch = Branch::factory()->for($tenant)->create();
        $inactiveOtherBranch = Branch::factory()->for($tenant)->create(['is_active' => false]);

        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($managedBranch);

        $employee = User::factory()->for($tenant)->withRole('cashier')->create();
        $employee->branches()->attach([$managedBranch->id, $inactiveOtherBranch->id]);

        // Create an existing loan as the tenant owner, then test both mutation
        // paths as the branch manager. The inactive assignment must still count
        // as an out-of-scope branch relationship.
        $this->actingAs($owner);
        $loan = app(CreateEmployeeLoan::class)->handle($owner, $employee->id, '500.00', null, $this->postingAccountId($owner), $this->idempotencyKey());

        $this->grantPermission($tenant, 'branch_manager', 'staff.manage');
        $this->actingAs($manager);

        try {
            app(CreateEmployeeLoan::class)->handle($manager, $employee->id, '100.00', null, $this->postingAccountId($manager), $this->idempotencyKey());
            $this->fail('A manager cannot issue a loan to staff shared with an inactive, unmanaged branch.');
        } catch (DomainException $exception) {
            $this->assertSame('Karyawan berada di luar cakupan cabang yang Anda kelola.', $exception->getMessage());
        }

        try {
            app(RecordEmployeeLoanRepayment::class)->handle($manager, $loan->id, '100.00', null, null, $this->postingAccountId($manager), $this->idempotencyKey());
            $this->fail('A manager cannot record repayment for staff shared with an inactive, unmanaged branch.');
        } catch (DomainException $exception) {
            $this->assertSame('Karyawan berada di luar cakupan cabang yang Anda kelola.', $exception->getMessage());
        }

        $this->assertSame('500.00', $loan->fresh()->remaining_amount);
        $this->assertSame('active', $loan->fresh()->status);
        $this->assertDatabaseCount('employee_loans', 1);
        $this->assertDatabaseCount('employee_loan_repayments', 0);
    }

    public function test_inactive_employee_cannot_receive_a_new_loan(): void
    {
        [, $owner, $employee] = $this->context();
        $employee->forceFill(['is_active' => false])->save();
        $this->actingAs($owner);

        try {
            app(CreateEmployeeLoan::class)->handle($owner, $employee->id, '100.00', null, $this->postingAccountId($owner), $this->idempotencyKey());
            $this->fail('Inactive employees cannot receive new loans.');
        } catch (DomainException) {
            $this->assertDatabaseCount('employee_loans', 0);
        }
    }

    public function test_resource_query_only_returns_current_tenant_loans(): void
    {
        [, $owner, $employee] = $this->context();
        [, $foreignOwner, $foreignEmployee] = $this->context();

        $this->actingAs($owner);
        $loan = app(CreateEmployeeLoan::class)->handle($owner, $employee->id, '100.00', null, $this->postingAccountId($owner), $this->idempotencyKey());

        $this->actingAs($foreignOwner);
        app(CreateEmployeeLoan::class)->handle($foreignOwner, $foreignEmployee->id, '200.00', null, $this->postingAccountId($foreignOwner), $this->idempotencyKey());

        $this->actingAs($owner);

        $this->assertSame(
            [$loan->id],
            EmployeeLoanResource::getEloquentQuery()->pluck('id')->all(),
        );
    }

    public function test_loan_action_ignores_forged_owner_role_on_authenticated_user_model(): void
    {
        [$tenant, , $employee] = $this->context();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $this->actingAs($cashier);

        $forgedActor = new User();
        $forgedActor->setRawAttributes([
            'id' => $cashier->getKey(),
            'tenant_id' => $tenant->getKey(),
            'role' => 'tenant_owner',
            'is_active' => true,
        ], true);

        try {
            app(CreateEmployeeLoan::class)->handle($forgedActor, (int) $employee->getKey(), '100.00', null, $this->postingAccountId($cashier), $this->idempotencyKey());
            $this->fail('The action must authorize the persisted cashier role, not forged model attributes.');
        } catch (DomainException $exception) {
            $this->assertSame('Anda tidak memiliki izin untuk mengelola kasbon karyawan.', $exception->getMessage());
        }

        $this->assertDatabaseCount('employee_loans', 0);
    }

    public function test_read_only_tenant_cannot_issue_employee_loan(): void
    {
        [$tenant, $owner, $employee] = $this->context();
        $tenant->forceFill(['subscription_ends_at' => now()->subDay()])->save();
        $this->actingAs($owner);

        try {
            app(CreateEmployeeLoan::class)->handle($owner, (int) $employee->getKey(), '100.00', null, $this->postingAccountId($owner), $this->idempotencyKey());
            $this->fail('A read-only tenant must not issue employee loans.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('employee_loans', 0);
        }
    }

    public function test_read_only_tenant_cannot_record_employee_loan_repayment(): void
    {
        [$tenant, $owner, $employee] = $this->context();
        $this->actingAs($owner);
        $loan = app(CreateEmployeeLoan::class)->handle($owner, (int) $employee->getKey(), '500.00', null, $this->postingAccountId($owner), $this->idempotencyKey());
        $tenant->forceFill(['subscription_ends_at' => now()->subDay()])->save();

        try {
            app(RecordEmployeeLoanRepayment::class)->handle($owner, (int) $loan->getKey(), '100.00', null, null, $this->postingAccountId($owner), $this->idempotencyKey());
            $this->fail('A read-only tenant must not record employee loan repayments.');
        } catch (AuthorizationException) {
            $this->assertSame('500.00', $loan->fresh()->remaining_amount);
            $this->assertSame('active', $loan->fresh()->status);
            $this->assertDatabaseCount('employee_loan_repayments', 0);
        }
    }

    private function idempotencyKey(): string
    {
        return (string) Str::uuid();
    }

    private function postingAccountId(User $actor): int
    {
        if ($actor->role === 'branch_manager') {
            $branch = $actor->branches()
                ->where('branches.tenant_id', $actor->tenant_id)
                ->where('branches.is_active', true)
                ->firstOrFail();

            return (int) app(EnsureBranchCashAccount::class)->handle($branch)->getKey();
        }

        return (int) ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $actor->tenant_id)
            ->whereNull('branch_id')
            ->where('code', '1000')
            ->value('id');
    }

    private function context(): array
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $employee = User::factory()->for($tenant)->withRole('cashier')->create();

        return [$tenant, $owner, $employee];
    }

    private function grantPermission(Tenant $tenant, string $role, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'Karyawan'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $tenant->id,
            'role' => $role,
            'permission_id' => $permission->id,
        ]);
    }
}
