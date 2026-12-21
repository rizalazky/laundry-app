<?php

namespace Tests\Feature;

use App\Actions\Accounting\RecordCapitalMovement;
use App\Filament\Owner\Resources\CapitalMovements\CapitalMovementResource;
use App\Filament\Owner\Resources\CapitalMovements\Pages\CreateCapitalMovement;
use App\Filament\Owner\Resources\Investors\InvestorResource;
use App\Filament\Owner\Resources\ProfitSharings\ProfitSharingResource;
use App\Models\BankAccount;\nuse App\Models\Branch;\nuse App\Models\ChartOfAccount;
use App\Models\CapitalMovement;
use App\Models\Investor;
use App\Models\ProfitSharing;
use App\Models\Journal;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OwnerInvestorCapitalManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_investor_resources_are_restricted_and_tenant_scoped(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $staff = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $branch = Branch::factory()->for($tenant)->create();
        $foreignBranch = Branch::factory()->for($foreignTenant)->create();
        $investor = Investor::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'name' => 'Investor Lokal',
            'capital_amount' => '1000000.00',
            'share_percent' => '20.00',
            'is_active' => true,
        ]);
        $foreignInvestor = Investor::withoutGlobalScope('tenant')->create([
            'tenant_id' => $foreignTenant->id,
            'branch_id' => $foreignBranch->id,
            'name' => 'Investor Asing',
            'capital_amount' => '1000000.00',
            'share_percent' => '20.00',
            'is_active' => true,
        ]);
        ProfitSharing::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'investor_id' => $investor->id,
            'period_month' => '2026-10',
            'net_profit_base' => '100000.00',
            'share_percent_snapshot' => '20.00',
            'payout_amount' => '20000.00',
            'status' => 'draft',
        ]);
        ProfitSharing::withoutGlobalScope('tenant')->create([
            'tenant_id' => $foreignTenant->id,
            'investor_id' => $foreignInvestor->id,
            'period_month' => '2026-10',
            'net_profit_base' => '100000.00',
            'share_percent_snapshot' => '20.00',
            'payout_amount' => '20000.00',
            'status' => 'draft',
        ]);

        $this->actingAs($owner);
        $this->assertTrue(InvestorResource::canAccess());
        $this->assertTrue(ProfitSharingResource::canAccess());
        $this->assertTrue(CapitalMovementResource::canAccess());

        Filament::setCurrentPanel('owner');
        $this->assertSame([$investor->id], InvestorResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$investor->id], ProfitSharingResource::getEloquentQuery()->pluck('investor_id')->all());

        $this->actingAs($staff);
        $this->assertFalse(InvestorResource::canAccess());
        $this->assertFalse(ProfitSharingResource::canAccess());
        $this->assertFalse(CapitalMovementResource::canAccess());
    }

    public function test_owner_capital_in_and_prive_out_create_balanced_company_journals(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $cash = $tenant->id
            ? \App\Models\ChartOfAccount::query()->where('tenant_id', $tenant->id)->where('code', '1000')->firstOrFail()
            : null;

        $this->actingAs($owner);

        $capital = app(RecordCapitalMovement::class)->handle(
            tenantId: $tenant->id,
            type: CapitalMovement::TYPE_MODAL_IN,
            accountId: $cash->id,
            amount: '5000000.00',
            transactedAt: now(),
            notes: 'Setoran awal',
        );

        $prive = app(RecordCapitalMovement::class)->handle(
            tenantId: $tenant->id,
            type: CapitalMovement::TYPE_PRIVE_OUT,
            accountId: $cash->id,
            amount: '750000.00',
            transactedAt: now(),
            notes: 'Pengambilan pemilik',
        );

        $capitalJournal = Journal::query()->where('tenant_id', $tenant->id)
            ->where('reference_type', 'capital_movement')->where('reference_id', $capital->id)->with('entries.account')->firstOrFail();
        $priveJournal = Journal::query()->where('tenant_id', $tenant->id)
            ->where('reference_type', 'capital_movement')->where('reference_id', $prive->id)->with('entries.account')->firstOrFail();

        $this->assertSame('modal_in', $capital->type);
        $this->assertSame('5000000.00', $capitalJournal->entries->firstWhere('account.code', '1000')->debit);
        $this->assertSame('3000', $capitalJournal->entries->firstWhere('account.code', '3000')->account->code);
        $this->assertSame('prive_out', $prive->type);
        $this->assertSame('750000.00', $priveJournal->entries->firstWhere('account.code', '3100')->debit);
        $this->assertSame('750000.00', $priveJournal->entries->firstWhere('account.code', '1000')->credit);
    }

    public function test_capital_movement_action_rejects_cross_tenant_and_stale_owner(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $foreignCash = \App\Models\ChartOfAccount::query()->where('tenant_id', $foreignTenant->id)->where('code', '1000')->firstOrFail();

        $this->actingAs($owner);

        try {
            app(RecordCapitalMovement::class)->handle($tenant->id, 'modal_in', $foreignCash->id, '100.00', now());
            $this->fail('Expected cross-tenant account rejection.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('Rekening bank tidak aktif', $exception->getMessage());
        }

        User::query()->whereKey($owner->id)->update(['is_active' => false]);

        try {
            app(RecordCapitalMovement::class)->handle($tenant->id, 'modal_in', 1, '100.00', now());
            $this->fail('Expected stale owner rejection.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('Hanya owner aktif', $exception->getMessage());
        }

        $this->assertDatabaseCount('capital_movements', 0);
        $this->assertDatabaseMissing('journals', ['reference_type' => 'capital_movement']);
    }

    public function test_prive_cannot_exceed_the_current_cash_balance_and_writes_nothing(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $cash = \App\Models\ChartOfAccount::query()
            ->where('tenant_id', $tenant->id)
            ->where('code', '1000')
            ->firstOrFail();

        $this->actingAs($owner);

        app(RecordCapitalMovement::class)->handle(
            tenantId: $tenant->id,
            type: CapitalMovement::TYPE_MODAL_IN,
            accountId: $cash->id,
            amount: '300000.00',
            transactedAt: now(),
            notes: 'Saldo kas awal untuk pengujian',
        );

        try {
            app(RecordCapitalMovement::class)->handle(
                tenantId: $tenant->id,
                type: CapitalMovement::TYPE_PRIVE_OUT,
                accountId: $cash->id,
                amount: '500000.00',
                transactedAt: now(),
                notes: 'Prive melebihi saldo',
            );

            $this->fail('Prive must not exceed the available cash balance.');
        } catch (\DomainException $exception) {
            $this->assertSame(
                'Saldo Kas/Bank tidak mencukupi untuk pengambilan prive. Saldo tersedia: Rp 300.000,00.',
                $exception->getMessage(),
            );
        }

        $this->assertDatabaseCount('capital_movements', 1);
        $this->assertDatabaseCount('journals', 1);
        $this->assertDatabaseCount('journal_entries', 2);
        $this->assertDatabaseHas('journal_entries', [
            'tenant_id' => $tenant->id,
            'coa_id' => $cash->id,
            'debit' => '300000.00',
            'credit' => '0.00',
        ]);
    }

    public function test_registered_bank_account_can_use_an_asset_coa_outside_the_bank_group(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $bankCoa = ChartOfAccount::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'branch_id' => null,
            'parent_id' => null,
            'code' => '1999',
            'name' => 'Bank Operasional',
            'account_type' => 'asset',
            'is_group' => false,
            'is_system' => false,
            'is_active' => true,
        ]);

        BankAccount::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id,
            'coa_id' => $bankCoa->id,
            'bank_name' => 'Bank Test',
            'account_number' => '1234567890',
            'holder_name' => 'Laundry Test',
            'is_active' => true,
        ]);

        $this->actingAs($owner);

        $movement = app(RecordCapitalMovement::class)->handle(
            tenantId: $tenant->id,
            type: CapitalMovement::TYPE_MODAL_IN,
            accountId: $bankCoa->id,
            amount: '250000.00',
            transactedAt: now(),
            notes: 'Setoran ke rekening bank terdaftar',
        );

        $this->assertSame($bankCoa->id, $movement->coa_id);
        $this->assertDatabaseHas('journal_entries', [
            'tenant_id' => $tenant->id,
            'coa_id' => $bankCoa->id,
            'debit' => '250000.00',
            'credit' => '0.00',
        ]);
    }

    public function test_owner_can_load_the_filament_v5_capital_movement_create_page(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);
        $this->actingAs($owner);

        Livewire::test(CreateCapitalMovement::class)
            ->assertOk()
            ->assertFormFieldExists('type')
            ->assertFormFieldExists('coa_id')
            ->assertFormFieldExists('amount');
    }

}
