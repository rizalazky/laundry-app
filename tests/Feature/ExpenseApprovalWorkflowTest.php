<?php

namespace Tests\Feature;

use App\Actions\Accounting\ReviewExpense;
use App\Actions\Accounting\SubmitExpenseRequest;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\Journal;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpenseApprovalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_submission_waits_for_owner_approval_without_posting_journal(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $cashier = $this->cashierFor($tenant, $branch);
        $expenseAccount = $this->expenseAccount($tenant);

        $this->actingAs($cashier);

        $expense = app(SubmitExpenseRequest::class)->handle(
            tenantId: (int) $tenant->getKey(),
            branchId: (int) $branch->getKey(),
            expenseAccountId: (int) $expenseAccount->getKey(),
            amount: '50000',
            description: 'Uang makan karyawan',
            spentAt: now(),
        );

        $this->assertSame(Expense::STATUS_PENDING, $expense->status);
        $this->assertSame(Expense::SOURCE_CASH, $expense->payment_source_type);
        $this->assertSame($branch->getKey(), $expense->location_id);
        $this->assertSame($cashier->getKey(), $expense->created_by);
        $this->assertDatabaseMissing('journals', [
            'tenant_id' => $tenant->getKey(),
            'reference_type' => 'expense',
            'reference_id' => $expense->getKey(),
        ]);
    }

    public function test_owner_approval_posts_expense_against_the_branch_cash_account_once(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $cashier = $this->cashierFor($tenant, $branch);
        $expenseAccount = $this->expenseAccount($tenant);

        $this->actingAs($cashier);
        $expense = app(SubmitExpenseRequest::class)->handle(
            tenantId: (int) $tenant->getKey(),
            branchId: (int) $branch->getKey(),
            expenseAccountId: (int) $expenseAccount->getKey(),
            amount: '50000',
            description: 'Uang makan karyawan',
            spentAt: now(),
        );

        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $this->actingAs($owner);

        $approved = app(ReviewExpense::class)->approve((int) $expense->getKey());

        $this->assertSame(Expense::STATUS_APPROVED, $approved->status);
        $this->assertSame($owner->getKey(), $approved->reviewed_by);

        $journal = Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->getKey())
            ->where('reference_type', 'expense')
            ->where('reference_id', $expense->getKey())
            ->with('entries.account')
            ->sole();

        $this->assertCount(2, $journal->entries);
        $this->assertSame('5400', $journal->entries->firstWhere('debit', '50000.00')->account->code);
        $this->assertSame(
            $branch->cashAccount()->firstOrFail()->code,
            $journal->entries->firstWhere('credit', '50000.00')->account->code,
        );

        $this->expectException(DomainException::class);
        app(ReviewExpense::class)->approve((int) $expense->getKey());
    }

    public function test_owner_rejection_does_not_post_a_journal(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $cashier = $this->cashierFor($tenant, $branch);
        $expenseAccount = $this->expenseAccount($tenant);

        $this->actingAs($cashier);
        $expense = app(SubmitExpenseRequest::class)->handle(
            tenantId: (int) $tenant->getKey(),
            branchId: (int) $branch->getKey(),
            expenseAccountId: (int) $expenseAccount->getKey(),
            amount: '25000',
            description: 'Pembelian air minum',
            spentAt: now(),
        );

        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $this->actingAs($owner);

        $rejected = app(ReviewExpense::class)->reject((int) $expense->getKey(), 'Bukti atau keperluan belum jelas.');

        $this->assertSame(Expense::STATUS_REJECTED, $rejected->status);
        $this->assertSame('Bukti atau keperluan belum jelas.', $rejected->rejection_note);
        $this->assertDatabaseMissing('journals', [
            'tenant_id' => $tenant->getKey(),
            'reference_type' => 'expense',
            'reference_id' => $expense->getKey(),
        ]);
    }

    private function cashierFor(Tenant $tenant, Branch $branch): User
    {
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch->getKey(), ['tenant_id' => $tenant->getKey()]);

        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'expenses.create'],
            ['name' => 'Ajukan Pengeluaran Biaya', 'group' => 'Keuangan'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $tenant->getKey(),
            'role' => 'cashier',
            'permission_id' => $permission->getKey(),
        ]);

        return $cashier;
    }

    private function expenseAccount(Tenant $tenant): ChartOfAccount
    {
        return ChartOfAccount::withoutGlobalScope('tenant')->firstOrCreate(
            ['tenant_id' => $tenant->getKey(), 'code' => '5400'],
            [
                'name' => 'Biaya Kantor / SDM',
                'account_type' => 'expense',
                'is_system' => false,
                'is_active' => true,
            ],
        );
    }
}
