<?php

namespace Tests\\Feature;

use App\\Actions\\Accounting\\EnsureBranchCashAccount;
use App\\Console\\Commands\\ProvisionBranchCashAccounts;
use App\\Models\\Branch;
use App\\Models\\ChartOfAccount;
use App\\Models\\Tenant;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Tests\\TestCase;

class ProvisionBranchCashAccountsTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_provisions_cash_accounts_for_existing_outlets_and_workshops(): void
    {
        $tenant = Tenant::factory()->create();

        $outlet = Branch::withoutEvents(fn () => Branch::factory()->for($tenant)->create([
            'name' => 'Outlet Existing',
            'is_workshop' => false,
        ]));

        $workshop = Branch::withoutEvents(fn () => Branch::factory()->for($tenant)->create([
            'name' => 'Workshop Existing',
            'is_workshop' => true,
        ]));

        $this->artisan('accounting:provision-branch-cash-accounts --tenant='.$tenant->id)
            ->expectsOutput('Provisioning akun kas selesai: 2 outlet/workshop diproses.')
            ->assertSuccessful();

        $outletCash = $outlet->cashAccount()->firstOrFail();
        $workshopCash = $workshop->cashAccount()->firstOrFail();

        $this->assertSame('CASH-'.$outlet->id, $outletCash->code);
        $this->assertSame('G110', $outletCash->parent()->value('code'));
        $this->assertSame('Kas Outlet - Outlet Existing', $outletCash->name);

        $this->assertSame('CASH-'.$workshop->id, $workshopCash->code);
        $this->assertSame('G110', $workshopCash->parent()->value('code'));
        $this->assertSame('Kas Workshop - Workshop Existing', $workshopCash->name);
    }

    public function test_command_is_idempotent_and_does_not_duplicate_existing_cash_accounts(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();

        $this->artisan('accounting:provision-branch-cash-accounts --tenant='.$tenant->id)
            ->assertSuccessful();

        $firstAccountId = $branch->cashAccount()->value('id');

        $this->artisan('accounting:provision-branch-cash-accounts --tenant='.$tenant->id)
            ->assertSuccessful();

        $this->assertSame($firstAccountId, $branch->cashAccount()->value('id'));
        $this->assertSame(1, ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)
            ->count());
    }

    public function test_command_can_process_all_tenants_when_no_tenant_filter_is_given(): void
    {
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();

        $branchA = Branch::withoutEvents(fn () => Branch::factory()->for($tenantA)->create());
        $branchB = Branch::withoutEvents(fn () => Branch::factory()->for($tenantB)->create());

        $this->artisan('accounting:provision-branch-cash-accounts')
            ->expectsOutput('Provisioning akun kas selesai: 2 outlet/workshop diproses.')
            ->assertSuccessful();

        $this->assertNotNull($branchA->cashAccount()->first());
        $this->assertNotNull($branchB->cashAccount()->first());
    }

    public function test_command_rejects_invalid_tenant_filter(): void
    {
        $this->artisan('accounting:provision-branch-cash-accounts --tenant=abc')
            ->expectsOutput('Tenant ID harus berupa bilangan bulat positif.')
            ->assertFailed();
    }
}
