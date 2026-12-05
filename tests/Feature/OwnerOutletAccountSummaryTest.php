<?php

namespace Tests\Feature;

use App\Actions\Accounting\CreateJournal;
use App\Filament\Owner\Widgets\OutletAccountSummary;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OwnerOutletAccountSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_sees_account_balances_grouped_by_own_outlets(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $outlet = Branch::factory()->for($tenant)->create(['name' => 'Outlet Pusat']);
        $otherOutlet = Branch::factory()->for($tenant)->create(['name' => 'Outlet Timur']);
        $foreignOutlet = Branch::factory()->for($foreignTenant)->create(['name' => 'Outlet Tenant Lain']);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->postJournal($tenant->id, $outlet->id, 'Jurnal Outlet Pusat', '150000');
        $this->postJournal($tenant->id, $otherOutlet->id, 'Jurnal Outlet Timur', '275000');
        $this->postJournal($foreignTenant->id, $foreignOutlet->id, 'Jurnal Tenant Lain', '999000');

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');

        Livewire::test(OutletAccountSummary::class)
            ->assertSee('Ringkasan Akun per Outlet')
            ->assertSee('Outlet Pusat')
            ->assertSee('Outlet Timur')
            ->assertDontSee('Outlet Tenant Lain')
            ->assertSee('150.000,00')
            ->assertSee('275.000,00')
            ->assertDontSee('999.000,00');
    }

    public function test_account_summary_widget_is_only_available_to_active_tenant_owners(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $staff = User::factory()->for($tenant)->withRole('branch_manager')->create();

        $this->actingAs($owner);
        $this->assertTrue(OutletAccountSummary::canView());

        $this->actingAs($staff);
        $this->assertFalse(OutletAccountSummary::canView());
    }

    private function postJournal(int $tenantId, int $branchId, string $description, string $amount): void
    {
        app(CreateJournal::class)->handle(
            tenantId: $tenantId,
            branchId: $branchId,
            journalDate: CarbonImmutable::parse('2026-12-01 09:00:00'),
            referenceType: null,
            referenceId: null,
            description: $description,
            entries: [
                ['account_code' => '1000', 'debit' => $amount, 'credit' => '0'],
                ['account_code' => '3000', 'debit' => '0', 'credit' => $amount],
            ],
        );
    }
}
