<?php

namespace Tests\Feature;

use App\Actions\Orders\ChangeOrderItemsStatus;
use App\Actions\Orders\CompleteOrderHandover;
use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\RecordPayment;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\CourierTaskStatus;
use App\Enums\CourierTaskType;
use App\Models\Branch;
use App\Models\CourierTask;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItemProgress;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderHandoverTest extends TestCase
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
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'HDO']);
        $this->cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $this->cashier->branches()->attach($this->branch);
        $this->customer = Customer::factory()->for($this->tenant)->create();
        $this->service = Service::factory()->for($this->tenant)->create([
            'name' => 'Cuci Kiloan',
            'price' => 7000,
            'estimated_hours' => 24,
        ]);

        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'orders.handover'],
            ['name' => 'Serahkan Pesanan ke Pelanggan', 'group' => 'Pesanan'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $this->tenant->getKey(),
            'role' => 'cashier',
            'permission_id' => $permission->getKey(),
        ]);
    }

    private function createOrder(): Order
    {
        return app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->getKey(),
            items: [
                ['service_id' => $this->service->getKey(), 'quantity' => '1'],
                ['service_id' => $this->service->getKey(), 'quantity' => '2'],
            ],
        );
    }

    private function prepareReadyPaidOrder(): Order
    {
        $order = $this->createOrder();

        app(RecordPayment::class)->handle(
            $order,
            $order->total,
            PaymentMethod::Cash,
            $this->cashier,
        );

        app(ChangeOrderItemsStatus::class)->handle(
            order: $order,
            to: OrderStatus::Ready,
            user: $this->cashier,
        );

        return $order->fresh();
    }

    public function test_cashier_can_complete_handover_without_general_order_update_permission(): void
    {
        $order = $this->prepareReadyPaidOrder();

        $result = app(CompleteOrderHandover::class)->handle($order, $this->cashier);

        $this->assertSame(2, $result['updated']);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertSame(2, OrderItemProgress::query()
            ->where('order_id', $order->getKey())
            ->where('status', OrderStatus::Completed->value)
            ->count());
        $this->assertDatabaseHas('order_status_logs', [
            'order_id' => $order->getKey(),
            'from_status' => OrderStatus::Ready->value,
            'to_status' => OrderStatus::Completed->value,
            'note' => 'Pesanan diserahkan kepada pelanggan.',
        ]);
    }

    public function test_handover_is_rejected_when_any_item_is_not_ready(): void
    {
        $order = $this->createOrder();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Semua item harus Siap Diambil');

        app(CompleteOrderHandover::class)->handle($order, $this->cashier);
    }

    public function test_handover_is_rejected_when_order_is_not_fully_paid(): void
    {
        $order = $this->createOrder();

        app(ChangeOrderItemsStatus::class)->handle(
            order: $order,
            to: OrderStatus::Ready,
            user: $this->cashier,
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Order belum lunas');

        app(CompleteOrderHandover::class)->handle($order->fresh(), $this->cashier);
    }

    public function test_handover_is_rejected_when_delivery_task_is_not_completed(): void
    {
        $order = $this->prepareReadyPaidOrder();

        CourierTask::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'order_id' => $order->getKey(),
            'courier_id' => $this->cashier->getKey(),
            'created_by' => $this->cashier->getKey(),
            'task_type' => CourierTaskType::Delivery,
            'address' => 'Alamat pelanggan',
            'status' => CourierTaskStatus::Assigned,
        ]);

        try {
            app(CompleteOrderHandover::class)->handle($order, $this->cashier);
            $this->fail('Handover seharusnya ditolak sebelum delivery selesai.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Tugas delivery harus diselesaikan', $exception->getMessage());
        }

        $this->assertSame(OrderStatus::Ready, $order->fresh()->status);
    }

    public function test_handover_requires_its_dedicated_permission(): void
    {
        $order = $this->prepareReadyPaidOrder();
        RolePermission::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('role', 'cashier')
            ->delete();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('tidak memiliki izin');

        app(CompleteOrderHandover::class)->handle($order, $this->cashier);
    }
}
