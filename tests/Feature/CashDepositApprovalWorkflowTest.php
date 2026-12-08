<?php

namespace Tests\Feature;

use App\Actions\Accounting\CreateJournal;
use App\Actions\Accounting\ReviewCashDepositRequest;
use App\Actions\Accounting\SubmitCashDepositRequest;
use App\Filament\Owner\Resources\CashSettlements\CashSettlementResource as OwnerCashSettlementResource;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\CashDepositRequest;
use App\Models\ChartOfAccount;
use App\Models\Journal;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CashDepositApprovalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_can_submit_cash_deposit_request_only_for_assigned_branch(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['is_workshop' => false]);
        $otherBranch = Branch::factory()->for($tenant)->create(['is_workshop' => false]);
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);
        $this->grantRequestPermission($tenant, 'cashier');

        $bank = $this->makeBankAccount($tenant);
        $this->actingAs($cashier);

        $request = app(SubmitCashDepositRequest::class)->handle($tenant->id, $branch->id, $bank->coa_id, '250000', 'Setoran akhir shift', 'DEP-REF-01');

        $this->assertSame(CashDepositRequest::STATUS_PENDING, $request->status);
        $this->assertSame('250000.00', $request->amount);

        try {
            app(SubmitCashDepositRequest::class)->handle($tenant->id, $otherBranch->id, $bank->coa_id, '100000', null);
            $this->fail('Cashier must not submit a deposit for an unassigned branch.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('bukan cabang yang ditugaskan', $exception->getMessage());
        }

        $this->assertDatabaseCount('cash_deposit_requests', 1);
        $this->assertDatabaseCount('journals', 0);
    }

    public function test_owner_verification_posts_cash_deposit_journal_once(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['is_workshop' => false]);
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $cashier->branches()->attach($branch);
        $this->grantRequestPermission($tenant, 'cashier');
        $bank = $this->makeBankAccount($tenant);
        $this->postOpeningCashBalance($tenant, $branch, '300000.00');

        $this->actingAs($cashier);
        $request = app(SubmitCashDepositRequest::class)->handle($tenant->id, $branch->id, $bank->coa_id, '250000', 'Setoran shift pagi', 'DEP-REF-02');

        $this->assertDatabaseCount('journals', 1);

        $this->actingAs($owner);
        $posted = app(ReviewCashDepositRequest::class)->post(
            requestId: $request->id,
            verifiedAmount: '250000',
            note: 'Uang fisik sesuai.',
        );

        $this->assertSame(CashDepositRequest::STATUS_POSTED, $posted->status);
        $this->assertSame('250000.00', $posted->verified_amount);
        $this->assertSame($bank->coa_id, $posted->target_coa_id);
        $this->assertSame('DEP-REF-02', $posted->reference_number);
        $this->assertNotNull($posted->settlement_id);

        $settlement = $posted->settlement;
        $this->assertSame('250000.00', $settlement->gross_amount);
        $this->assertSame('0.00', $settlement->mdr_amount);
        $this->assertSame('250000.00', $settlement->net_amount);

        $journal = Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('reference_type', 'cash_settlement')
            ->where('reference_id', $settlement->id)
            ->with('entries')
            ->sole();

        $this->assertSame('250000.00', number_format((float) $journal->entries->sum('debit'), 2, '.', ''));
        $this->assertSame('250000.00', number_format((float) $journal->entries->sum('credit'), 2, '.', ''));

        try {
            app(ReviewCashDepositRequest::class)->post(
                requestId: $request->id,
                verifiedAmount: '250000',
            );
            $this->fail('A posted deposit request must not be posted again.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('sudah diproses', $exception->getMessage());
        }

        $this->assertDatabaseCount('cash_deposit_requests', 1);
        $this->assertDatabaseCount('cash_settlements', 1);
        $this->assertDatabaseCount('journals', 2);
    }

    public function test_owner_verification_can_post_to_tenant_cash_account_1000(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['is_workshop' => false]);
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $cashier->branches()->attach($branch);
        $this->grantRequestPermission($tenant, 'cashier');

        $cashAccount = ChartOfAccount::withoutGlobalScope('tenant')->firstOrCreate(
            ['tenant_id' => $tenant->id, 'code' => '1000'], [
            'tenant_id' => $tenant->id,
            'code' => '1000',
            'name' => 'Kas Besar Tenant',
            'account_type' => 'asset',
            'is_system' => true,
            'is_active' => true,
        ]);

        $this->postOpeningCashBalance($tenant, $branch, '200000.00');

        $this->actingAs($cashier);
        $request = app(SubmitCashDepositRequest::class)->handle(
            tenantId: $tenant->id,
            branchId: $branch->id,
            targetCoaId: $cashAccount->id,
            amount: '150000',
            notes: 'Setor ke kas besar tenant',
        );

        $this->actingAs($owner);
        $posted = app(ReviewCashDepositRequest::class)->post(
            requestId: $request->id,
            verifiedAmount: '150000',
        );

        $this->assertSame(CashDepositRequest::STATUS_POSTED, $posted->status);
        $this->assertSame($cashAccount->id, $posted->target_coa_id);
        $this->assertNull($posted->settlement->target_bank_id);
        $this->assertSame($cashAccount->id, $posted->settlement->target_coa_id);

        $journal = Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('reference_type', 'cash_settlement')
            ->where('reference_id', $posted->settlement_id)
            ->with('entries')
            ->sole();

        $debitEntry = $journal->entries->firstWhere('coa_id', $cashAccount->id);
        $this->assertNotNull($debitEntry);
        $this->assertSame('150000.00', $debitEntry->debit);
    }

    public function test_owner_can_reject_request_without_creating_journal(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $cashier->branches()->attach($branch);
        $this->grantRequestPermission($tenant, 'cashier');

        $this->actingAs($cashier);
        $bank = $this->makeBankAccount($tenant);
        $request = app(SubmitCashDepositRequest::class)->handle($tenant->id, $branch->id, $bank->coa_id, '100000');

        $this->actingAs($owner);
        $rejected = app(ReviewCashDepositRequest::class)->reject($request->id, 'Nominal tidak sesuai hasil hitung kas.');

        $this->assertSame(CashDepositRequest::STATUS_REJECTED, $rejected->status);
        $this->assertDatabaseCount('cash_settlements', 0);
        $this->assertDatabaseCount('journals', 0);
    }

    public function test_owner_resource_is_tenant_scoped_and_unavailable_to_staff(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $foreignOwner = User::factory()->for($foreignTenant)->withRole('tenant_owner')->create();
        $staff = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $localBranch = Branch::factory()->for($tenant)->create();
        $foreignBranch = Branch::factory()->for($foreignTenant)->create();

        $localRequest = CashDepositRequest::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $localBranch->id,
            'requested_by' => $owner->id,
            'amount' => '100000.00',
            'status' => CashDepositRequest::STATUS_PENDING,
            'requested_at' => now(),
        ]);
        $foreignRequest = CashDepositRequest::withoutGlobalScope('tenant')->create([
            'tenant_id' => $foreignTenant->id,
            'branch_id' => $foreignBranch->id,
            'requested_by' => $foreignOwner->id,
            'amount' => '200000.00',
            'status' => CashDepositRequest::STATUS_PENDING,
            'requested_at' => now(),
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');

        $this->assertSame(
            [$localRequest->id],
            CashDepositRequest::withoutGlobalScope('tenant')->where('tenant_id', $tenant->id)->pluck('id')->all(),
        );
        $this->assertNotContains(
            $foreignRequest->id,
            CashDepositRequest::withoutGlobalScope('tenant')->where('tenant_id', $tenant->id)->pluck('id')->all(),
        );
        $this->assertContains(
            OwnerCashSettlementResource::class,
            Filament::getPanel('owner')->getResources(),
        );

        $this->actingAs($staff);
        $this->assertNotContains(
            'App\\Filament\\Owner\\Resources\\CashDepositRequests\\CashDepositRequestResource',
            Filament::getPanel('owner')->getResources(),
        );
    }

    private function grantRequestPermission(Tenant $tenant, string $role): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'cash_settlements.request'],
            ['name' => 'Ajukan Setoran Kas', 'group' => 'Keuangan'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $tenant->id,
            'role' => $role,
            'permission_id' => $permission->id,
        ]);
    }

    private function makeBankAccount(Tenant $tenant): BankAccount
    {
        $bankCoa = ChartOfAccount::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'code' => '9301',
            'name' => 'Bank Setoran Kas',
            'account_type' => 'asset',
            'is_system' => false,
            'is_active' => true,
        ]);

        return BankAccount::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'coa_id' => $bankCoa->id,
            'bank_name' => 'Bank Setoran Kas',
            'account_number' => 'CASH-DEP-'.$tenant->id,
            'holder_name' => 'Owner',
            'is_active' => true,
        ]);
    }

    private function postOpeningCashBalance(Tenant $tenant, Branch $branch, string $amount): void
    {
        app(CreateJournal::class)->handle(
            tenantId: $tenant->id,
            branchId: $branch->id,
            journalDate: now(),
            referenceType: 'cash_deposit_test_opening',
            referenceId: $branch->id,
            description: 'Saldo awal kas laci',
            entries: [
                ['account_code' => $branch->cashAccount()->firstOrFail()->code, 'debit' => $amount, 'credit' => '0.00'],
                ['account_code' => '3000', 'debit' => '0.00', 'credit' => $amount],
            ],
        );
    }
}
