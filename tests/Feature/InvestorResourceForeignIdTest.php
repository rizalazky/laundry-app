<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Investor;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use App\Filament\Owner\Resources\Investors\Pages\CreateInvestor;
use App\Filament\Owner\Resources\Investors\Pages\EditInvestor;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvestorResourceForeignIdTest extends TestCase
{
    use RefreshDatabase;

    public function test_foreign_tenant_investor_is_hidden_and_cannot_be_opened_through_edit_route(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['code' => 'LOCAL']);
        $foreignBranch = Branch::factory()->for($foreignTenant)->create();

        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $localInvestor = $this->createInvestor($tenant, $branch, 'Local Investor');
        $foreignInvestor = $this->createInvestor($foreignTenant, $foreignBranch, 'Foreign Investor');

        $this->grantPermission($tenant, 'investors.view');
        $this->grantPermission($tenant, 'investors.manage');

        $this->actingAs($owner)
            ->get('/owner/'.$tenant->slug.'/investors')
            ->assertOk()
            ->assertSee($localInvestor->name)
            ->assertDontSee($foreignInvestor->name);

        $this->actingAs($owner)
            ->get('/owner/'.$tenant->slug.'/investors/'.$foreignInvestor->getKey().'/edit')
            ->assertNotFound();
    }

    public function test_owner_cannot_assign_an_investor_to_a_foreign_or_inactive_branch(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $localBranch = Branch::factory()->for($tenant)->create(['is_active' => true]);
        $inactiveBranch = Branch::factory()->for($tenant)->create(['is_active' => false]);
        $foreignBranch = Branch::factory()->for($foreignTenant)->create(['is_active' => true]);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($tenant);

        $form = [
            'name' => 'Investor Test',
            'capital_amount' => '1000000.00',
            'share_percent' => '20.00',
            'is_active' => true,
        ];

        Livewire::test(CreateInvestor::class)
            ->fillForm([...$form, 'branch_id' => $foreignBranch->id])
            ->call('create')
            ->assertHasFormErrors(['branch_id']);

        Livewire::test(CreateInvestor::class)
            ->fillForm([...$form, 'branch_id' => $inactiveBranch->id])
            ->call('create')
            ->assertHasFormErrors(['branch_id']);

        $investor = $this->createInvestor($tenant, $localBranch, 'Existing Investor');

        Livewire::test(EditInvestor::class, ['record' => $investor->getRouteKey()])
            ->fillForm([...$form, 'branch_id' => $foreignBranch->id])
            ->call('save')
            ->assertHasFormErrors(['branch_id']);

        $this->assertDatabaseMissing('investors', [
            'tenant_id' => $tenant->id,
            'name' => 'Investor Test',
        ]);
    }

    private function createInvestor(Tenant $tenant, Branch $branch, string $name): Investor
    {
        return Investor::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'name' => $name,
            'capital_amount' => '1000000.00',
            'share_percent' => '20.00',
            'is_active' => true,
        ]);
    }

    private function grantPermission(Tenant $tenant, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'Security'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $tenant->id,
            'role' => 'tenant_owner',
            'permission_id' => $permission->id,
        ]);
    }
}
