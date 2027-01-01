<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\UpdateOrderItems;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ServiceUnit;
use App\Filament\App\Resources\Orders\Pages\ViewOrder;
use App\Models\ActivityLog;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Journal;
use App\Models\Order;
use App\Models\OrderItemProgress;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\User;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OrderEditBeforeProductionTest extends TestCase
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
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'MAIN']);
        $this->cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $this->cashier->branches()->attach($this->branch);
        $this->customer = Customer::factory()->for($this->tenant)->create();
        $this->service = Service::factory()->for($this->tenant)->create([
            'name' => 'Cuci Kiloan',
            'price' => 7000,
            'estimated_hours' => 48,
        ]);

        foreach (['orders.view', 'orders.create', 'orders.update', 'orders.payment', 'orders.handover'] as $slug) {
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
    }

    private function createOrder(string|int $quantity = 2, mixed $discount = 0, ?array $initialPayment = null): Order
    {
        return app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->getKey(),
            items: [['service_id' => $this->service->getKey(), 'quantity' => $quantity]],
            discount: $discount,
            initialPayment: $initialPayment,
        );
    }

    private function edit(Order $order, ?User $actor = null, ?int $serviceId = null, string|int $quantity = 3): Order
    {
        $item = $order->items()->sole();

        return app(UpdateOrderItems::class)->handle(
            order: $order,
            user: $actor ?? $this->cashier,
            items: [[
                'item_id' => $item->getKey(),
                'service_id' => $serviceId ?? $this->service->getKey(),
                'quantity' => $quantity,
            ]],
        );
    }

    private function journalNetForAccount(string $code): string
    {
        $net = 0.0;

        Journal::withoutGlobalScope('tenant')
            ->where('tenant_id', $this->tenant->id)
            ->with(['entries' => fn ($query) => $query->withoutGlobalScope('tenant')
                ->with(['account' => fn ($accountQuery) => $accountQuery->withoutGlobalScope('tenant')])])
            ->get()
            ->flatMap(fn (Journal $journal) => $journal->entries)
            ->filter(fn ($entry): bool => $entry->account?->code === $code)
            ->each(function ($entry) use (&$net): void {
                $net += (float) $entry->debit - (float) $entry->credit;
            });

        return number_format($net, 2, '.', '');
    }

    public function test_cashier_can_edit_weight_before_production_and_totals_journal_and_history_follow(): void
    {
        $order = $this->createOrder(quantity: 2);

        $edited = $this->edit($order, quantity: 3);

        $this->assertSame('21000.00', $edited->subtotal);
        $this->assertSame('21000.00', $edited->total);
        $this->assertSame('21000.00', $edited->balanceDue());
        $this->assertSame(PaymentStatus::Unpaid, $edited->payment_status);
        $item = $edited->items()->sole();
        $this->assertSame('3.00', $item->quantity);
        $this->assertSame('21000.00', $item->subtotal);
        // Receivable and revenue journals must reflect the edited total.
        $this->assertSame('21000.00', $this->journalNetForAccount('1100'));
        $this->assertSame('-21000.00', $this->journalNetForAccount('4000'));
        $log = ActivityLog::query()->where('action', 'order.updated')->sole();
        $this->assertSame($this->cashier->id, $log->user_id);
        $this->assertSame('14000.00', $log->properties['old_total']);
        $this->assertSame('21000.00', $log->properties['new_total']);
    }

    public function test_editing_a_partially_paid_order_recalculates_the_balance_due(): void
    {
        $method = TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'cash')->firstOrFail();
        $order = $this->createOrder(quantity: 2, initialPayment: ['amount' => 7000, 'method' => $method]);
        $this->assertSame(PaymentStatus::Partial, $order->payment_status);

        $edited = $this->edit($order, quantity: 3);

        $this->assertSame('21000.00', $edited->total);
        $this->assertSame('7000.00', $edited->paid_amount);
        $this->assertSame('14000.00', $edited->balanceDue());
        $this->assertSame(PaymentStatus::Partial, $edited->payment_status);
    }

    public function test_editing_a_paid_order_down_leaves_a_clear_overpayment(): void
    {
        $method = TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'cash')->firstOrFail();
        $order = $this->createOrder(quantity: 2, initialPayment: ['amount' => 14000, 'method' => $method]);
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);

        $edited = $this->edit($order, quantity: 1);

        $this->assertSame('7000.00', $edited->total);
        $this->assertSame('14000.00', $edited->paid_amount);
        $this->assertSame('-7000.00', $edited->balanceDue());
        $this->assertSame(PaymentStatus::Paid, $edited->payment_status);
        // Receivable net = edited total minus amount already paid.
        $this->assertSame('-7000.00', $this->journalNetForAccount('1100'));
        $this->assertSame('-7000.00', $this->journalNetForAccount('4000'));
    }

    public function test_cashier_cannot_edit_after_production_starts(): void
    {
        $order = $this->createOrder(quantity: 2);
        $order->forceFill(['status' => OrderStatus::Washing])->save();

        try {
            $this->edit($order, quantity: 3);
            $this->fail('Editing after production starts must be rejected.');
        } catch (DomainException) {
            $this->assertSame('14000.00', $order->fresh()->total);
        }
    }

    public function test_cashier_cannot_edit_when_an_item_already_moved_in_production(): void
    {
        $order = $this->createOrder(quantity: 2);
        OrderItemProgress::query()->create([
            'tenant_id' => $this->tenant->id,
            'order_id' => $order->id,
            'order_item_id' => $order->items()->sole()->id,
            'status' => OrderStatus::Washing,
        ]);

        $this->expectException(DomainException::class);
        $this->edit($order, quantity: 3);
    }

    public function test_operator_and_cashier_without_update_permission_cannot_edit(): void
    {
        $order = $this->createOrder(quantity: 2);

        $operator = User::factory()->for($this->tenant)->withRole('operator')->create();
        $operator->branches()->attach($this->branch);

        try {
            $this->edit($order, actor: $operator, quantity: 3);
            $this->fail('Operator must not edit order items.');
        } catch (DomainException) {
            $this->assertSame('14000.00', $order->fresh()->total);
        }

        $permission = Permission::query()->where('slug', 'orders.update')->firstOrFail();
        RolePermission::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('role', 'cashier')
            ->where('permission_id', $permission->id)
            ->delete();

        $this->expectException(DomainException::class);
        $this->edit($order, quantity: 3);
    }

    public function test_cashier_from_another_branch_or_tenant_cannot_edit(): void
    {
        $order = $this->createOrder(quantity: 2);

        $otherBranch = Branch::factory()->for($this->tenant)->create(['code' => 'OTHER']);
        $foreignCashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $foreignCashier->branches()->attach($otherBranch);

        try {
            $this->edit($order, actor: $foreignCashier, quantity: 3);
            $this->fail('Cashier from another branch must not edit.');
        } catch (DomainException) {
            $this->assertSame('14000.00', $order->fresh()->total);
        }

        $otherTenant = Tenant::factory()->create();
        $otherTenantBranch = Branch::factory()->for($otherTenant)->create(['code' => 'MAIN']);
        $otherTenantCashier = User::factory()->for($otherTenant)->withRole('cashier')->create();
        $otherTenantCashier->branches()->attach($otherTenantBranch);

        $this->expectException(DomainException::class);
        $this->edit($order, actor: $otherTenantCashier, quantity: 3);
    }

    public function test_changing_service_recalculates_price_and_due_date_and_piece_quantities_stay_whole(): void
    {
        $express = Service::factory()->for($this->tenant)->create([
            'name' => 'Express Satuan',
            'unit' => ServiceUnit::Piece,
            'price' => 15000,
            'estimated_hours' => 6,
        ]);
        $order = $this->createOrder(quantity: 2);

        try {
            $this->edit($order, serviceId: $express->id, quantity: '1.5');
            $this->fail('Piece quantities must stay whole numbers.');
        } catch (DomainException) {
            $this->assertSame('14000.00', $order->fresh()->total);
        }

        $edited = $this->edit($order, serviceId: $express->id, quantity: 2);

        $this->assertSame('30000.00', $edited->total);
        $item = $edited->items()->sole();
        $this->assertSame('Express Satuan', $item->service_name);
        $this->assertSame('15000.00', $item->unit_price);
        $this->assertTrue($edited->due_at->equalTo($edited->order_date->copy()->addHours(6)));
    }

    public function test_manual_discount_is_kept_and_cannot_exceed_the_new_subtotal(): void
    {
        $order = $this->createOrder(quantity: 2, discount: 1000);
        $this->assertSame('13000.00', $order->total);

        $edited = $this->edit($order, quantity: 3);
        $this->assertSame('21000.00', $edited->subtotal);
        $this->assertSame('1000.00', $edited->discount);
        $this->assertSame('20000.00', $edited->total);
        $this->assertSame('20000.00', $this->journalNetForAccount('1100'));
        $this->assertSame('1000.00', $this->journalNetForAccount('4050'));
        $this->assertSame('-21000.00', $this->journalNetForAccount('4000'));

        $smallOrder = $this->createOrder(quantity: 1, discount: 6000);
        $this->expectException(DomainException::class);
        // New subtotal Rp3.500 would be below the Rp6.000 manual discount.
        $this->edit($smallOrder, quantity: '0.5');
    }

    public function test_cashier_sees_and_can_use_the_edit_action_on_the_order_page(): void
    {
        $order = $this->createOrder(quantity: 2);
        $this->actingAs($this->cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('editOrderItems')
            ->callAction('editOrderItems', [
                'items' => [[
                    'item_id' => $order->items()->sole()->id,
                    'service_id' => $this->service->id,
                    'quantity' => 3,
                ]],
            ])
            ->assertNotified();

        $this->assertSame('21000.00', $order->fresh()->total);
    }

    public function test_new_tenants_provision_cashiers_with_order_update_permission(): void
    {
        Permission::query()->firstOrCreate(
            ['slug' => 'orders.update'],
            ['name' => 'Ubah Status Pesanan', 'group' => 'Pesanan'],
        );

        $newTenant = Tenant::factory()->create();

        $this->assertTrue(
            RolePermission::query()
                ->where('tenant_id', $newTenant->id)
                ->where('role', 'cashier')
                ->whereHas('permission', fn ($query) => $query->where('slug', 'orders.update'))
                ->exists()
        );
    }

    public function test_edit_action_is_hidden_once_production_starts(): void
    {
        $order = $this->createOrder(quantity: 2);
        $order->forceFill(['status' => OrderStatus::Washing])->save();
        $this->actingAs($this->cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionHidden('editOrderItems');
    }
}
