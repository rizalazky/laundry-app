<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOrder as CreateOrderAction;
use App\Actions\Orders\ResolveOrderPromotion;
use App\Filament\App\Pages\PointOfSale;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerMembership;
use App\Models\MemberTier;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Promo;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Voucher;
use Brick\Math\BigDecimal;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Automatic promo in POS (UAT-026) with the headroom cap and the
 * structured minimum order amount (UAT-077). Order editing was
 * removed in #445 and direct POS point redemption in #446/#447, so
 * there are no edit-rescale or point-discount cap legs anymore;
 * correcting an order means cancelling and recreating it.
 */
class AutoPromoCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private Customer $customer;

    private Service $service;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['max_branches' => 2]);
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'PUSAT']);
        $this->customer = Customer::factory()->for($this->tenant)->create();
        $this->service = Service::factory()->for($this->tenant)->create(['price' => 7000]);
        $this->owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
    }

    private function makePromo(array $attributes = []): Promo
    {
        return Promo::query()->create(array_merge([
            'tenant_id' => $this->tenant->id,
            'name' => 'Promo Otomatis',
            'category' => Promo::CATEGORY_GENERAL,
            'reward_type' => Promo::REWARD_PERCENT,
            'reward_value' => 10,
            'is_active' => true,
            'auto_apply' => true,
            'minimum_order_amount' => null,
        ], $attributes));
    }

    private function createOrder(?string $voucherCode = null, int $quantity = 10, ?User $user = null, int $discount = 0): Order
    {
        return app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $user ?? $this->owner,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => $quantity]],
            discount: $discount,
            voucherCode: $voucherCode,
        );
    }

    private function makeMembership(int $discountPercent): void
    {
        $tier = MemberTier::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Gold',
            'price' => 100000,
            'duration_days' => 30,
            'discount_percent' => $discountPercent,
            'is_active' => true,
        ]);

        CustomerMembership::query()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'member_tier_id' => $tier->id,
            'started_at' => now()->subDay(),
            'expired_at' => now()->addDays(29),
            'status' => CustomerMembership::STATUS_ACTIVE,
        ]);
    }

    public function test_auto_percent_promo_applies_without_voucher_and_snapshots_without_voucher(): void
    {
        $promo = $this->makePromo(['minimum_order_amount' => 50000]);

        $order = $this->createOrder();

        $this->assertSame('70000.00', $order->subtotal);
        $this->assertSame('7000.00', $order->promo_discount);
        $this->assertSame('7000.00', $order->discount);
        $this->assertSame('63000.00', $order->total);
        $this->assertSame($promo->id, $order->promo_id);
        $this->assertSame('Promo Otomatis', $order->promo_name_snapshot);
        $this->assertNull($order->voucher_id);
        $this->assertNull($order->voucher_code_snapshot);
    }

    public function test_auto_promo_respects_structured_minimum_order_amount(): void
    {
        $promo = $this->makePromo(['minimum_order_amount' => 50000]);

        $preview = app(ResolveOrderPromotion::class)->resolveAuto($this->tenant->id, BigDecimal::of(70000));
        $this->assertNotNull($preview);
        $this->assertSame($promo->id, $preview['promo']->id);
        $this->assertSame('7000.00', (string) $preview['discount']);

        $order = $this->createOrder();
        $this->assertSame($promo->id, $order->promo_id);
        $this->assertSame('7000.00', $order->promo_discount);
        $this->assertSame('63000.00', $order->total);

        $belowMinimum = $this->createOrder(quantity: 5);
        $this->assertSame('0.00', $belowMinimum->promo_discount);
        $this->assertNull($belowMinimum->promo_id);
        $this->assertSame('35000.00', $belowMinimum->total);
    }

    public function test_voucher_promo_respects_structured_minimum_order_amount(): void
    {
        $promo = $this->makePromo([
            'auto_apply' => false,
            'minimum_order_amount' => 50000,
        ]);
        Voucher::query()->create([
            'tenant_id' => $this->tenant->id,
            'promo_id' => $promo->id,
            'code' => 'SPASI10',
            'voucher_type' => Voucher::TYPE_GENERAL,
            'quota' => 5,
            'used_count' => 0,
            'is_active' => true,
        ]);

        $order = $this->createOrder('SPASI10');

        $this->assertSame($promo->id, $order->promo_id);
        $this->assertSame('7000.00', $order->promo_discount);
        $this->assertSame('63000.00', $order->total);
    }

    public function test_voucher_promo_with_negative_minimum_order_throws_domain_exception(): void
    {
        $promo = $this->makePromo([
            'auto_apply' => false,
            'minimum_order_amount' => -1000,
        ]);
        Voucher::query()->create([
            'tenant_id' => $this->tenant->id,
            'promo_id' => $promo->id,
            'code' => 'RUSAK10',
            'voucher_type' => Voucher::TYPE_GENERAL,
            'quota' => 5,
            'used_count' => 0,
            'is_active' => true,
        ]);

        try {
            $this->createOrder('RUSAK10');
            $this->fail('Invalid voucher promo minimum must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame('Minimum transaksi promo tidak valid.', $exception->getMessage());
        }
    }

    public function test_promo_without_auto_apply_does_not_apply_without_voucher(): void
    {
        $promo = $this->makePromo(['auto_apply' => false]);

        $order = $this->createOrder();

        $this->assertFalse($promo->fresh()->auto_apply);
        $this->assertSame('0.00', $order->promo_discount);
        $this->assertSame('70000.00', $order->total);
        $this->assertNull($order->promo_id);
    }

    public function test_ineligible_auto_promos_are_skipped_without_blocking_checkout(): void
    {
        $cases = [
            'inactive' => ['is_active' => false],
            'expired' => ['end_at' => now()->subDay()],
            'not yet started' => ['start_at' => now()->addDay()],
            'minimum not met' => ['minimum_order_amount' => 100000],
            'negative minimum' => ['minimum_order_amount' => -1000],
            'percent above 100' => ['reward_value' => 150],
            'zero fixed reward' => ['reward_type' => Promo::REWARD_FIXED, 'reward_value' => 0],
            'unknown reward type' => ['reward_type' => 'free_item'],
        ];

        foreach ($cases as $label => $attributes) {
            $this->makePromo($attributes);

            $order = $this->createOrder();

            $this->assertSame('0.00', $order->promo_discount, "Auto promo case [{$label}] must be skipped.");
            $this->assertNull($order->promo_id, "Auto promo case [{$label}] must not snapshot a promo.");
            $this->assertSame('70000.00', $order->total, "Auto promo case [{$label}] must not block checkout.");

            Promo::query()->delete();
        }
    }

    public function test_best_eligible_auto_promo_wins(): void
    {
        $this->makePromo(['name' => 'Persen Sepuluh']);
        $fixed = $this->makePromo([
            'name' => 'Potongan Sepuluh Ribu',
            'reward_type' => Promo::REWARD_FIXED,
            'reward_value' => 10000,
        ]);

        $order = $this->createOrder();

        $this->assertSame($fixed->id, $order->promo_id);
        $this->assertSame('10000.00', $order->promo_discount);
        $this->assertSame('60000.00', $order->total);
    }

    public function test_auto_promo_tie_prefers_lowest_id(): void
    {
        $first = $this->makePromo([
            'name' => 'Promo Pertama',
            'reward_type' => Promo::REWARD_FIXED,
            'reward_value' => 5000,
        ]);
        $this->makePromo([
            'name' => 'Promo Kedua',
            'reward_type' => Promo::REWARD_FIXED,
            'reward_value' => 5000,
        ]);

        $order = $this->createOrder();

        $this->assertSame($first->id, $order->promo_id);
        $this->assertSame('5000.00', $order->promo_discount);
    }

    public function test_voucher_code_takes_precedence_over_auto_promo_without_double_discount(): void
    {
        $this->makePromo(['name' => 'Otomatis Dua Puluh', 'reward_value' => 20]);
        $voucherPromo = $this->makePromo([
            'name' => 'Promo Voucher',
            'auto_apply' => false,
        ]);
        $voucher = Voucher::query()->create([
            'tenant_id' => $this->tenant->id,
            'promo_id' => $voucherPromo->id,
            'code' => 'HEMAT10',
            'voucher_type' => Voucher::TYPE_GENERAL,
            'quota' => 5,
            'used_count' => 0,
            'is_active' => true,
        ]);

        $order = $this->createOrder('HEMAT10');

        $this->assertSame($voucherPromo->id, $order->promo_id);
        $this->assertSame($voucher->id, $order->voucher_id);
        $this->assertSame('7000.00', $order->promo_discount);
        $this->assertSame('63000.00', $order->total);
        $this->assertSame(1, $voucher->fresh()->used_count);
    }

    public function test_fixed_auto_promo_discount_is_capped_at_subtotal(): void
    {
        $this->makePromo([
            'reward_type' => Promo::REWARD_FIXED,
            'reward_value' => 999999,
        ]);

        $order = $this->createOrder();

        $this->assertSame('70000.00', $order->promo_discount);
        $this->assertSame('0.00', $order->total);
    }

    public function test_auto_promo_from_another_tenant_never_applies(): void
    {
        $otherTenant = Tenant::factory()->create();
        Promo::query()->create([
            'tenant_id' => $otherTenant->id,
            'name' => 'Promo Tenant Lain',
            'category' => Promo::CATEGORY_GENERAL,
            'reward_type' => Promo::REWARD_PERCENT,
            'reward_value' => 50,
            'is_active' => true,
            'auto_apply' => true,
            'rules' => [],
        ]);

        $order = $this->createOrder();

        $this->assertSame('0.00', $order->promo_discount);
        $this->assertNull($order->promo_id);
        $this->assertSame('70000.00', $order->total);
    }

    public function test_pos_preview_includes_auto_promo_and_drops_it_when_voucher_entered(): void
    {
        $this->makePromo(['name' => 'Promo Otomatis POS']);
        $voucherPromo = $this->makePromo([
            'name' => 'Promo Voucher POS',
            'reward_value' => 20,
            'auto_apply' => false,
        ]);
        Voucher::query()->create([
            'tenant_id' => $this->tenant->id,
            'promo_id' => $voucherPromo->id,
            'code' => 'HEMAT20',
            'voucher_type' => Voucher::TYPE_GENERAL,
            'quota' => 5,
            'used_count' => 0,
            'is_active' => true,
        ]);

        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($this->branch);
        foreach (['orders.view', 'orders.create', 'orders.payment'] as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                ['name' => $slug, 'group' => 'Pesanan'],
            );
            RolePermission::query()->firstOrCreate([
                'tenant_id' => $this->tenant->id,
                'role' => 'cashier',
                'permission_id' => $permission->id,
            ]);
        }
        $this->actingAs($cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);

        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('continueToSummary')
            ->assertSee('Promo otomatis diterapkan')
            ->assertSee('Promo Otomatis POS')
            ->assertSee('Rp 700')
            ->set('voucherCode', 'HEMAT20')
            ->assertDontSee('Promo otomatis diterapkan')
            ->assertSee('Voucher diterapkan')
            ->assertSee('Promo Voucher POS')
            ->assertSee('Rp 1.400');
    }

    public function test_auto_promo_is_capped_to_headroom_after_membership_discount(): void
    {
        // Serasi's decision (2027-01-02): the membership benefit is kept in
        // full and the automatic promo only fills the remaining headroom,
        // so checkout is never rejected for discount overflow.
        $this->makeMembership(60);
        $promo = $this->makePromo(['reward_value' => 50]);

        $order = $this->createOrder();

        $this->assertSame('70000.00', $order->subtotal);
        $this->assertSame('42000.00', $order->membership_discount);
        $this->assertSame('28000.00', $order->promo_discount);
        $this->assertSame($promo->id, $order->promo_id);
        $this->assertSame('70000.00', $order->discount);
        $this->assertSame('0.00', $order->total);
    }

    public function test_auto_promo_is_capped_to_headroom_after_manual_and_membership_discounts(): void
    {
        $this->makeMembership(10);
        $this->makePromo();

        $order = $this->createOrder(discount: 60000);

        $this->assertSame('60000.00', $order->manual_discount);
        $this->assertSame('7000.00', $order->membership_discount);
        $this->assertSame('3000.00', $order->promo_discount);
        $this->assertSame('70000.00', $order->discount);
        $this->assertSame('0.00', $order->total);
    }

    public function test_auto_promo_with_no_headroom_left_does_not_block_checkout(): void
    {
        $this->makeMembership(100);
        $this->makePromo(['reward_value' => 50]);

        $order = $this->createOrder();

        $this->assertSame('70000.00', $order->membership_discount);
        $this->assertSame('0.00', $order->promo_discount);
        $this->assertNull($order->promo_id);
        $this->assertSame('70000.00', $order->discount);
        $this->assertSame('0.00', $order->total);
    }

    public function test_voucher_discount_overflow_is_still_rejected(): void
    {
        // Only the automatic promo is capped; a voucher the cashier entered
        // explicitly can still be removed, so overflow stays an error.
        $this->makeMembership(60);
        $voucherPromo = $this->makePromo([
            'auto_apply' => false,
            'reward_value' => 50,
        ]);
        Voucher::query()->create([
            'tenant_id' => $this->tenant->id,
            'promo_id' => $voucherPromo->id,
            'code' => 'HEMAT50',
            'voucher_type' => Voucher::TYPE_GENERAL,
            'quota' => 5,
            'used_count' => 0,
            'is_active' => true,
        ]);

        try {
            $this->createOrder('HEMAT50');
            $this->fail('Voucher discount overflow must still be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame('Total diskon tidak boleh melebihi subtotal.', $exception->getMessage());
        }
    }

    public function test_pos_preview_caps_auto_promo_to_headroom_after_membership(): void
    {
        $this->makeMembership(60);
        $this->makePromo(['name' => 'Promo Otomatis POS', 'reward_value' => 50]);

        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($this->branch);
        foreach (['orders.view', 'orders.create', 'orders.payment'] as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                ['name' => $slug, 'group' => 'Pesanan'],
            );
            RolePermission::query()->firstOrCreate([
                'tenant_id' => $this->tenant->id,
                'role' => 'cashier',
                'permission_id' => $permission->id,
            ]);
        }
        $this->actingAs($cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);

        // Subtotal Rp7.000: membership 60% = Rp4.200 kept in full, auto
        // promo 50% = Rp3.500 capped to the Rp2.800 headroom.
        Livewire::test(PointOfSale::class)
            ->call('selectCustomer', $this->customer->id)
            ->call('addToCart', $this->service->id)
            ->call('continueToSummary')
            ->assertSee('Promo otomatis diterapkan')
            ->assertSee('Rp 2.800')
            ->assertDontSee('Rp 3.500');
    }
}
