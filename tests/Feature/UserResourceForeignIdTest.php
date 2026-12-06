<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserResourceForeignIdTest extends TestCase
{
    use RefreshDatabase;

    public function test_foreign_tenant_staff_is_hidden_and_cannot_be_opened_through_edit_route(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create(['code' => 'LOCAL']);

        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $localStaff = User::factory()->for($tenant)->withRole('cashier')->create([
            'name' => 'Local Cashier',
        ]);
        $foreignStaff = User::factory()->for($foreignTenant)->withRole('cashier')->create([
            'name' => 'Foreign Cashier',
        ]);

        $this->actingAs($owner)
            ->get('/owner/'.$tenant->slug.'/users')
            ->assertOk()
            ->assertSee($localStaff->name)
            ->assertDontSee($foreignStaff->name);

        $this->actingAs($owner)
            ->get('/owner/'.$tenant->slug.'/users/'.$foreignStaff->getKey().'/edit')
            ->assertNotFound();
    }
}
