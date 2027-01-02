<?php

namespace Tests\Feature;

use App\Actions\Orders\ChangeOrderStatus;
use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\ManageOrderCancellationRequest;
use App\Enums\OrderStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderCancellationRequestTest extends TestCase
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
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'PUSAT']);
        $this->cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $this->cashier->branches()->attach($this->branch);
        $this->customer = Customer::factory()->for($this->tenant)->create();
        $this->service = Service::factory()->for($this->tenant)->create();

        $this->grant($this->cashier, 'orders.cancel.request');
    }

    private function grant(User $user, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'Pesanan'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $this->tenant->id,
            'role' => $user->role,
            'permission_id' => $permission->id,
        ]);
    }

    private function makeOrder(): Order
    {
        return app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
        );
    }

    public function test_cashier_can_submit_a_cancellation_request_without_cancelling_order(): void
    {
        $order = $this->makeOrder();

        $request = app(ManageOrderCancellationRequest::class)->request(
            $order,
            'Pelanggan berubah pikiran.',
            $this->cashier,
        );

        $this->assertSame(OrderCancellationRequest::STATUS_PENDING, $request->status);
        $this->assertSame(OrderStatus::Received, $order->fresh()->status);
        $this->assertSame($this->cashier->id, $request->requested_by);
    }

    public function test_only_one_pending_cancellation_request_can_exist_for_an_order(): void
    {
        $order = $this->makeOrder();
        $action = app(ManageOrderCancellationRequest::class);
        $action->request($order, 'Pelanggan berubah pikiran.', $this->cashier);

        $this->expectException(DomainException::class);
        $action->request($order, 'Pelanggan meminta batal.', $this->cashier);
    }

    public function test_manager_can_approve_request_and_order_is_cancelled_atomically(): void
    {
        $order = $this->makeOrder();
        $request = app(ManageOrderCancellationRequest::class)->request(
            $order,
            'Pelanggan berubah pikiran.',
            $this->cashier,
        );

        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch);
        $this->grant($manager, 'orders.cancel');

        $approved = app(ManageOrderCancellationRequest::class)->approve($request, $manager);

        $this->assertSame(OrderCancellationRequest::STATUS_APPROVED, $approved->status);
        $this->assertSame($manager->id, $approved->reviewed_by);
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame('Pelanggan berubah pikiran.', $order->fresh()->cancel_reason);
    }

    public function test_manager_can_reject_request_without_changing_order_status(): void
    {
        $order = $this->makeOrder();
        $request = app(ManageOrderCancellationRequest::class)->request(
            $order,
            'Pelanggan berubah pikiran.',
            $this->cashier,
        );

        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch);
        $this->grant($manager, 'orders.cancel');

        $rejected = app(ManageOrderCancellationRequest::class)->reject(
            $request,
            'Order tetap harus diproses.',
            $manager,
        );

        $this->assertSame(OrderCancellationRequest::STATUS_REJECTED, $rejected->status);
        $this->assertSame('Order tetap harus diproses.', $rejected->review_reason);
        $this->assertSame(OrderStatus::Received, $order->fresh()->status);
    }

    public function test_requester_cannot_approve_own_cancellation_request(): void
    {
        $order = $this->makeOrder();
        $request = app(ManageOrderCancellationRequest::class)->request(
            $order,
            'Pelanggan berubah pikiran.',
            $this->cashier,
        );

        // A manager may request and review only when they have both permissions.
        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch);
        $this->grant($manager, 'orders.cancel.request');
        $this->grant($manager, 'orders.cancel');

        $managerOrder = app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
        );
        $managerRequest = app(ManageOrderCancellationRequest::class)->request(
            $managerOrder,
            'Pengajuan alternatif dari manajer.',
            $manager,
        );

        $this->expectException(DomainException::class);
        app(ManageOrderCancellationRequest::class)->approve($managerRequest, $manager);
    }

    public function test_direct_cancel_policy_allows_owner_and_permitted_manager_only(): void
    {
        $order = $this->makeOrder();

        $owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        $this->grant($owner, 'orders.view');
        $this->assertTrue($owner->can('cancel', $order));

        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch);
        $this->grant($manager, 'orders.view');
        $this->assertFalse($manager->can('cancel', $order));

        $this->grant($manager, 'orders.cancel');
        $this->assertTrue($manager->can('cancel', $order));

        $this->grant($this->cashier, 'orders.view');
        $this->assertFalse($this->cashier->can('cancel', $order));

        $operator = User::factory()->for($this->tenant)->withRole('operator')->create();
        $operator->branches()->attach($this->branch);
        $this->grant($operator, 'orders.view');
        $this->assertFalse($operator->can('cancel', $order));
    }

    public function test_manager_without_cancel_permission_cannot_cancel_directly_in_the_backend(): void
    {
        $order = $this->makeOrder();

        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch);

        $this->expectException(DomainException::class);
        app(ChangeOrderStatus::class)->handle(
            order: $order,
            to: OrderStatus::Cancelled,
            user: $manager,
            note: 'Pelanggan membatalkan pesanan.',
        );
    }

    public function test_pending_request_cannot_be_approved_after_a_direct_cancellation(): void
    {
        $order = $this->makeOrder();
        $request = app(ManageOrderCancellationRequest::class)->request(
            $order,
            'Pelanggan berubah pikiran.',
            $this->cashier,
        );

        $owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        app(ChangeOrderStatus::class)->handle(
            order: $order,
            to: OrderStatus::Cancelled,
            user: $owner,
            note: 'Dibatalkan langsung oleh pemilik.',
        );

        $this->assertSame(
            OrderCancellationRequest::STATUS_SUPERSEDED,
            $request->fresh()->status,
        );

        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch);
        $this->grant($manager, 'orders.cancel');

        $this->expectException(DomainException::class);
        app(ManageOrderCancellationRequest::class)->approve($request->fresh(), $manager);
    }

    public function test_direct_cancellation_requires_a_reason_in_the_backend(): void
    {
        $owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();

        foreach ([null, '', '   ', 'abc', str_repeat('a', 501)] as $note) {
            $order = $this->makeOrder();

            try {
                app(ChangeOrderStatus::class)->handle(
                    order: $order,
                    to: OrderStatus::Cancelled,
                    user: $owner,
                    note: $note,
                );
                $this->fail('Cancellation without a valid reason must be rejected.');
            } catch (DomainException $exception) {
                $this->assertStringContainsString('Alasan pembatalan wajib', $exception->getMessage());
                $this->assertSame(OrderStatus::Received, $order->fresh()->status);
                $this->assertNull($order->fresh()->cancel_reason);
            }
        }
    }

    public function test_cancellation_records_who_cancelled_and_the_reason(): void
    {
        $owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        $order = $this->makeOrder();

        app(ChangeOrderStatus::class)->handle(
            order: $order,
            to: OrderStatus::Cancelled,
            user: $owner,
            note: '  Pelanggan membatalkan pesanan.  ',
        );

        $cancelled = $order->fresh();
        $this->assertSame($owner->id, $cancelled->cancelled_by);
        $this->assertSame('Pelanggan membatalkan pesanan.', $cancelled->cancel_reason);
        $this->assertNotNull($cancelled->cancelled_at);
        $this->assertSame($owner->name, $cancelled->cancelledBy?->name);
    }

    public function test_approved_cancellation_records_the_approver_as_canceller(): void
    {
        $order = $this->makeOrder();
        $request = app(ManageOrderCancellationRequest::class)->request(
            $order,
            'Pelanggan berubah pikiran.',
            $this->cashier,
        );

        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch);
        $this->grant($manager, 'orders.cancel');

        app(ManageOrderCancellationRequest::class)->approve($request, $manager);

        $cancelled = $order->fresh();
        $this->assertSame($manager->id, $cancelled->cancelled_by);
        $this->assertSame('Pelanggan berubah pikiran.', $cancelled->cancel_reason);
    }

    public function test_order_with_payment_cannot_be_submitted_for_cancellation(): void
    {
        $order = $this->makeOrder();
        $order->forceFill(['paid_amount' => '100.00'])->save();

        $this->expectException(DomainException::class);
        app(ManageOrderCancellationRequest::class)->request(
            $order,
            'Pelanggan berubah pikiran.',
            $this->cashier,
        );
    }
}
