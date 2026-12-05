<?php

namespace Tests\Feature;

use App\Filament\Owner\Resources\LoyaltyPointRules\LoyaltyPointRuleResource;
use App\Filament\Owner\Resources\PointLogs\PointLogResource;
use App\Filament\Owner\Resources\PointRewards\PointRewardResource;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\LoyaltyPointRule;
use App\Models\PointLog;
use App\Models\PointReward;
use App\Models\Tenant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnerLoyaltyManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_loyalty_resources_are_available_only_to_active_tenant_owners(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $manager = User::factory()->for($tenant)->withRole('branch_manager')->create();
        $inactiveOwner = User::factory()->for($tenant)->withRole('tenant_owner')->create(['is_active' => false]);

        $this->actingAs($owner);

        $this->assertTrue(LoyaltyPointRuleResource::canAccess());
        $this->assertTrue(PointRewardResource::canAccess());
        $this->assertTrue(PointLogResource::canAccess());

        $this->actingAs($manager);

        $this->assertFalse(LoyaltyPointRuleResource::canAccess());
        $this->assertFalse(PointRewardResource::canAccess());
        $this->assertFalse(PointLogResource::canAccess());

        $this->actingAs($inactiveOwner);

        $this->assertFalse(LoyaltyPointRuleResource::canAccess());
        $this->assertFalse(PointRewardResource::canAccess());
        $this->assertFalse(PointLogResource::canAccess());
    }

    public function test_owner_loyalty_queries_are_limited_to_their_company(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $localBranch = Branch::factory()->for($tenant)->create();
        $foreignBranch = Branch::factory()->for($foreignTenant)->create();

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

        $localRule = LoyaltyPointRule::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $localBranch->id,
            'name' => 'Local Points',
            'target_type' => LoyaltyPointRule::TARGET_ALL_CUSTOMERS,
            'amount_step' => 10000,
            'points_per_step' => 1,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'is_active' => true,
        ]);
        $foreignRule = LoyaltyPointRule::query()->create([
            'tenant_id' => $foreignTenant->id,
            'branch_id' => $foreignBranch->id,
            'name' => 'Foreign Points',
            'target_type' => LoyaltyPointRule::TARGET_ALL_CUSTOMERS,
            'amount_step' => 10000,
            'points_per_step' => 1,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'is_active' => true,
        ]);

        $localReward = PointReward::query()->create([
            'tenant_id' => $tenant->id,
            'reward_name' => 'Local Reward',
            'points_required' => 100,
            'is_active' => true,
        ]);
        $foreignReward = PointReward::query()->create([
            'tenant_id' => $foreignTenant->id,
            'reward_name' => 'Foreign Reward',
            'points_required' => 100,
            'is_active' => true,
        ]);

        $localLog = PointLog::query()->create([
            'tenant_id' => $tenant->id,
            'customer_id' => $localCustomer->id,
            'type' => PointLog::TYPE_EARN,
            'points' => 10,
            'description' => 'Local points',
        ]);
        $foreignLog = PointLog::query()->create([
            'tenant_id' => $foreignTenant->id,
            'customer_id' => $foreignCustomer->id,
            'type' => PointLog::TYPE_EARN,
            'points' => 10,
            'description' => 'Foreign points',
        ]);

        Filament::setCurrentPanel('owner');
        $this->actingAs($owner);

        $this->assertSame([$localRule->id], LoyaltyPointRuleResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$localReward->id], PointRewardResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$localLog->id], PointLogResource::getEloquentQuery()->pluck('id')->all());

        $this->assertNotContains($foreignRule->id, LoyaltyPointRuleResource::getEloquentQuery()->pluck('id')->all());
        $this->assertNotContains($foreignReward->id, PointRewardResource::getEloquentQuery()->pluck('id')->all());
        $this->assertNotContains($foreignLog->id, PointLogResource::getEloquentQuery()->pluck('id')->all());
    }

    public function test_loyalty_resources_are_discovered_by_owner_panel(): void
    {
        $panel = Filament::getPanel('owner');

        $this->assertContains(LoyaltyPointRuleResource::class, $panel->getResources());
        $this->assertContains(PointRewardResource::class, $panel->getResources());
        $this->assertContains(PointLogResource::class, $panel->getResources());
    }
}
