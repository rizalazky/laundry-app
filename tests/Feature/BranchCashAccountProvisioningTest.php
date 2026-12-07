<?php

namespace Tests\Feature;

use App\Actions\Accounting\EnsureBranchCashAccount;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchCashAccountProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_an_outlet_automatically_creates_its_cash_posting_account(): void
    {
        $tenant = Tenant::factory()->create();

        $branch = Branch::factory()->for($tenant)->create([
            'code' => 'DGO',
            'name' => 'Outlet Dago',
            'is_workshop' => false,
        ]);

        $account = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->sole();

        $this->assertSame('CASH-'.$branch->id, $account->code);
        $this->assertSame('Kas Outlet - Outlet Dago', $account->name);
        $this->assertSame('asset', $account->account_type);
        $this->assertFalse($account->is_group);
        $this->assertTrue($account->is_system);
        $this->assertSame('G110', $account->parent()->value('code'));
        $this->assertTrue($account->canReceiveJournalEntries());
        $this->assertSame($branch->id, $account->branch->id);
        $this->assertSame($account->id, $branch->cashAccount->id);
    }

    public function test_creating_a_workshop_automatically_creates_a_separate_cash_account(): void
    {
        $tenant = Tenant::factory()->create();

        $workshop = Branch::factory()->for($tenant)->create([
            'code' => 'WSH',
            'name' => 'Workshop Pusat',
            'is_workshop' => true,
        ]);

        $account = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('branch_id', $workshop->id)
            ->sole();

        $this->assertSame('Kas Workshop - Workshop Pusat', $account->name);
        $this->assertSame('asset', $account->account_type);
        $this->assertSame('G110', $account->parent()->value('code'));
    }

    public function test_branch_cash_account_provisioning_is_idempotent(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();

        $first = app(EnsureBranchCashAccount::class)->handle($branch);
        $second = app(EnsureBranchCashAccount::class)->handle($branch);

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertDatabaseCount('chart_of_accounts', 42);
    }

    public function test_each_tenant_and_branch_gets_an_isolated_cash_account(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();

        $branchA = Branch::factory()->for($tenantA)->create();
        $branchB = Branch::factory()->for($tenantB)->create();

        $accountA = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantA->id)
            ->where('branch_id', $branchA->id)
            ->sole();

        $accountB = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantB->id)
            ->where('branch_id', $branchB->id)
            ->sole();

        $this->assertNotSame($accountA->getKey(), $accountB->getKey());
        $this->assertSame($tenantA->id, $accountA->tenant_id);
        $this->assertSame($tenantB->id, $accountB->tenant_id);
    }

    public function test_branch_rename_updates_only_the_managed_cash_account_label(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['name' => 'Outlet Lama']);
        $account = $branch->cashAccount;

        $branch->update(['name' => 'Outlet Baru']);

        $this->assertSame('Kas Outlet - Outlet Baru', $account->fresh()->name);
    }

    public function test_deactivation_soft_deletion_and_restoration_preserve_the_cash_account(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $account = $branch->cashAccount;

        $branch->update(['is_active' => false]);
        $this->assertFalse($account->fresh()->is_active);

        $branch->update(['is_active' => true]);
        $this->assertTrue($account->fresh()->is_active);

        $branch->delete();
        $this->assertDatabaseHas('chart_of_accounts', ['id' => $account->id]);
        $this->assertFalse($account->fresh()->is_active);

        $branch->restore();
        $this->assertTrue($account->fresh()->is_active);
    }

    public function test_branch_creation_and_cash_account_provisioning_roll_back_together(): void
    {
        $tenant = Tenant::factory()->create();

        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($tenant): void {
                Branch::factory()->for($tenant)->create(['code' => 'ROLLBACK']);
                throw new \RuntimeException('Force transaction rollback.');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('Force transaction rollback.', $exception->getMessage());
        }

        $this->assertDatabaseMissing('branches', ['tenant_id' => $tenant->id, 'code' => 'ROLLBACK']);
        $this->assertDatabaseCount('chart_of_accounts', 41);
    }

    public function test_branch_cash_account_cannot_reference_another_tenants_branch(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();
        $branchA = Branch::factory()->for($tenantA)->create();
        $branchB = Branch::factory()->for($tenantB)->create();
        $accountA = $branchA->cashAccount;

        $this->expectException(QueryException::class);

        ChartOfAccount::withoutGlobalScope('tenant')
            ->whereKey($accountA->getKey())
            ->update(['branch_id' => $branchB->id]);
    }
}
