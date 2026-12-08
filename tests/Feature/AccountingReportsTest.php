<?php

namespace Tests\Feature;

use App\Actions\Accounting\CreateJournal;
use App\Actions\Accounting\EnsureDefaultChartOfAccounts;
use App\Actions\Accounting\GenerateFinancialReports;
use App\Filament\App\Pages\AccountingReports;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccountingReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_owner_can_view_financial_report_tabs_and_income_statement_data(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->postJournal($tenant->id, $branch->id, '2026-01-10 09:00:00', 'Pendapatan laundry', [
            ['account_code' => '1000', 'debit' => '200000', 'credit' => '0'],
            ['account_code' => '4000', 'debit' => '0', 'credit' => '200000'],
        ]);
        $this->postJournal($tenant->id, $branch->id, '2026-01-11 09:00:00', 'Biaya operasional', [
            ['account_code' => '5400', 'debit' => '50000', 'credit' => '0'],
            ['account_code' => '1000', 'debit' => '0', 'credit' => '50000'],
        ]);

        $this->actingAs($owner);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        Livewire::test(AccountingReports::class)
            ->assertSee('Jurnal Umum')
            ->assertSee('Buku Besar')
            ->assertSee('Laba Rugi')
            ->assertSee('Neraca')
            ->assertSee('Perubahan Modal')
            ->set('fromDate', '2026-01-01')
            ->set('toDate', '2026-01-31')
            ->set('reportType', 'income-statement')
            ->assertSee('4000')
            ->assertSee('Omzet kotor')
            ->assertSee('Diskon penjualan')
            ->assertSee('Omzet bersih')
            ->assertSee('200.000,00')
            ->assertSee('50.000,00')
            ->assertSee('150.000,00')
            ->set('reportType', 'statement-of-equity')
            ->assertSee('Saldo ekuitas awal')
            ->assertSee('Laba / rugi periode')
            ->assertSee('Saldo ekuitas akhir');
    }

    public function test_statement_of_changes_in_equity_reconciles_opening_profit_owner_contribution_and_withdrawal(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->postJournal($tenant->id, $branch->id, '2025-12-15 09:00:00', 'Modal awal', [
            ['account_code' => '1000', 'debit' => '500000', 'credit' => '0'],
            ['account_code' => '3000', 'debit' => '0', 'credit' => '500000'],
        ]);
        $this->postJournal($tenant->id, $branch->id, '2026-01-10 09:00:00', 'Pendapatan laundry', [
            ['account_code' => '1000', 'debit' => '200000', 'credit' => '0'],
            ['account_code' => '4000', 'debit' => '0', 'credit' => '200000'],
        ]);
        $this->postJournal($tenant->id, $branch->id, '2026-01-11 09:00:00', 'Biaya operasional', [
            ['account_code' => '5400', 'debit' => '50000', 'credit' => '0'],
            ['account_code' => '1000', 'debit' => '0', 'credit' => '50000'],
        ]);
        $this->postJournal($tenant->id, $branch->id, '2026-01-12 09:00:00', 'Tambahan modal', [
            ['account_code' => '1000', 'debit' => '100000', 'credit' => '0'],
            ['account_code' => '3000', 'debit' => '0', 'credit' => '100000'],
        ]);
        $this->postJournal($tenant->id, $branch->id, '2026-01-13 09:00:00', 'Pengambilan prive', [
            ['account_code' => '3100', 'debit' => '20000', 'credit' => '0'],
            ['account_code' => '1000', 'debit' => '0', 'credit' => '20000'],
        ]);

        $this->actingAs($owner);

        $report = app(GenerateFinancialReports::class)->statementOfChangesInEquity(
            $tenant->id,
            CarbonImmutable::parse('2026-01-01 00:00:00'),
            CarbonImmutable::parse('2026-01-31 23:59:59'),
            $branch->id,
        );

        $this->assertSame('500000.00', $report['opening_equity']);
        $this->assertSame('150000.00', $report['net_income']);
        $this->assertSame('80000.00', $report['total_equity_movements']);
        $this->assertSame('730000.00', $report['closing_equity']);
        $this->assertSame('0.00', $report['reconciliation_difference']);
        $this->assertTrue($report['is_reconciled']);
        $this->assertSame(
            [
                'G300' => '80000.00',
                'G310' => '100000.00',
                '3000' => '100000.00',
                'G320' => '-20000.00',
                '3100' => '-20000.00',
            ],
            $report['equity_movements']
                ->mapWithKeys(fn (array $movement): array => [$movement['account']->code => $movement['amount']])
                ->all(),
        );
    }

    public function test_non_owner_cannot_expand_report_scope_beyond_current_branch(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $otherBranch = Branch::factory()->for($tenant)->create();
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($branch);
        $reportsPermission = Permission::query()->firstOrCreate(
            ['slug' => 'reports.view'],
            ['name' => 'Lihat Laporan', 'group' => 'Laporan'],
        );
        RolePermission::query()->create([
            'tenant_id' => $tenant->id,
            'role' => 'branch_manager',
            'permission_id' => $reportsPermission->id,
        ]);

        $this->postJournal($tenant->id, $branch->id, '2026-01-10 09:00:00', 'Jurnal cabang sendiri', [
            ['account_code' => '1000', 'debit' => '100000', 'credit' => '0'],
            ['account_code' => '3000', 'debit' => '0', 'credit' => '100000'],
        ]);
        $this->postJournal($tenant->id, $otherBranch->id, '2026-01-10 10:00:00', 'Jurnal cabang lain', [
            ['account_code' => '1000', 'debit' => '200000', 'credit' => '0'],
            ['account_code' => '3000', 'debit' => '0', 'credit' => '200000'],
        ]);

        $this->actingAs($manager);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        Livewire::test(AccountingReports::class)
            ->set('fromDate', '2026-01-01')
            ->set('toDate', '2026-01-31')
            ->set('branchId', 'all')
            ->assertSee('Jurnal cabang sendiri')
            ->assertDontSee('Jurnal cabang lain');
    }

    public function test_page_is_not_available_to_inactive_or_unassigned_users(): void
    {
        $this->assertFalse(AccountingReports::canAccess());

        $tenant = Tenant::factory()->create();
        $inactiveOwner = User::factory()->for($tenant)->withRole('tenant_owner')->create([
            'is_active' => false,
        ]);

        $this->actingAs($inactiveOwner);

        $this->assertFalse(AccountingReports::canAccess());
    }

    public static function configurableStaffRoles(): array
    {
        return [
            'cashier' => ['cashier'],
            'operator' => ['operator'],
            'branch manager' => ['branch_manager'],
        ];
    }

    #[DataProvider('configurableStaffRoles')]
    public function test_staff_without_reports_view_permission_cannot_access_accounting_reports(string $role): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->for($tenant)->withRole($role)->create();

        $this->actingAs($user);

        $this->assertFalse(AccountingReports::canAccess());
    }

    #[DataProvider('configurableStaffRoles')]
    public function test_staff_with_reports_view_permission_can_access_accounting_reports(string $role): void
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->for($tenant)->withRole($role)->create();
        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'reports.view'],
            ['name' => 'Lihat Laporan', 'group' => 'Laporan'],
        );

        RolePermission::query()->create([
            'tenant_id' => $tenant->id,
            'role' => $role,
            'permission_id' => $permission->id,
        ]);

        $this->actingAs($user);

        $this->assertTrue(AccountingReports::canAccess());
    }

    public function test_tenant_owner_retains_accounting_reports_access_without_matrix_assignment(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);

        $this->assertTrue(AccountingReports::canAccess());
    }


    public function test_accounting_report_page_is_denied_after_authenticated_owner_is_deactivated(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        $component = Livewire::test(AccountingReports::class);

        // Keep Auth's in-memory owner active while persisting deactivation.
        User::query()->whereKey($owner->getKey())->update(['is_active' => false]);

        $component->call('getReportData')->assertForbidden();
    }

    public function test_accounting_report_data_is_denied_after_reports_permission_is_revoked(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($branch);

        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'reports.view'],
            ['name' => 'Lihat Laporan', 'group' => 'Laporan'],
        );

        RolePermission::query()->create([
            'tenant_id' => $tenant->id,
            'role' => 'branch_manager',
            'permission_id' => $permission->id,
        ]);

        $this->actingAs($manager);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        $component = Livewire::test(AccountingReports::class);

        RolePermission::query()
            ->where('tenant_id', $tenant->id)
            ->where('role', 'branch_manager')
            ->where('permission_id', $permission->id)
            ->delete();

        $component->call('getReportData')->assertForbidden();
    }

    public function test_financial_statements_aggregate_nested_group_accounts_without_double_counting(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $revenueParent = ChartOfAccount::query()
            ->where('code', 'G410')
            ->firstOrFail();

        $nestedGroup = ChartOfAccount::query()->create([
            'tenant_id' => $tenant->id,
            'parent_id' => $revenueParent->id,
            'code' => 'G411',
            'name' => 'Pendapatan Tambahan',
            'account_type' => 'revenue',
            'is_group' => true,
            'is_system' => false,
            'is_active' => true,
        ]);

        ChartOfAccount::query()->create([
            'tenant_id' => $tenant->id,
            'parent_id' => $nestedGroup->id,
            'code' => '4111',
            'name' => 'Pendapatan Antar Jemput',
            'account_type' => 'revenue',
            'is_group' => false,
            'is_system' => false,
            'is_active' => true,
        ]);

        $this->postJournal($tenant->id, $branch->id, '2026-01-10 09:00:00', 'Pendapatan jasa', [
            ['account_code' => '1000', 'debit' => '100000', 'credit' => '0'],
            ['account_code' => '4000', 'debit' => '0', 'credit' => '100000'],
        ]);
        $this->postJournal($tenant->id, $branch->id, '2026-01-11 09:00:00', 'Pendapatan antar jemput', [
            ['account_code' => '1000', 'debit' => '50000', 'credit' => '0'],
            ['account_code' => '4111', 'debit' => '0', 'credit' => '50000'],
        ]);
        $this->postJournal($tenant->id, $branch->id, '2026-01-12 09:00:00', 'Biaya operasional', [
            ['account_code' => '5400', 'debit' => '20000', 'credit' => '0'],
            ['account_code' => '1000', 'debit' => '0', 'credit' => '20000'],
        ]);
        $this->postJournal($tenant->id, $branch->id, '2026-01-13 09:00:00', 'Tambahan modal', [
            ['account_code' => '1000', 'debit' => '25000', 'credit' => '0'],
            ['account_code' => '3000', 'debit' => '0', 'credit' => '25000'],
        ]);

        $this->actingAs($owner);

        $reports = app(GenerateFinancialReports::class);
        $from = CarbonImmutable::parse('2026-01-01 00:00:00');
        $to = CarbonImmutable::parse('2026-01-31 23:59:59');

        $income = $reports->incomeStatement($tenant->id, $from, $to, $branch->id);
        $revenueRows = $income['revenue_accounts']->mapWithKeys(
            fn (array $row): array => [$row['account']->code => $row['amount']],
        )->all();

        $this->assertSame('150000.00', $income['total_revenue']);
        $this->assertSame('20000.00', $income['total_expenses']);
        $this->assertSame('130000.00', $income['net_income']);
        $this->assertSame('150000.00', $revenueRows['G400']);
        $this->assertSame('150000.00', $revenueRows['G410']);
        $this->assertSame('50000.00', $revenueRows['G411']);
        $this->assertSame('100000.00', $revenueRows['4000']);
        $this->assertSame('50000.00', $revenueRows['4111']);

        $balanceSheet = $reports->balanceSheet($tenant->id, $to, $branch->id);
        $assetRows = $balanceSheet['asset_accounts']->mapWithKeys(
            fn (array $row): array => [$row['account']->code => $row['amount']],
        )->all();
        $equityRows = $balanceSheet['equity_accounts']->mapWithKeys(
            fn (array $row): array => [$row['account']->code => $row['amount']],
        )->all();

        $this->assertSame('155000.00', $balanceSheet['total_assets']);
        $this->assertSame('155000.00', $assetRows['G100']);
        $this->assertSame('155000.00', $assetRows['G110']);
        $this->assertSame('25000.00', $equityRows['G300']);
        $this->assertSame('25000.00', $equityRows['G310']);
        $this->assertSame('25000.00', $equityRows['3000']);
        $this->assertSame('155000.00', $balanceSheet['total_liabilities_and_equity']);
        $this->assertTrue($balanceSheet['is_balanced']);

        $equityStatement = $reports->statementOfChangesInEquity($tenant->id, $from, $to, $branch->id);
        $movementRows = $equityStatement['equity_movements']->mapWithKeys(
            fn (array $row): array => [$row['account']->code => $row['amount']],
        )->all();

        $this->assertSame('25000.00', $equityStatement['total_equity_movements']);
        $this->assertSame('25000.00', $movementRows['G300']);
        $this->assertSame('25000.00', $movementRows['G310']);
        $this->assertSame('25000.00', $movementRows['3000']);
        $this->assertSame('0.00', $equityStatement['reconciliation_difference']);
        $this->assertTrue($equityStatement['is_reconciled']);
    }

    public function test_backfilling_coa_hierarchy_preserves_historical_journal_balances(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->postJournal($tenant->id, $branch->id, '2026-01-10 09:00:00', 'Pendapatan historis', [
            ['account_code' => '1000', 'debit' => '100000', 'credit' => '0'],
            ['account_code' => '4000', 'debit' => '0', 'credit' => '100000'],
        ]);
        $this->postJournal($tenant->id, $branch->id, '2026-01-11 09:00:00', 'Biaya historis', [
            ['account_code' => '5400', 'debit' => '25000', 'credit' => '0'],
            ['account_code' => '1000', 'debit' => '0', 'credit' => '25000'],
        ]);

        $revenueAccount = ChartOfAccount::query()->where('code', '4000')->firstOrFail();
        $expenseAccount = ChartOfAccount::query()->where('code', '5400')->firstOrFail();

        // Simulate a legacy tenant whose posting accounts have not been attached
        // to the newly provisioned category tree yet.
        $revenueAccount->forceFill(['parent_id' => null])->save();
        $expenseAccount->forceFill(['parent_id' => null])->save();

        $this->actingAs($owner);

        $reports = app(GenerateFinancialReports::class);
        $from = CarbonImmutable::parse('2026-01-01 00:00:00');
        $to = CarbonImmutable::parse('2026-01-31 23:59:59');

        $incomeBefore = $reports->incomeStatement($tenant->id, $from, $to, $branch->id);
        $balanceBefore = $reports->balanceSheet($tenant->id, $to, $branch->id);
        $journalEntriesBefore = DB::table('journal_entries')
            ->where('tenant_id', $tenant->id)
            ->orderBy('id')
            ->get(['id', 'journal_id', 'coa_id', 'debit', 'credit'])
            ->map(fn (object $entry): array => (array) $entry)
            ->all();

        app(EnsureDefaultChartOfAccounts::class)->handle($tenant->id);

        $incomeAfter = $reports->incomeStatement($tenant->id, $from, $to, $branch->id);
        $balanceAfter = $reports->balanceSheet($tenant->id, $to, $branch->id);
        $journalEntriesAfter = DB::table('journal_entries')
            ->where('tenant_id', $tenant->id)
            ->orderBy('id')
            ->get(['id', 'journal_id', 'coa_id', 'debit', 'credit'])
            ->map(fn (object $entry): array => (array) $entry)
            ->all();

        $this->assertSame($incomeBefore['total_revenue'], $incomeAfter['total_revenue']);
        $this->assertSame($incomeBefore['total_expenses'], $incomeAfter['total_expenses']);
        $this->assertSame($incomeBefore['net_income'], $incomeAfter['net_income']);
        $this->assertSame($balanceBefore['total_assets'], $balanceAfter['total_assets']);
        $this->assertSame($balanceBefore['total_equity'], $balanceAfter['total_equity']);
        $this->assertSame($journalEntriesBefore, $journalEntriesAfter);
        $this->assertNotNull($revenueAccount->fresh()->parent_id);
        $this->assertNotNull($expenseAccount->fresh()->parent_id);
    }

    public function test_general_ledger_rejects_group_accounts_and_selector_only_offers_posting_accounts(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $group = ChartOfAccount::query()->where('code', 'G100')->firstOrFail();

        $this->actingAs($owner);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch);

        $this->assertArrayNotHasKey($group->id, app(AccountingReports::class)->getAccountOptions());

        $this->expectException(\DomainException::class);
        app(GenerateFinancialReports::class)->generalLedger(
            $tenant->id,
            $group->id,
            CarbonImmutable::parse('2026-01-01'),
            CarbonImmutable::parse('2026-01-31 23:59:59'),
            $branch->id,
        );
    }

    /**
     * @param  list<array{account_code: string, debit: string, credit: string}>  $entries
     */
    private function postJournal(int $tenantId, ?int $branchId, string $date, string $description, array $entries): void
    {
        app(CreateJournal::class)->handle(
            tenantId: $tenantId,
            branchId: $branchId,
            journalDate: CarbonImmutable::parse($date),
            referenceType: null,
            referenceId: null,
            description: $description,
            entries: $entries,
        );
    }
}
