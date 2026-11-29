<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BranchUserTenantIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_branch_relationship_writes_the_users_tenant_to_the_pivot(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $user = User::factory()->for($tenant)->withRole('cashier')->create();

        $user->branches()->attach($branch);

        $this->assertDatabaseHas('branch_user', [
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
        ]);

        $this->assertTrue($user->fresh()->branches()->whereKey($branch->id)->exists());
    }

    public function test_branch_user_relationship_also_populates_the_tenant_pivot(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $user = User::factory()->for($tenant)->withRole('cashier')->create();

        $branch->users()->attach($user);

        $this->assertDatabaseHas('branch_user', [
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
        ]);
    }

    public function test_user_cannot_be_assigned_to_a_branch_from_another_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $user = User::factory()->for($tenant)->withRole('cashier')->create();
        $foreignBranch = Branch::factory()->for($foreignTenant)->create();

        $this->expectException(QueryException::class);

        $user->branches()->attach($foreignBranch);
    }

    public function test_database_rejects_a_forged_cross_tenant_branch_user_pivot(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $user = User::factory()->for($tenant)->withRole('cashier')->create();
        $foreignBranch = Branch::factory()->for($foreignTenant)->create();

        $this->expectException(QueryException::class);

        DB::table('branch_user')->insert([
            'branch_id' => $foreignBranch->id,
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
        ]);
    }
}
