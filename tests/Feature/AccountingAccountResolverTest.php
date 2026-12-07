<?php

namespace Tests\\Feature;

use App\\Actions\\Accounting\\AccountingAccountResolver;
use App\\Models\\Branch;
use App\\Models\\ChartOfAccount;
use App\\Models\\Tenant;
use DomainException;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Tests\\TestCase;

class AccountingAccountResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_cash_resolver_returns_the_cash_account_for_the_requested_branch(): void
    {
        $tenant = Tenant::factory()->create();
        $outlet = Branch::factory()->for($tenant)->create(['is_workshop' => false]);
        $workshop = Branch::factory()->for($tenant)->create(['is_workshop' => true]);

        $outletCash = app(AccountingAccountResolver::class)->cash($tenant->id, $outlet->id);
        $workshopCash = app(AccountingAccountResolver::class)->cash($tenant->id, $workshop->id);

        $this->assertSame($outlet->cashAccount()->firstOrFail()->id, $outletCash->id);
        $this->assertSame($workshop->cashAccount()->firstOrFail()->id, $workshopCash->id);
        $this->assertNotSame($outletCash->id, $workshopCash->id);
        $this->assertNotSame('1000', $outletCash->code);
        $this->assertNotSame('1000', $workshopCash->code);
    }

    public function test_legacy_tenant_cash_account_is_only_used_without_branch_context(): void
    {
        $tenant = Tenant::factory()->create();

        $account = app(AccountingAccountResolver::class)->cash($tenant->id, null);

        $this->assertSame('1000', $account->code);
        $this->assertNull($account->branch_id);
    }

    public function test_cash_resolver_rejects_a_branch_from_another_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $foreignBranch = Branch::factory()->for($foreignTenant)->create();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cabang kas tidak ditemukan, nonaktif, atau bukan milik tenant ini.');

        app(AccountingAccountResolver::class)->cash($tenant->id, $foreignBranch->id);
    }

    public function test_cash_resolver_rejects_a_branch_without_an_active_cash_account(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();

        $branch->cashAccount()->firstOrFail()->update(['is_active' => false]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Akun kas untuk cabang ini tidak tersedia, nonaktif, atau tidak valid.');

        app(AccountingAccountResolver::class)->cash($tenant->id, $branch->id);
    }
}
