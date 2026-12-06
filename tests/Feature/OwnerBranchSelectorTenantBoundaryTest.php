<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerBranchSelectorTenantBoundaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_branch_selectors_only_expose_active_branches_from_their_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $localBranch = Branch::factory()->for($tenant)->create([
            'name' => 'Outlet Lokal',
            'code' => 'LOCAL',
            'is_active' => true,
            'is_workshop' => false,
        ]);
        $foreignBranch = Branch::factory()->for($foreignTenant)->create([
            'name' => 'Outlet Rahasia Tenant Lain',
            'code' => 'FOREIGN',
            'is_active' => true,
            'is_workshop' => false,
        ]);
        $inactiveBranch = Branch::factory()->for($tenant)->create([
            'name' => 'Outlet Nonaktif',
            'code' => 'INACTIVE',
            'is_active' => false,
            'is_workshop' => false,
        ]);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $routes = [
            'investors',
            'edc-machines',
            'expenses',
            'cash-settlements',
            'stock-opnames',
            'stock-transfers',
            'bank-transfers',
            'loyalty-point-rules',
        ];

        foreach ($routes as $resource) {
            $this->actingAs($owner)
                ->get('/owner/'.$tenant->slug.'/'.$resource.'/create')
                ->assertOk()
                ->assertSee('Outlet Lokal')
                ->assertDontSee('Outlet Rahasia Tenant Lain')
                ->assertDontSee('Outlet Nonaktif');
        }
    }
}
