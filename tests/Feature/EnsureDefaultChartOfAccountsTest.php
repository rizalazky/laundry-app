<?php

namespace Tests\Feature;

use App\Actions\Accounting\EnsureDefaultChartOfAccounts;
use App\Models\ChartOfAccount;
use App\Models\Tenant;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EnsureDefaultChartOfAccountsTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_loan_receivable_account_is_provisioned_as_a_tenant_level_asset_detail(): void
    {
        $tenant = Tenant::factory()->create();

        $account = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', '1110')
            ->sole();

        $parent = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', 'G140')
            ->sole();

        $this->assertSame('Piutang Kasbon Karyawan', $account->name);
        $this->assertSame('asset', $account->account_type);
        $this->assertFalse($account->is_group);
        $this->assertTrue($account->is_system);
        $this->assertTrue($account->is_active);
        $this->assertNull($account->branch_id);
        $this->assertSame($parent->id, $account->parent_id);
        $this->assertTrue($account->canReceiveJournalEntries());
    }

    public function test_employee_loan_receivable_provisioning_is_idempotent_and_tenant_scoped(): void
    {
        $tenant = Tenant::factory()->create();
        $otherTenant = Tenant::factory()->create();

        $firstAccount = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', '1110')
            ->sole();

        app(EnsureDefaultChartOfAccounts::class)->handle($tenant);
        app(EnsureDefaultChartOfAccounts::class)->handle($otherTenant);

        $this->assertSame(
            $firstAccount->id,
            ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenant->id)
                ->where('code', '1110')
                ->sole()
                ->id,
        );

        $this->assertSame(
            1,
            ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenant->id)
                ->where('code', '1110')
                ->count(),
        );

        $this->assertSame(
            1,
            ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $otherTenant->id)
                ->where('code', '1110')
                ->count(),
        );
    }

    public function test_employee_loan_receivable_provisioning_rejects_a_conflicting_custom_account_code(): void
    {
        $tenant = Tenant::factory()->create();

        ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', '1110')
            ->update([
                'name' => 'Akun Kustom yang Berbeda',
                'is_system' => false,
            ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Kode COA 1110 telah digunakan atau konfigurasinya tidak sesuai.');

        app(EnsureDefaultChartOfAccounts::class)->handle($tenant);
    }
}
