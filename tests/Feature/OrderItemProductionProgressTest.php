<?php

namespace Tests\Feature;

use App\Actions\Orders\ChangeOrderItemsStatus;
use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\RecordPayment;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItemProgress;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderItemProductionProgressTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private User $cashier;

    private Customer $customer;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'PGR']);
        $this->cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $this->cashier->branches()->attach($this->branch);
        $this->customer = Customer::factory()->for($this->tenant)->create();
        $this->service = Service::factory()->for($this->tenant)->create([
            'name' => 'Cuci Kiloan',
            'price' => 7000,
            'estimated_hours' => 24,
        ]);
    }

    private function createOrder(int $itemCount = 2): Order
    {
        $items = [];

        for ($index = 1; $index <= $itemCount; $index++) {
            $items[] = [
                'service_id' => $this->service->getKey(),
                'quantity' => (string) $index,
                'notes' => 'Instruksi item '.$index,
            ];
        }

        return app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->getKey(),
            items: $items,
        );
    }

    public function test_parent_bulk_update_advances_each_eligible_item_and_keeps_item_logs_separate(): void
    {
        $order = $this->createOrder();

        $result = app(ChangeOrderItemsStatus::class)->handle(
            order: $order,
            to: OrderStatus::Washing,
            user: $this->cashier,
        );

        $this->assertSame(2, $result['updated']);
        $this->assertSame([], $result['skipped']);
        $this->assertSame(OrderStatus::Washing, $result['order_status']);
        $this->assertSame(OrderStatus::Washing, $order->fresh()->status);
        $this->assertDatabaseCount('order_item_status_logs', 2);
        $this->assertDatabaseCount('order_item_progress', 2);
        $this->assertDatabaseCount('production_logs', 3);
        $this->assertSame(2, \DB::table('production_logs')->whereNotNull('order_item_id')->count());
        $this->assertSame(1, \DB::table('production_logs')->whereNull('order_item_id')->count());
    }

    public function test_individual_exception_does_not_advance_parent_until_all_items_reach_the_same_minimum_stage(): void
    {
        $order = $this->createOrder();
        $firstItem = $order->items()->orderBy('id')->firstOrFail();

        $individual = app(ChangeOrderItemsStatus::class)->handle(
            order: $order,
            to: OrderStatus::Washing,
            user: $this->cashier,
            itemId: (int) $firstItem->getKey(),
        );

        $this->assertSame(1, $individual['updated']);
        $this->assertFalse($individual['aggregate_changed']);
        $this->assertSame(OrderStatus::Received, $order->fresh()->status);
        $this->assertSame(
            OrderStatus::Washing,
            OrderItemProgress::query()->where('order_item_id', $firstItem->id)->sole()->status,
        );

        $bulk = app(ChangeOrderItemsStatus::class)->handle(
            order: $order->fresh(),
            to: OrderStatus::Washing,
            user: $this->cashier,
        );

        $this->assertSame(1, $bulk['updated']);
        $this->assertCount(1, $bulk['skipped']);
        $this->assertSame(OrderStatus::Washing, $bulk['order_status']);
        $this->assertSame(OrderStatus::Washing, $order->fresh()->status);
    }

    public function test_order_becomes_ready_only_when_all_items_are_ready_and_completion_keeps_payment_guard(): void
    {
        $order = $this->createOrder();

        app(ChangeOrderItemsStatus::class)->handle(
            order: $order,
            to: OrderStatus::Ready,
            user: $this->cashier,
        );

        $this->assertSame(OrderStatus::Ready, $order->fresh()->status);
        $this->assertSame(2, OrderItemProgress::query()
            ->where('order_id', $order->id)
            ->where('status', OrderStatus::Ready->value)
            ->count());

        try {
            app(ChangeOrderItemsStatus::class)->handle(
                order: $order->fresh(),
                to: OrderStatus::Completed,
                user: $this->cashier,
            );
            $this->fail('An unpaid order must not complete.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('belum lunas', mb_strtolower($exception->getMessage()));
        }

        $this->assertSame(OrderStatus::Ready, $order->fresh()->status);
        $this->assertSame(2, OrderItemProgress::query()
            ->where('order_id', $order->id)
            ->where('status', OrderStatus::Ready->value)
            ->count());

        app(RecordPayment::class)->handle($order, $order->total, PaymentMethod::Cash, $this->cashier);

        $completed = app(ChangeOrderItemsStatus::class)->handle(
            order: $order->fresh(),
            to: OrderStatus::Completed,
            user: $this->cashier,
        );

        $this->assertSame(OrderStatus::Completed, $completed['order_status']);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertSame(2, OrderItemProgress::query()
            ->where('order_id', $order->id)
            ->where('status', OrderStatus::Completed->value)
            ->count());
    }

    public function test_item_from_another_order_cannot_be_updated_through_an_order_id_tamper(): void
    {
        $order = $this->createOrder();
        $foreignOrder = $this->createOrder();
        $foreignItemId = (int) $foreignOrder->items()->firstOrFail()->getKey();

        $this->expectException(DomainException::class);

        app(ChangeOrderItemsStatus::class)->handle(
            order: $order,
            to: OrderStatus::Washing,
            user: $this->cashier,
            itemId: $foreignItemId,
        );
    }
}
