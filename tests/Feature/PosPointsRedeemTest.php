<?php

namespace Tests\Feature;

use App\Actions\Orders\ChangeOrderStatus;
use App\Actions\Orders\CreateOrder as CreateOrderAction;
use App\Actions\Orders\ManageOrderAdjustment;
use App\Actions\Orders\ReverseRefundedOrderEffects;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\OrderAdjustment;
use App\Models\PointLog;
use App\Models\PointReward;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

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

    private function reward(array $attributes = []): PointReward
    {
        return PointReward::query()->create(array_merge([
            'tenant_id' => $this->tenant->id,
            'reward_name' => 'Diskon Poin Rp5.000',
            'points_required' => 50,
            'discount_amount' => 5000,
            'stock' => null,
            'is_active' => true,
        ], $attributes));
    }

    public function test_cashier_redeems_points_as_pos_discount_with_exact_balance(): void
    {
        $customer = Customer::factory()->for($this->tenant)->create(['loyalty_points' => 50]);
        $reward = $this->reward(['stock' => 3]);

        $order = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
            pointRewardId: $reward->id,
        );

        $this->assertSame('20000.00', $order->subtotal);
        $this->assertSame('5000.00', $order->point_discount);
        $this->assertSame('5000.00', $order->discount);
        $this->assertSame('15000.00', $order->total);
        $this->assertSame($reward->id, $order->point_reward_id);
        $this->assertSame('Diskon Poin Rp5.000', $order->point_reward_name_snapshot);
        $this->assertSame(50, $order->points_redeemed);
        $this->assertSame(0, (int) $customer->fresh()->loyalty_points);
        $this->assertSame('2.00', $reward->fresh()->stock);
        $this->assertDatabaseHas('point_logs', [
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
            'transaction_id' => $order->id,
            'type' => PointLog::TYPE_REDEEM,
            'points' => 50,
        ]);
    }

    public function test_full_refund_returns_redeemed_points_and_reward_stock(): void
    {
        $owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        $customer = Customer::factory()->for($this->tenant)->create(['loyalty_points' => 50]);
        $reward = $this->reward(['stock' => 1]);

        $order = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
            pointRewardId: $reward->id,
            initialPayment: ['amount' => 15000, 'method' => PaymentMethod::Cash],
        );

        $this->assertSame(0, (int) $customer->fresh()->loyalty_points);
        $this->assertSame('0.00', $reward->fresh()->stock);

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

    public function test_cancelling_pay_later_redeem_order_returns_points_and_stock(): void
    {
        $owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        $customer = Customer::factory()->for($this->tenant)->create(['loyalty_points' => 50]);
        $reward = $this->reward(['stock' => 1]);

        $order = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
            pointRewardId: $reward->id,
        );

        $this->assertSame(0, (int) $customer->fresh()->loyalty_points);
        $this->assertSame('0.00', $reward->fresh()->stock);

        app(ChangeOrderStatus::class)->handle($order, OrderStatus::Cancelled, $owner, 'Pelanggan membatalkan');

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(50, (int) $customer->fresh()->loyalty_points);
        $this->assertSame('1.00', $reward->fresh()->stock);
        $this->assertDatabaseHas('point_logs', [
            'customer_id' => $customer->id,
            'transaction_id' => $order->id,
            'type' => PointLog::TYPE_REVERSAL,
            'points' => 50,
        ]);
    }

    public function test_cancelling_after_full_refund_does_not_return_points_twice(): void
    {
        $owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        $customer = Customer::factory()->for($this->tenant)->create(['loyalty_points' => 50]);
        $reward = $this->reward(['stock' => 1]);

        $order = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
            pointRewardId: $reward->id,
            initialPayment: ['amount' => 15000, 'method' => PaymentMethod::Cash],
        );

        $action = app(ManageOrderAdjustment::class);
        $adjustment = $action->request($order->fresh(), OrderAdjustment::TYPE_REFUND, '15000', 'Refund penuh UAT-025', $this->cashier);
        $approved = $action->approve($adjustment, '15000', $owner);
        $action->markPaid($approved, $owner, PaymentMethod::Cash);

        $this->assertSame(50, (int) $customer->fresh()->loyalty_points);

        app(ChangeOrderStatus::class)->handle($order->fresh(), OrderStatus::Cancelled, $owner, 'Dibatalkan setelah refund');

        $this->assertSame(50, (int) $customer->fresh()->loyalty_points);
        $this->assertSame('1.00', $reward->fresh()->stock);
        $this->assertSame(1, PointLog::query()
            ->where('transaction_id', $order->id)
            ->where('type', PointLog::TYPE_REVERSAL)
            ->count());
    }

    public function test_unknown_point_return_context_is_rejected_without_returning_points(): void
    {
        $customer = Customer::factory()->for($this->tenant)->create(['loyalty_points' => 50]);
        $reward = $this->reward(['stock' => 1]);

        $order = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
            pointRewardId: $reward->id,
        );

        try {
            app(ReverseRefundedOrderEffects::class)->returnRedeemedPoints($order, 'tukar');
            $this->fail('Expected unknown point-return context rejection.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Konteks pengembalian poin tidak dikenal: tukar', $exception->getMessage());
        }

        $this->assertSame(0, (int) $customer->fresh()->loyalty_points);
        $this->assertSame('0.00', $reward->fresh()->stock);
        $this->assertDatabaseMissing('point_logs', [
            'transaction_id' => $order->id,
            'type' => PointLog::TYPE_REVERSAL,
        ]);
    }

    public function test_redeem_above_balance_is_rejected_without_mutation(): void
    {
        $customer = Customer::factory()->for($this->tenant)->create(['loyalty_points' => 49]);
        $reward = $this->reward();

        try {
            app(CreateOrderAction::class)->handle(
                branch: $this->branch,
                user: $this->cashier,
                customerId: $customer->id,
                items: [['service_id' => $this->service->id, 'quantity' => 1]],
                pointRewardId: $reward->id,
            );
            $this->fail('Expected insufficient points rejection.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Poin pelanggan tidak mencukupi', $exception->getMessage());
        }

        $this->assertSame(49, (int) $customer->fresh()->loyalty_points);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('point_logs', 0);
    }

    public function test_reward_without_discount_value_cannot_be_redeemed_in_pos(): void
    {
        $customer = Customer::factory()->for($this->tenant)->create(['loyalty_points' => 100]);
        $reward = $this->reward(['discount_amount' => 0]);

        $this->expectException(DomainException::class);

        try {
            app(CreateOrderAction::class)->handle(
                branch: $this->branch,
                user: $this->cashier,
                customerId: $customer->id,
                items: [['service_id' => $this->service->id, 'quantity' => 1]],
                pointRewardId: $reward->id,
            );
        } finally {
            $this->assertSame(100, (int) $customer->fresh()->loyalty_points);
            $this->assertDatabaseCount('orders', 0);
        }
    }

    public function test_point_discount_cannot_exceed_subtotal(): void
    {
        $customer = Customer::factory()->for($this->tenant)->create(['loyalty_points' => 100]);
        $reward = $this->reward(['discount_amount' => 25000]);

        try {
            app(CreateOrderAction::class)->handle(
                branch: $this->branch,
                user: $this->cashier,
                customerId: $customer->id,
                items: [['service_id' => $this->service->id, 'quantity' => 1]],
                pointRewardId: $reward->id,
            );
            $this->fail('Expected discount-over-subtotal rejection.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Total diskon tidak boleh melebihi subtotal', $exception->getMessage());
        }

        $this->assertSame(100, (int) $customer->fresh()->loyalty_points);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('point_logs', 0);
    }

    public function test_inactive_or_cross_tenant_reward_is_rejected(): void
    {
        $customer = Customer::factory()->for($this->tenant)->create(['loyalty_points' => 100]);
        $inactive = $this->reward(['is_active' => false]);

        $otherTenant = Tenant::factory()->create();
        $foreign = PointReward::query()->create([
            'tenant_id' => $otherTenant->id,
            'reward_name' => 'Diskon Asing',
            'points_required' => 10,
            'discount_amount' => 1000,
            'is_active' => true,
        ]);

        foreach ([$inactive, $foreign] as $reward) {
            try {
                app(CreateOrderAction::class)->handle(
                    branch: $this->branch,
                    user: $this->cashier,
                    customerId: $customer->id,
                    items: [['service_id' => $this->service->id, 'quantity' => 1]],
                    pointRewardId: $reward->id,
                );
                $this->fail('Expected unavailable reward rejection.');
            } catch (DomainException $exception) {
                $this->assertStringContainsString('Hadiah poin tidak tersedia', $exception->getMessage());
            }
        }

        $this->assertSame(100, (int) $customer->fresh()->loyalty_points);
        $this->assertDatabaseCount('orders', 0);
    }
}
