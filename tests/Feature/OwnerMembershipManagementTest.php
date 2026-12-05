<?php

namespace Tests\Feature;

use App\Filament\Owner\Resources\CustomerMemberships\CustomerMembershipResource;
use App\Filament\Owner\Resources\MemberTiers\MemberTierResource;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerMembership;
use App\Models\MemberTier;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerMembershipManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_membership_resources_are_available_only_to_active_tenant_owners(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $inactiveOwner = User::factory()->for($tenant)->withRole('tenant_owner')->create([
            'is_active' => false,
        ]);

        $this->actingAs($owner);

        $this->assertTrue(MemberTierResource::canAccess());
        $this->assertTrue(CustomerMembershipResource::canAccess());

        $this->actingAs($manager);

        $this->assertFalse(MemberTierResource::canAccess());
        $this->assertFalse(CustomerMembershipResource::canAccess());

        $this->actingAs($inactiveOwner);

        $this->assertFalse(MemberTierResource::canAccess());
        $this->assertFalse(CustomerMembershipResource::canAccess());
    }

    public function test_owner_member_tiers_and_membership_history_are_scoped_to_company(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $localTier = MemberTier::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Gold',
            'price' => 100000,
            'duration_days' => 30,
            'discount_percent' => 10,
            'is_active' => true,
        ]);

        $foreignTier = MemberTier::query()->create([
            'tenant_id' => $foreignTenant->id,
            'name' => 'Foreign Gold',
            'price' => 200000,
            'duration_days' => 30,
            'discount_percent' => 15,
            'is_active' => true,
        ]);

        $localCustomer = Customer::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Local Customer',
            'phone' => '081234567890',
        ]);

        $foreignCustomer = Customer::query()->create([
            'tenant_id' => $foreignTenant->id,
            'name' => 'Foreign Customer',
            'phone' => '081234567891',
        ]);

        $branch = Branch::factory()->for($tenant)->create();

        $localMembership = CustomerMembership::query()->create([
            'tenant_id' => $tenant->id,
            'customer_id' => $localCustomer->id,
            'member_tier_id' => $localTier->id,
            'started_at' => now()->subDay(),
            'expired_at' => now()->addDays(29),
            'status' => CustomerMembership::STATUS_ACTIVE,
        ]);

        $foreignMembership = CustomerMembership::query()->create([
            'tenant_id' => $foreignTenant->id,
            'customer_id' => $foreignCustomer->id,
            'member_tier_id' => $foreignTier->id,
            'started_at' => now()->subDay(),
            'expired_at' => now()->addDays(29),
            'status' => CustomerMembership::STATUS_ACTIVE,
        ]);

        Filament::setCurrentPanel('owner');
        $this->actingAs($owner);

        $tierIds = MemberTierResource::getEloquentQuery()->pluck('id')->all();
        $membershipIds = CustomerMembershipResource::getEloquentQuery()->pluck('id')->all();

        $this->assertContains($localTier->id, $tierIds);
        $this->assertNotContains($foreignTier->id, $tierIds);
        $this->assertContains($localMembership->id, $membershipIds);
        $this->assertNotContains($foreignMembership->id, $membershipIds);
        $this->assertTrue($branch->tenant_id === $tenant->id);
    }

    public function test_owner_membership_history_is_read_only_and_resources_are_discovered(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $this->actingAs($owner);

        $this->assertFalse(CustomerMembershipResource::canCreate());

        $ownerPanel = Filament::getPanel('owner');

        $this->assertContains(MemberTierResource::class, $ownerPanel->getResources());
        $this->assertContains(CustomerMembershipResource::class, $ownerPanel->getResources());
    }
}
