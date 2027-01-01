<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOrder as CreateOrderAction;
use App\Actions\Orders\ManageOrderAdjustment;
use App\Enums\PaymentMethod;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\OrderAdjustment;
use App\Models\PointLog;
use App\Models\PointReward;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Direct POS point redemption was replaced by the Tukar Poin menu
 * (Serasi decision 2027-01-02, see PointRedemptionMenuTest). Orders
 * created before that change still carry point snapshots, and their
 * refund must keep returning the redeemed points and reward stock.
 */
class PosPointsRedeemTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private User $cashier;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'MAIN']);
        $this->cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $this->cashier->branches()->attach($this->branch);
        $this->service = Service::factory()->for($this->tenant)->create(['price' => 20000]);
    }

    public function test_new_orders_no_longer_redeem_points_directly(): void
    {
        $customer = Customer::factory()->for($this->tenant)->create(['loyalty_points' => 100]);
        PointReward::query()->create([
            'tenant_id' => $this->tenant->id,
            'reward_name' => 'Voucher Diskon Rp5.000',
            'points_required' => 50,
            'discount_amount' => 5000,
            'stock' => null,
            'is_active' => true,
        ]);

        $order = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
        );

        $this->assertSame('20000.00', $order->total);
        $this->assertNull($order->point_reward_id);
        $this->assertSame(0, (int) $order->points_redeemed);
        $this->assertSame('0.00', $order->point_discount);
        $this->assertSame(100, (int) $customer->fresh()->loyalty_points);
        $this->assertDatabaseCount('point_logs', 0);
    }

    public function test_full_refund_returns_redeemed_points_and_reward_stock_for_legacy_order(): void
    {
        $owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        $customer = Customer::factory()->for($this->tenant)->create(['loyalty_points' => 0]);
        $reward = PointReward::query()->create([
            'tenant_id' => $this->tenant->id,
            'reward_name' => 'Diskon Poin Rp5.000',
            'points_required' => 50,
            'discount_amount' => 5000,
            'stock' => 0,
            'is_active' => true,
        ]);

        // Legacy order shape from direct POS redemption: discount already
        // applied, points already debited, snapshots recorded.
        $order = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
            discount: 5000,
            initialPayment: ['amount' => 15000, 'method' => PaymentMethod::Cash],
        );
        $order->forceFill([
            'point_reward_id' => $reward->id,
            'point_reward_name_snapshot' => $reward->reward_name,
            'points_redeemed' => 50,
            'point_discount' => '5000.00',
        ])->save();

        $action = app(ManageOrderAdjustment::class);
        $adjustment = $action->request($order->fresh(), OrderAdjustment::TYPE_REFUND, '15000', 'Refund penuh UAT-025', $this->cashier);
        $approved = $action->approve($adjustment, '15000', $owner);
        $action->markPaid($approved, $owner, PaymentMethod::Cash);

        $this->assertSame(50, (int) $customer->fresh()->loyalty_points);
        $this->assertSame('1.00', $reward->fresh()->stock);
        $this->assertDatabaseHas('point_logs', [
            'customer_id' => $customer->id,
            'transaction_id' => $order->id,
            'type' => PointLog::TYPE_REVERSAL,
            'points' => 50,
        ]);
    }
}
