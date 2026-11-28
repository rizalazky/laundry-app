<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOrder;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerMembership;
use App\Models\MemberTier;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MembershipLoyaltyTenantIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_membership_activation_actor_must_belong_to_the_membership_tenant(): void
    {
        [$tenant, $customer, $tier] = $this->membershipContext();
        $foreignTenant = Tenant::factory()->create();
        $foreignActor = User::factory()->for($foreignTenant)->withRole('tenant_owner')->create();

        $this->expectException(QueryException::class);

        CustomerMembership::query()->create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'member_tier_id' => $tier->id,
            'started_at' => now(),
            'expired_at' => now()->addDays(30),
            'status' => CustomerMembership::STATUS_ACTIVE,
            'activated_by' => $foreignActor->id,
        ]);
    }

    public function test_membership_activation_branch_must_belong_to_the_membership_tenant(): void
    {
        [$tenant, $customer, $tier] = $this->membershipContext();
        $foreignTenant = Tenant::factory()->create();
        $foreignBranch = Branch::factory()->for($foreignTenant)->create();

        $this->expectException(QueryException::class);

        CustomerMembership::query()->create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'member_tier_id' => $tier->id,
            'started_at' => now(),
            'expired_at' => now()->addDays(30),
            'status' => CustomerMembership::STATUS_ACTIVE,
            'activated_at_branch_id' => $foreignBranch->id,
        ]);
    }

    public function test_replacement_membership_must_belong_to_the_same_tenant(): void
    {
        [$tenant, $customer, $tier] = $this->membershipContext();
        $foreignTenant = Tenant::factory()->create();
        $foreignCustomer = Customer::factory()->for($foreignTenant)->create();
        $foreignTier = MemberTier::query()->create([
            'tenant_id' => $foreignTenant->id,
            'name' => 'Foreign tier',
            'price' => 0,
            'duration_days' => 30,
        ]);
        $foreignMembership = CustomerMembership::query()->create([
            'tenant_id' => $foreignTenant->id,
            'customer_id' => $foreignCustomer->id,
            'member_tier_id' => $foreignTier->id,
            'started_at' => now(),
            'expired_at' => now()->addDays(30),
            'status' => CustomerMembership::STATUS_ACTIVE,
        ]);

        $this->expectException(QueryException::class);

        CustomerMembership::query()->create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'member_tier_id' => $tier->id,
            'started_at' => now(),
            'expired_at' => now()->addDays(30),
            'status' => CustomerMembership::STATUS_REPLACED,
            'replaced_by_membership_id' => $foreignMembership->id,
        ]);
    }

    public function test_order_membership_snapshot_must_belong_to_the_order_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();

        $foreignTenant = Tenant::factory()->create();
        $foreignCustomer = Customer::factory()->for($foreignTenant)->create();
        $foreignTier = MemberTier::query()->create([
            'tenant_id' => $foreignTenant->id,
            'name' => 'Foreign Gold',
            'price' => 0,
            'duration_days' => 30,
        ]);
        $foreignMembership = CustomerMembership::query()->create([
            'tenant_id' => $foreignTenant->id,
            'customer_id' => $foreignCustomer->id,
            'member_tier_id' => $foreignTier->id,
            'started_at' => now(),
            'expired_at' => now()->addDays(30),
            'status' => CustomerMembership::STATUS_ACTIVE,
        ]);

        $this->expectException(QueryException::class);

        $this->insertOrder($tenant, $branch, $customer, $foreignMembership->id);
    }

    public function test_order_member_tier_snapshot_must_belong_to_the_order_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();

        $foreignTenant = Tenant::factory()->create();
        $foreignTier = MemberTier::query()->create([
            'tenant_id' => $foreignTenant->id,
            'name' => 'Foreign Gold',
            'price' => 0,
            'duration_days' => 30,
        ]);

        $this->expectException(QueryException::class);

        $this->insertOrder($tenant, $branch, $customer, null, $foreignTier->id);
    }

    public function test_point_log_rule_must_belong_to_the_point_log_tenant(): void
    {
        [$tenant, $customer] = $this->membershipContext();
        $foreignTenant = Tenant::factory()->create();
        $foreignBranch = Branch::factory()->for($foreignTenant)->create();
        $foreignRule = DB::table('loyalty_point_rules')->insertGetId([
            'tenant_id' => $foreignTenant->id,
            'branch_id' => $foreignBranch->id,
            'name' => 'Foreign rule',
            'target_type' => 'all_customers',
            'amount_step' => 10000,
            'points_per_step' => 1,
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('point_logs')->insert([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'transaction_id' => null,
            'loyalty_point_rule_id' => $foreignRule,
            'type' => 'manual',
            'points' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_stock_movement_creator_must_belong_to_the_movement_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $itemId = DB::table('inventory_items')->insertGetId([
            'tenant_id' => $tenant->id,
            'sku' => 'ITEM-LOCAL',
            'name' => 'Local item',
            'unit' => 'pcs',
            'item_category' => 'raw_material',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $foreignTenant = Tenant::factory()->create();
        $foreignActor = User::factory()->for($foreignTenant)->withRole('tenant_owner')->create();

        $this->expectException(QueryException::class);

        DB::table('stock_movements')->insert([
            'tenant_id' => $tenant->id,
            'inventory_item_id' => $itemId,
            'movement_type' => 'in',
            'quantity' => 1,
            'created_by' => $foreignActor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_stock_opname_creator_must_belong_to_the_opname_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $foreignActor = User::factory()->for($foreignTenant)->withRole('tenant_owner')->create();

        $this->expectException(QueryException::class);

        DB::table('stock_opnames')->insert([
            'tenant_id' => $tenant->id,
            'location_type' => 'branch',
            'location_id' => null,
            'opname_date' => now(),
            'status' => 'draft',
            'created_by' => $foreignActor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array{Tenant, Customer, MemberTier}
     */
    private function membershipContext(): array
    {
        $tenant = Tenant::factory()->create();
        $customer = Customer::factory()->for($tenant)->create();
        $tier = MemberTier::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Gold',
            'price' => 0,
            'duration_days' => 30,
        ]);

        return [$tenant, $customer, $tier];
    }

    private function insertOrder(Tenant $tenant, Branch $branch, Customer $customer, ?int $membershipId = null, ?int $tierId = null): int
    {
        return DB::table('orders')->insertGetId([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'invoice_no' => 'TEST-'.uniqid(),
            'order_source' => 'pos',
            'status' => 'received',
            'payment_status' => 'unpaid',
            'order_date' => now(),
            'subtotal' => 0,
            'discount' => 0,
            'manual_discount' => 0,
            'customer_membership_id' => $membershipId,
            'member_tier_id' => $tierId,
            'membership_discount_percent_snapshot' => 0,
            'membership_discount' => 0,
            'promo_discount' => 0,
            'total' => 0,
            'paid_amount' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

}
