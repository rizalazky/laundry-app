<?php

namespace Tests\Feature;

use App\Actions\Accounting\CreateJournal;
use App\Actions\Accounting\GetFinancialClearingBalance;
use App\Actions\Accounting\RecordFinancialSettlement;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\CashSettlement;
use App\Models\ChartOfAccount;
use App\Models\EdcMachine;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CashDrawerReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_cash_balance_is_calculated_per_branch_from_the_accounting_ledger(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['is_workshop' => false]);
        $otherBranch = Branch::factory()->for($tenant)->create(['is_workshop' => false]);
        $bank = $this->bankAccount($tenant);

        $this->postJournal($tenant, $branch, 'cash-opening-a', '100000.00');
        $this->postJournal($tenant, $otherBranch, 'cash-opening-b', '90000.00');

        $balance = app(GetFinancialClearingBalance::class)->handle(
            $tenant->id,
            $branch->id,
            CashSettlement::SOURCE_OUTLET_CASH,
        );

        $this->assertSame('100000.00', $balance);
    }

    public function test_cash_deposit_cannot_exceed_the_branch_cash_book_balance(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['is_workshop' => false]);
        $bank = $this->bankAccount($tenant);
        $this->postJournal($tenant, $branch, 'cash-opening', '100000.00');

        try {
            app(RecordFinancialSettlement::class)->handle(
                tenantId: $tenant->id,
                branchId: $branch->id,
                sourceType: CashSettlement::SOURCE_OUTLET_CASH,
                targetBankId: $bank->id,
                grossAmount: '100000.01',
                mdrAmount: '0.00',
                netAmount: '100000.01',
                settledAt: CarbonImmutable::now(),
                referenceNumber: 'CASH-OVERDRAW-001',
            );
            $this->fail('A cash deposit must not exceed the available cash book balance.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Nominal settlement melebihi saldo kas laci', $exception->getMessage());
        }

        $settlement = app(RecordFinancialSettlement::class)->handle(
            tenantId: $tenant->id,
            branchId: $branch->id,
            sourceType: CashSettlement::SOURCE_OUTLET_CASH,
            targetBankId: $bank->id,
            grossAmount: '75000.00',
            mdrAmount: '0.00',
            netAmount: '75000.00',
            settledAt: CarbonImmutable::now(),
            referenceNumber: 'CASH-VALID-001',
        );

        $this->assertSame('75000.00', $settlement->gross_amount);
        $this->assertSame(
            '25000.00',
            app(GetFinancialClearingBalance::class)->handle(
                $tenant->id,
                $branch->id,
                CashSettlement::SOURCE_OUTLET_CASH,
            ),
        );
    }

    public function test_edc_settlement_cannot_exceed_the_branch_edc_clearing_balance(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['is_workshop' => false]);
        $bank = $this->bankAccount($tenant);
        $machine = EdcMachine::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'bank_account_id' => $bank->id,
            'terminal_name' => 'EDC Outlet',
            'mdr_percent' => '1.50',
            'is_active' => true,
        ]);

        app(CreateJournal::class)->handle(
            tenantId: $tenant->id,
            branchId: $branch->id,
            journalDate: now(),
            referenceType: 'reconciliation_test',
            referenceId: 1,
            description: 'EDC payment pending settlement',
            entries: [
                ['account_code' => '1030', 'debit' => '100000.00', 'credit' => '0.00'],
                ['account_code' => '1100', 'debit' => '0.00', 'credit' => '100000.00'],
            ],
        );

        try {
            app(RecordFinancialSettlement::class)->handle(
                tenantId: $tenant->id,
                branchId: $branch->id,
                sourceType: CashSettlement::SOURCE_EDC,
                targetBankId: $bank->id,
                grossAmount: '100000.01',
                mdrAmount: '1500.00',
                netAmount: '98500.01',
                settledAt: CarbonImmutable::now(),
                edcMachineId: $machine->id,
                referenceNumber: 'EDC-OVER-SETTLE-001',
            );
            $this->fail('An EDC settlement must not exceed the outstanding clearing balance.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Nominal settlement melebihi saldo EDC belum diselesaikan', $exception->getMessage());
        }

        $settlement = app(RecordFinancialSettlement::class)->handle(
            tenantId: $tenant->id,
            branchId: $branch->id,
            sourceType: CashSettlement::SOURCE_EDC,
            targetBankId: $bank->id,
            grossAmount: '100000.00',
            mdrAmount: '1500.00',
            netAmount: '98500.00',
            settledAt: CarbonImmutable::now(),
            edcMachineId: $machine->id,
            referenceNumber: 'EDC-VALID-001',
        );

        $this->assertSame('98500.00', $settlement->net_amount);
        $this->assertSame(
            '0.00',
            app(GetFinancialClearingBalance::class)->handle(
                $tenant->id,
                $branch->id,
                CashSettlement::SOURCE_EDC,
            ),
        );
    }

    private function postJournal(Tenant $tenant, Branch $branch, string $description, string $amount): void
    {
        app(CreateJournal::class)->handle(
            tenantId: $tenant->id,
            branchId: $branch->id,
            journalDate: now(),
            referenceType: 'reconciliation_test',
            referenceId: crc32($description),
            description: $description,
            entries: [
                ['account_code' => $branch->cashAccount()->firstOrFail()->code, 'debit' => $amount, 'credit' => '0.00'],
                ['account_code' => '3000', 'debit' => '0.00', 'credit' => $amount],
            ],
        );
    }

    private function bankAccount(Tenant $tenant): BankAccount
    {
        $bankCoa = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', '1010')
            ->firstOrFail();

        return BankAccount::query()->create([
            'tenant_id' => $tenant->id,
            'coa_id' => $bankCoa->id,
            'bank_name' => 'Bank Test',
            'account_number' => 'RECON-'.$tenant->id,
            'holder_name' => 'Laundry Test',
            'is_active' => true,
        ]);
    }
}
