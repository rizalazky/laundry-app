<?php

namespace Tests\\Feature;

use App\\Models\\Branch;
use App\\Models\\Investor;
use App\\Models\\Permission;
use App\\Models\\RolePermission;
use App\\Models\\Tenant;
use App\\Models\\User;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Tests\\TestCase;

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
            ->get('/app/'.$branch->code.'/investors')
            ->assertOk()
            ->assertSee($localInvestor->name)
            ->assertDontSee($foreignInvestor->name);

        $this->actingAs($owner)
            ->get('/app/'.$branch->code.'/investors/'.$foreignInvestor->getKey().'/edit')
            ->assertNotFound();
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
