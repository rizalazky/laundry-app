<?php

namespace Tests\Feature;

use App\Filament\App\Pages\Tenancy\EditBranchProfile;
use App\Filament\App\Pages\Tenancy\RegisterBranch;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppPanelLayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_panel_exposes_the_dashboard_shell_and_branch_switcher_configuration(): void
    {
        $panel = Filament::getPanel('app');

        $this->assertSame('Laundry App', $panel->getBrandName());
        $this->assertSame('17rem', $panel->getSidebarWidth());

        $this->assertSame([
            'Operasional',
            'Pelanggan & CRM',
            'Karyawan & SDM',
            'Inventori & Distribusi',
            'Keuangan & Laporan',
            'Pengaturan',
        ], array_values($panel->getNavigationGroups()));

        $this->assertSame(Branch::class, $panel->getTenantModel());
        $this->assertSame('code', $panel->getTenantSlugAttribute());
        $this->assertTrue($panel->hasTenantMenu());
        $this->assertTrue($panel->hasTenantSwitcher());
        $this->assertTrue($panel->isTenantMenuSearchable());
        $this->assertTrue($panel->hasTenantProfile());
        $this->assertTrue($panel->hasTenantRegistration());
        $this->assertSame(EditBranchProfile::class, $panel->getTenantProfilePage());
        $this->assertSame(RegisterBranch::class, $panel->getTenantRegistrationPage());
    }

    public function test_single_branch_cashier_sees_why_the_branch_menu_has_nothing_to_switch(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['code' => 'ONLY-01']);
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);

        $this->actingAs($cashier)
            ->get('/app/ONLY-01')
            ->assertOk()
            ->assertSee('Akses satu cabang saja.')
            ->assertSee('Anda hanya memiliki akses ke satu cabang.');
    }

    public function test_multi_branch_cashier_does_not_see_the_single_branch_notice(): void
    {
        $tenant = Tenant::factory()->create();
        $firstBranch = Branch::factory()->for($tenant)->create(['code' => 'MULTI-01']);
        $secondBranch = Branch::factory()->for($tenant)->create(['code' => 'MULTI-02']);
        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach([$firstBranch->getKey(), $secondBranch->getKey()]);

        $this->actingAs($cashier)
            ->get('/app/MULTI-01')
            ->assertOk()
            ->assertDontSee('Akses satu cabang saja.');
    }
}
