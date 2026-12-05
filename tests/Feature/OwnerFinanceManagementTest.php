<?php

namespace Tests\Feature;

use App\Filament\Owner\Pages\AccountingReports;
use App\Filament\Owner\Pages\ManualJournal;
use App\Filament\Owner\Resources\BankAccounts\BankAccountResource;
use App\Filament\Owner\Resources\CashSettlements\CashSettlementResource;
use App\Filament\Owner\Resources\ChartOfAccounts\ChartOfAccountResource;
use App\Filament\Owner\Resources\EdcMachines\EdcMachineResource;
use App\Filament\Owner\Resources\Expenses\ExpenseResource;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerFinanceManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_resources_and_pages_are_restricted_to_active_tenant_owners(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $staff = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $inactiveOwner = User::factory()->for($tenant)->withRole('tenant_owner')->create(['is_active' => false]);

        $resources = [ChartOfAccountResource::class, BankAccountResource::class, EdcMachineResource::class, ExpenseResource::class, CashSettlementResource::class];

        $this->actingAs($owner);
        foreach ($resources as $resource) $this->assertTrue($resource::canAccess());
        $this->assertTrue(AccountingReports::canAccess());
        $this->assertTrue(ManualJournal::canAccess());

        $this->actingAs($staff);
        foreach ($resources as $resource) $this->assertFalse($resource::canAccess());
        $this->assertFalse(AccountingReports::canAccess());
        $this->assertFalse(ManualJournal::canAccess());

        $this->actingAs($inactiveOwner);
        foreach ($resources as $resource) $this->assertFalse($resource::canAccess());
        $this->assertFalse(AccountingReports::canAccess());
        $this->assertFalse(ManualJournal::canAccess());
    }

    public function test_owner_finance_queries_are_isolated_by_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        // New tenants are provisioned with the standard chart of accounts.
        // Use tenant-specific custom codes so this test adds records rather than
        // colliding with the default Kas (1000) and Bank (1010) accounts.
        $account = ChartOfAccount::query()->create(['tenant_id' => $tenant->id, 'code' => '9900', 'name' => 'Kas Pengujian', 'account_type' => 'asset', 'is_system' => false, 'is_active' => true]);
        $foreignAccount = ChartOfAccount::query()->create(['tenant_id' => $foreignTenant->id, 'code' => '9900', 'name' => 'Kas Asing', 'account_type' => 'asset', 'is_system' => false, 'is_active' => true]);
        $bank = BankAccount::query()->create(['tenant_id' => $tenant->id, 'coa_id' => $account->id, 'bank_name' => 'Bank Lokal', 'account_number' => '123456789', 'holder_name' => 'Pemilik', 'is_active' => true]);
        $foreignBank = BankAccount::query()->create(['tenant_id' => $foreignTenant->id, 'coa_id' => $foreignAccount->id, 'bank_name' => 'Bank Asing', 'account_number' => '987654321', 'holder_name' => 'Pemilik Asing', 'is_active' => true]);

        Filament::setCurrentPanel('owner');
        $this->actingAs($owner);

        $this->assertContains($account->id, ChartOfAccountResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$bank->id], BankAccountResource::getEloquentQuery()->pluck('id')->all());
        $this->assertNotContains($foreignAccount->id, ChartOfAccountResource::getEloquentQuery()->pluck('id')->all());
        $this->assertNotContains($foreignBank->id, BankAccountResource::getEloquentQuery()->pluck('id')->all());
    }

    public function test_owner_panel_discovers_finance_resources_and_pages(): void
    {
        $panel = Filament::getPanel('owner');

        foreach ([ChartOfAccountResource::class, BankAccountResource::class, EdcMachineResource::class, ExpenseResource::class, CashSettlementResource::class] as $resource) {
            $this->assertContains($resource, $panel->getResources());
        }

        foreach ([AccountingReports::class, ManualJournal::class] as $page) {
            $this->assertContains($page, $panel->getPages());
        }
    }
}
