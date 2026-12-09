<?php

namespace Tests\Feature;

use App\Actions\Accounting\CreateJournal;
use App\Actions\Accounting\EnsureBranchCashAccount;
use App\Filament\Owner\Widgets\OutletCashDrawerSummary;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OwnerOutletCashDrawerSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_sees_current_cash_drawer_balance_and_today_movements_per_active_outlet(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();

        $outlet = Branch::factory()->for($tenant)->create([
            'name' => 'Outlet Pusat',
            'is_workshop' => false,
        ]);
        $otherOutlet = Branch::factory()->for($tenant)->create([
            'name' => 'Outlet Timur',
            'is_workshop' => false,
        ]);
        $workshop = Branch::factory()->for($tenant)->create([
            'name' => 'Workshop Pusat',
            'is_workshop' => true,
        ]);
        $inactiveOutlet = Branch::factory()->for($tenant)->create([
            'name' => 'Outlet Nonaktif',
            'is_workshop' => false,
            'is_active' => false,
        ]);
        $foreignOutlet = Branch::factory()->for($foreignTenant)->create([
            'name' => 'Outlet Tenant Lain',
            'is_workshop' => false,
        ]);

        $yesterday = CarbonImmutable::now()->subDay();

        $this->postCashJournal($tenant->id, $outlet, 'Opening cash', '100000.00', '0.00', 1, $yesterday);
        $this->postCashJournal($tenant->id, $outlet, 'Cash received today', '50000.00', '0.00', 2);
        $this->postCashJournal($tenant->id, $outlet, 'Cash paid today', '0.00', '20000.00', 3);
        $this->postCashJournal($tenant->id, $otherOutlet, 'Other outlet opening cash', '75000.00', '0.00', 4, $yesterday);
        $this->postCashJournal($tenant->id, $workshop, 'Workshop cash', '300000.00', '0.00', 5);
        $this->postCashJournal($foreignTenant->id, $foreignOutlet, 'Foreign tenant cash', '900000.00', '0.00', 6);

        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');

        Livewire::test(OutletCashDrawerSummary::class)
            ->assertSee('Kas Laci Outlet')
            ->assertSee('Outlet Pusat')
            ->assertSee('Rp 130.000')
            ->assertSee('Masuk hari ini Rp 50.000')
            ->assertSee('Keluar hari ini Rp 20.000')
            ->assertSee('Outlet Timur')
            ->assertSee('Rp 75.000')
            ->assertDontSee('Workshop Pusat')
            ->assertDontSee('Outlet Nonaktif')
            ->assertDontSee('Outlet Tenant Lain')
            ->assertDontSee('Rp 900.000');
    }

    public function test_cash_drawer_widget_is_only_available_to_active_tenant_owners(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();

        $this->actingAs($owner);
        $this->assertTrue(OutletCashDrawerSummary::canView());

        $this->actingAs($cashier);
        $this->assertFalse(OutletCashDrawerSummary::canView());
    }

    private function postCashJournal(
        int $tenantId,
        Branch $branch,
        string $description,
        string $debit,
        string $credit,
        int $referenceId,
        ?CarbonImmutable $journalDate = null,
    ): void {
        $cashAccount = app(EnsureBranchCashAccount::class)->handle($branch);

        $entries = $debit !== '0.00'
            ? [
                ['account_code' => $cashAccount->code, 'debit' => $debit, 'credit' => '0.00'],
                ['account_code' => '3000', 'debit' => '0.00', 'credit' => $debit],
            ]
            : [
                ['account_code' => '5400', 'debit' => $credit, 'credit' => '0.00'],
                ['account_code' => $cashAccount->code, 'debit' => '0.00', 'credit' => $credit],
            ];

        app(CreateJournal::class)->handle(
            tenantId: $tenantId,
            branchId: $branch->id,
            journalDate: $journalDate ?? CarbonImmutable::now(),
            referenceType: 'dashboard_cash_drawer_test',
            referenceId: $referenceId,
            description: $description,
            entries: $entries,
        );
    }
}
