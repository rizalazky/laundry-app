<?php

namespace Tests\Feature;

use App\Actions\CourierTasks\CreateCourierTask;
use App\Actions\Orders\ChangeOrderItemsStatus;
use App\Actions\Orders\CompleteOrderPackageHandover;
use App\Actions\Orders\RecordPayment;
use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\ManageOrderPackages;
use App\Enums\CourierTaskType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderPackage;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderProductionPackageTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private Customer $customer;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'PKG']);
        $this->customer = Customer::factory()->for($this->tenant)->create();
        $this->owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
    }

    private function staff(string $role, string $permission): User
    {
        $user = User::factory()->for($this->tenant)->withRole($role)->create();
        $user->branches()->attach($this->branch);

        $permissionRecord = Permission::query()->firstOrCreate(
            ['slug' => $permission],
            ['name' => $permission, 'group' => 'Pesanan'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $this->tenant->id,
            'role' => $role,
            'permission_id' => $permissionRecord->id,
        ]);

        return $user;
    }

    /**
     * @return array{order: Order, items: list<\App\Models\OrderItem>}
     */
    private function makeOrder(?array $packages = null): array
    {
        $services = collect([
            ['name' => 'Cuci Kiloan', 'price' => 7000],
            ['name' => 'Setrika', 'price' => 5000],
            ['name' => 'Cuci Sepatu', 'price' => 25000],
        ])->map(fn (array $data) => Service::factory()->for($this->tenant)->create($data));

        $order = app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->owner,
            customerId: (int) $this->customer->getKey(),
            items: [
                ['service_id' => $services[0]->getKey(), 'quantity' => 2, 'notes' => 'Pisahkan pakaian putih'],
                ['service_id' => $services[1]->getKey(), 'quantity' => 1, 'notes' => 'Jangan dilipat'],
                ['service_id' => $services[2]->getKey(), 'quantity' => 1, 'notes' => 'Periksa noda bagian depan'],
            ],
            packages: $packages,
        );

        return ['order' => $order, 'items' => $order->items()->orderBy('id')->get()->all()];
    }

    private function saveTwoPackages(Order $order, array $items): void
    {
        app(ManageOrderPackages::class)->handle(
            order: $order,
            packages: [
                [
                    'name' => 'Paket 1',
                    'item_ids' => [$items[0]->getKey(), $items[1]->getKey()],
                ],
                [
                    'name' => 'Paket 2',
                    'item_ids' => [$items[2]->getKey()],
                ],
            ],
            user: $this->owner,
        );
    }

    public function test_new_orders_automatically_create_a_printable_default_package_with_all_items(): void
    {
        ['order' => $order, 'items' => $items] = $this->makeOrder();

        $package = $order->packages()->with('items')->sole();

        $this->assertSame('PKG-01', $package->code);
        $this->assertSame('Paket Utama', $package->name);
        $this->assertSame('operator', $order->package_grouping_mode_snapshot);
        $this->assertSame($this->owner->getKey(), $package->created_by);
        $this->assertSame(
            collect($items)->map(fn ($item): int => (int) $item->getKey())->all(),
            $package->items->modelKeys(),
        );

        $operator = $this->staff('operator', 'orders.view');

        $this->actingAs($operator)
            ->get(route('orders.packages.label', ['order' => $order, 'package' => $package]))
            ->assertOk()
            ->assertSee('PKG-01')
            ->assertSee('Paket Utama')
            ->assertSee('Cuci Kiloan')
            ->assertSee('Setrika')
            ->assertSee('Cuci Sepatu');
    }

    public function test_package_label_shows_origin_outlet_and_workshop(): void
    {
        $this->branch->update(['name' => 'Outlet Asal UAT']);
        $workshop = Branch::factory()->for($this->tenant)->create([
            'code' => 'WSH',
            'name' => 'Workshop Bersama UAT',
            'is_workshop' => true,
        ]);

        ['order' => $order] = $this->makeOrder();
        $order->forceFill(['workshop_id' => $workshop->getKey()])->save();

        $package = $order->packages()->sole();
        $operator = $this->staff('operator', 'orders.view');

        $this->actingAs($operator)
            ->get(route('orders.packages.label', ['order' => $order, 'package' => $package]))
            ->assertOk()
            ->assertSee('Outlet: Outlet Asal UAT')
            ->assertSee('Workshop: Workshop Bersama UAT');
    }

    public function test_order_can_be_grouped_into_multiple_packages_and_each_label_only_shows_its_items(): void
    {
        ['order' => $order, 'items' => $items] = $this->makeOrder();
        $this->saveTwoPackages($order, $items);

        $packages = $order->packages()->with('items')->orderBy('code')->get();

        $this->assertCount(2, $packages);
        $this->assertSame(['Cuci Kiloan', 'Setrika'], $packages[0]->items->pluck('service_name')->all());
        $this->assertSame(['Cuci Sepatu'], $packages[1]->items->pluck('service_name')->all());

        $operator = $this->staff('operator', 'orders.view');

        $this->actingAs($operator)
            ->get(route('orders.packages.label', ['order' => $order, 'package' => $packages[0]]))
            ->assertOk()
            ->assertSee('PKG-01')
            ->assertSee('Cuci Kiloan')
            ->assertSee('Setrika')
            ->assertSee('Pisahkan pakaian putih')
            ->assertSee('Jangan dilipat')
            ->assertDontSee('Cuci Sepatu')
            ->assertDontSee('Periksa noda bagian depan');

        $this->get(route('orders.packages.label', ['order' => $order, 'package' => $packages[1]]))
            ->assertOk()
            ->assertSee('PKG-02')
            ->assertSee('Cuci Sepatu')
            ->assertSee('Periksa noda bagian depan')
            ->assertDontSee('Cuci Kiloan')
            ->assertDontSee('Setrika');
    }

    public function test_an_item_cannot_be_assigned_to_two_packages(): void
    {
        ['order' => $order, 'items' => $items] = $this->makeOrder();

        try {
            app(ManageOrderPackages::class)->handle(
                order: $order,
                packages: [
                    ['name' => 'Paket 1', 'item_ids' => [$items[0]->id, $items[1]->id]],
                    ['name' => 'Paket 2', 'item_ids' => [$items[0]->id, $items[2]->id]],
                ],
                user: $this->owner,
            );

            $this->fail('Duplicate item assignment should be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame('Satu item hanya boleh masuk ke satu paket produksi.', $exception->getMessage());
        }

        $this->assertSame(1, OrderPackage::query()->where('order_id', $order->id)->count());
        $this->assertSame(3, OrderPackage::query()->where('order_id', $order->id)->firstOrFail()->items()->count());
    }

    public function test_package_cannot_include_an_item_from_another_order(): void
    {
        ['order' => $order, 'items' => $items] = $this->makeOrder();
        ['order' => $otherOrder, 'items' => $otherItems] = $this->makeOrder();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Semua item paket harus berasal dari order yang sama.');

        app(ManageOrderPackages::class)->handle(
            order: $order,
            packages: [
                ['name' => 'Paket Campuran', 'item_ids' => [$items[0]->id, $otherItems[0]->id]],
            ],
            user: $this->owner,
        );
    }

    public function test_package_label_cannot_be_opened_through_another_order(): void
    {
        ['order' => $order, 'items' => $items] = $this->makeOrder();
        ['order' => $otherOrder, 'items' => $otherItems] = $this->makeOrder();
        $this->saveTwoPackages($otherOrder, $otherItems);

        $foreignPackage = $otherOrder->packages()->firstOrFail();
        $operator = $this->staff('operator', 'orders.view');

        $this->actingAs($operator)
            ->get(route('orders.packages.label', ['order' => $order, 'package' => $foreignPackage]))
            ->assertNotFound();
    }

    public function test_multiple_packages_do_not_allow_partial_order_handover(): void
    {
        ['order' => $order, 'items' => $items] = $this->makeOrder();
        $this->saveTwoPackages($order, $items);

        app(ChangeOrderItemsStatus::class)->handle(
            order: $order,
            to: OrderStatus::Ready,
            user: $this->owner,
            itemId: (int) $items[0]->getKey(),
        );

        $this->assertSame(OrderStatus::Received, $order->fresh()->status);

        $manager = $this->staff('branch_manager', 'courier_tasks.manage');
        $courier = User::factory()->for($this->tenant)->withRole('courier')->create();
        $courier->branches()->attach($this->branch);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Tugas delivery hanya dapat dibuat setelah order siap diambil.');

        app(CreateCourierTask::class)->handle(
            order: $order->fresh(),
            type: CourierTaskType::Delivery,
            address: 'Jl. Melati No. 5',
            courierId: (int) $courier->getKey(),
            user: $manager,
        );
    }

    public function test_ready_packages_can_be_handed_over_independently_and_complete_the_order_after_the_last_package(): void
    {
        ['order' => $order, 'items' => $items] = $this->makeOrder();
        $this->saveTwoPackages($order, $items);
        $cashier = $this->staff('cashier', 'orders.handover');

        app(RecordPayment::class)->handle($order, $order->total, PaymentMethod::Cash, $cashier);
        app(ChangeOrderItemsStatus::class)->handle(order: $order, to: OrderStatus::Ready, user: $this->owner);

        $packages = $order->packages()->orderBy('code')->get();
        $first = app(CompleteOrderPackageHandover::class)->handle($order->fresh(), $packages[0], $cashier);

        $this->assertSame(2, $first['updated']);
        $this->assertFalse($first['order_completed']);
        $this->assertSame(OrderStatus::Ready, $order->fresh()->status);
        $this->assertNotNull($packages[0]->fresh()->handed_over_at);
        $this->assertNull($packages[1]->fresh()->handed_over_at);

        $second = app(CompleteOrderPackageHandover::class)->handle($order->fresh(), $packages[1], $cashier);

        $this->assertSame(1, $second['updated']);
        $this->assertTrue($second['order_completed']);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertDatabaseCount('order_package_handovers', 2);
        $this->assertDatabaseCount('order_package_handover_items', 3);
    }

    public function test_a_package_cannot_be_handed_over_twice(): void
    {
        ['order' => $order, 'items' => $items] = $this->makeOrder();
        $this->saveTwoPackages($order, $items);
        $cashier = $this->staff('cashier', 'orders.handover');

        app(RecordPayment::class)->handle($order, $order->total, PaymentMethod::Cash, $cashier);
        app(ChangeOrderItemsStatus::class)->handle(order: $order, to: OrderStatus::Ready, user: $this->owner);

        $package = $order->packages()->firstOrFail();
        app(CompleteOrderPackageHandover::class)->handle($order->fresh(), $package, $cashier);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Paket ini sudah pernah diserahkan kepada pelanggan.');

        app(CompleteOrderPackageHandover::class)->handle($order->fresh(), $package->fresh(), $cashier);
    }

    public function test_a_package_cannot_be_handed_over_before_all_its_items_are_ready(): void
    {
        ['order' => $order, 'items' => $items] = $this->makeOrder();
        $this->saveTwoPackages($order, $items);
        $cashier = $this->staff('cashier', 'orders.handover');

        app(RecordPayment::class)->handle($order, $order->total, PaymentMethod::Cash, $cashier);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Seluruh item dalam paket harus berstatus Siap Diambil.');

        app(CompleteOrderPackageHandover::class)->handle($order->fresh(), $order->packages()->firstOrFail(), $cashier);
    }

    public function test_cashier_grouping_mode_allows_optional_package_groups_at_order_creation_and_snapshots_the_mode(): void
    {
        $this->branch->forceFill(['package_grouping_mode' => 'cashier'])->save();

        $services = collect([
            Service::factory()->for($this->tenant)->create(['name' => 'Cuci Kiloan']),
            Service::factory()->for($this->tenant)->create(['name' => 'Setrika']),
            Service::factory()->for($this->tenant)->create(['name' => 'Cuci Sepatu']),
        ]);

        $order = app(CreateOrder::class)->handle(
            branch: $this->branch->fresh(),
            user: $this->owner,
            customerId: (int) $this->customer->getKey(),
            items: [
                ['service_id' => $services[0]->getKey(), 'quantity' => 2],
                ['service_id' => $services[1]->getKey(), 'quantity' => 1],
                ['service_id' => $services[2]->getKey(), 'quantity' => 1],
            ],
            packages: [
                ['name' => 'Pakaian Harian', 'item_indexes' => [0, 1]],
                ['name' => 'Sepatu', 'item_indexes' => [2]],
            ],
        );

        $packages = $order->packages()->with('items')->orderBy('id')->get();

        $this->assertSame('cashier', $order->package_grouping_mode_snapshot);
        $this->assertSame(['Pakaian Harian', 'Sepatu'], $packages->pluck('name')->all());
        $this->assertSame(2, $packages[0]->items->count());
        $this->assertSame(1, $packages[1]->items->count());

        $this->branch->forceFill(['package_grouping_mode' => 'operator'])->save();
        $this->assertSame('cashier', $order->fresh()->package_grouping_mode_snapshot);
    }

    public function test_operator_mode_rejects_cashier_side_package_grouping(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Pengelompokan paket di POS tidak aktif untuk outlet ini.');

        $this->makeOrder([
            ['name' => 'Paket A', 'item_indexes' => [0]],
            ['name' => 'Paket B', 'item_indexes' => [1, 2]],
        ]);
    }

    public function test_cashier_mode_can_skip_grouping_and_keeps_one_default_package(): void
    {
        $this->branch->forceFill(['package_grouping_mode' => 'cashier'])->save();
        ['order' => $order] = $this->makeOrder();

        $this->assertSame('cashier', $order->package_grouping_mode_snapshot);
        $this->assertSame('Paket Utama', $order->packages()->sole()->name);
        $this->assertSame(3, $order->packages()->sole()->items()->count());
    }

}
