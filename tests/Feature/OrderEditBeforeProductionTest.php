<?php

namespace Tests\Feature;

use App\Actions\Accounting\PostPaymentToAccounting;
use App\Actions\Orders\ChangeOrderStatus;
use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\RecordPayment;
use App\Actions\Orders\UpdateOrderItems;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Enums\ServiceUnit;
use App\Filament\App\Resources\Orders\Pages\ViewOrder;
use App\Models\ActivityLog;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Journal;
use App\Models\Order;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\OrderItemProgress;
use App\Models\Permission;
use App\Models\Promo;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\TransferPaymentSubmission;
use App\Models\User;
use App\Models\Voucher;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
        // A custom/existing due date is preserved across edits.
        $this->assertTrue($edited->due_at->equalTo($order->due_at));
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

    public function test_order_can_be_edited_twice_and_then_paid(): void
    {
        $order = $this->createOrder(quantity: 2);

        $this->edit($order, quantity: 3);
        $edited = $this->edit($order->fresh(), quantity: 4);

        $this->assertSame('28000.00', $edited->total);

        $method = TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'cash')->firstOrFail();
        app(RecordPayment::class)->handle(
            order: $edited,
            amount: 28000,
            method: $method,
            user: $this->cashier,
        );

        $this->assertSame(PaymentStatus::Paid, $edited->fresh()->payment_status);
        $this->assertSame('0.00', $this->journalNetForAccount('1100'));
        $this->assertSame('-28000.00', $this->journalNetForAccount('4000'));
    }

    public function test_cancelling_an_edited_order_reverses_the_delta_journal_too(): void
    {
        $order = $this->createOrder(quantity: 2);
        $edited = $this->edit($order, quantity: 3);

        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch);
        app(ChangeOrderStatus::class)->handle($edited, OrderStatus::Cancelled, $manager);

        $this->assertSame(OrderStatus::Cancelled, $edited->fresh()->status);
        $this->assertSame('0.00', $this->journalNetForAccount('1100'));
        $this->assertSame('0.00', $this->journalNetForAccount('4000'));
    }

    public function test_zero_total_order_edited_up_is_not_recognised_twice_on_payment(): void
    {
        // 100% manual discount: no revenue journal at creation.
        $order = $this->createOrder(quantity: 2, discount: 14000);
        $this->assertSame('0.00', $order->total);

        // Discount snapshot stays Rp14.000, so 4 kg leaves Rp14.000 payable.
        $edited = $this->edit($order, quantity: 4);
        $this->assertSame('14000.00', $edited->total);

        $method = TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'cash')->firstOrFail();
        app(RecordPayment::class)->handle(
            order: $edited,
            amount: 14000,
            method: $method,
            user: $this->cashier,
        );

        $this->assertSame('0.00', $this->journalNetForAccount('1100'));
        $this->assertSame('-28000.00', $this->journalNetForAccount('4000'));
        $this->assertSame('14000.00', $this->journalNetForAccount('4050'));
    }

    public function test_edit_is_blocked_while_a_gateway_payment_is_pending(): void
    {
        $order = $this->createOrder(quantity: 2);
        $method = TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'cash')->firstOrFail();
        OrderGatewayPaymentAttempt::query()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'order_id' => $order->id,
            'payment_method_id' => $method->id,
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'provider_reference' => 'uat052-'.Str::ulid(),
            'amount' => $order->balanceDue(),
            'currency' => 'IDR',
            'status' => OrderGatewayPaymentAttempt::STATUS_PENDING,
            'payment_type' => 'qris',
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->expectException(DomainException::class);
        $this->edit($order, quantity: 3);
    }

    public function test_edit_is_blocked_while_a_transfer_submission_is_pending(): void
    {
        $order = $this->createOrder(quantity: 2);
        $method = TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'transfer')->firstOrFail();
        $bankCoa = ChartOfAccount::query()->create([
            'tenant_id' => $this->tenant->id,
            'code' => '1050',
            'name' => 'Bank UAT',
            'account_type' => 'asset',
            'is_group' => false,
            'is_system' => false,
            'is_active' => true,
        ]);
        $bankAccount = BankAccount::query()->create([
            'tenant_id' => $this->tenant->id,
            'coa_id' => $bankCoa->id,
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'holder_name' => 'Laundry Owner',
            'is_active' => true,
        ]);
        TransferPaymentSubmission::query()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'order_id' => $order->id,
            'payment_method_id' => $method->id,
            'bank_account_id' => $bankAccount->id,
            'bank_coa_id' => $bankCoa->id,
            'bank_details_snapshot' => ['bank_name' => 'BCA', 'account_number' => '1234567890'],
            'created_by' => $this->cashier->id,
            'amount' => $order->balanceDue(),
            'submitted_at' => now(),
            'status' => TransferPaymentSubmission::STATUS_PENDING,
        ]);

        $this->expectException(DomainException::class);
        $this->edit($order, quantity: 3);
    }

    public function test_untouched_items_keep_their_snapshot_price_when_service_prices_change(): void
    {
        $order = $this->createOrder(quantity: 2);
        $this->service->update(['price' => 9000]);

        $edited = $this->edit($order, quantity: 3);

        $this->assertSame('7000.00', $edited->items()->sole()->unit_price);
        $this->assertSame('21000.00', $edited->total);
    }

    public function test_percent_promo_discount_is_recalculated_and_minimum_order_is_revalidated(): void
    {
        $promo = Promo::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Promo Hemat',
            'category' => Promo::CATEGORY_GENERAL,
            'reward_type' => Promo::REWARD_PERCENT,
            'reward_value' => 10,
            'is_active' => true,
            'rules' => ['minimum_order' => '50000'],
        ]);
        Voucher::query()->create([
            'tenant_id' => $this->tenant->id,
            'promo_id' => $promo->id,
            'code' => 'HEMAT10',
            'voucher_type' => Voucher::TYPE_GENERAL,
            'quota' => 5,
            'used_count' => 0,
            'is_active' => true,
        ]);

        $order = app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 10]],
            voucherCode: 'HEMAT10',
        );
        $this->assertSame('7000.00', $order->promo_discount);
        $this->assertSame('63000.00', $order->total);

        $edited = $this->edit($order, quantity: 8);
        $this->assertSame('56000.00', $edited->subtotal);
        $this->assertSame('5600.00', $edited->promo_discount);
        $this->assertSame('50400.00', $edited->total);

        // 5 kg = Rp35.000 falls below the Rp50.000 promo minimum.
        $this->expectException(DomainException::class);
        $this->edit($edited, quantity: 5);
    }

    public function test_edit_preserves_a_custom_due_date(): void
    {
        $order = app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 2]],
            dueAt: now()->addHours(3),
        );
        $customDueAt = $order->due_at->copy();

        $edited = $this->edit($order, quantity: 3);

        $this->assertTrue($edited->due_at->equalTo($customDueAt));
    }

    public function test_refunding_the_overpayment_after_editing_down_clears_the_receivable_not_revenue(): void
    {
        $cash = TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'cash')->firstOrFail();
        $order = $this->createOrder(quantity: 4, initialPayment: ['amount' => 28000, 'method' => $cash]);
        $edited = $this->edit($order, quantity: 1);
        $this->assertSame('-21000.00', $edited->balanceDue());

        $owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        $method = TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'cash')->firstOrFail();

        // Refund the Rp21.000 overpayment: the edit delta already reduced
        // revenue, so this refund must clear the customer credit on the
        // receivable instead of debiting sales returns (4060) again.
        app(RecordPayment::class)->handle(
            order: $edited,
            amount: 21000,
            method: $method,
            user: $owner,
            type: PaymentType::Refund,
        );

        $this->assertSame('0.00', $this->journalNetForAccount('1100'));
        $this->assertSame('-7000.00', $this->journalNetForAccount('4000'));
        $this->assertSame('0.00', $this->journalNetForAccount('4060'));

        // Refund the rest and cancel: cancellation must still book cleanly.
        app(RecordPayment::class)->handle(
            order: $edited->fresh(),
            amount: 7000,
            method: $method,
            user: $owner,
            type: PaymentType::Refund,
        );
        $manager = User::factory()->for($this->tenant)->withRole('branch_manager')->create();
        $manager->branches()->attach($this->branch);
        app(ChangeOrderStatus::class)->handle($edited->fresh(), OrderStatus::Cancelled, $manager);

        $this->assertSame(OrderStatus::Cancelled, $edited->fresh()->status);
        $this->assertSame('0.00', $this->journalNetForAccount('1100'));
        $this->assertSame('0.00', $this->journalNetForAccount('4000'));
        $this->assertSame('0.00', $this->journalNetForAccount('4060'));
    }

    public function test_edit_is_rejected_after_a_refund_was_recorded(): void
    {
        $cash = TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'cash')->firstOrFail();
        $order = $this->createOrder(quantity: 2, initialPayment: ['amount' => 14000, 'method' => $cash]);
        $owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        $method = TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'cash')->firstOrFail();
        app(RecordPayment::class)->handle(
            order: $order,
            amount: 7000,
            method: $method,
            user: $owner,
            type: PaymentType::Refund,
        );

        $this->expectException(DomainException::class);
        $this->edit($order->fresh(), quantity: 3);
    }

    public function test_edit_is_blocked_by_a_legacy_ambiguous_qris_attempt(): void
    {
        $order = $this->createOrder(quantity: 2);
        $method = TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'cash')->firstOrFail();
        OrderGatewayPaymentAttempt::query()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'order_id' => $order->id,
            'payment_method_id' => $method->id,
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'provider_reference' => 'uat052-legacy-'.Str::ulid(),
            'amount' => $order->balanceDue(),
            'currency' => 'IDR',
            'status' => OrderGatewayPaymentAttempt::STATUS_FAILED,
            'failure_reason' => 'QRIS transaction creation failed.',
            'payment_type' => 'qris',
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->expectException(DomainException::class);
        $this->edit($order, quantity: 3);
    }

    public function test_quantity_correction_still_works_when_the_original_service_was_deactivated(): void
    {
        $order = $this->createOrder(quantity: 2);
        $this->service->update(['is_active' => false]);

        $edited = $this->edit($order, quantity: 3);

        $this->assertSame('21000.00', $edited->total);
    }

    public function test_snapshot_trigger_rejects_combined_status_and_total_update(): void
    {
        $order = $this->createOrder(quantity: 2);

        $this->expectException(QueryException::class);

        DB::table('orders')
            ->where('id', $order->id)
            ->update(['status' => 'washing', 'total' => '1.00']);
    }

    public function test_reposting_an_earlier_refund_journal_keeps_the_same_split(): void
    {
        $cash = TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'cash')->firstOrFail();
        $order = $this->createOrder(quantity: 4, initialPayment: ['amount' => 28000, 'method' => $cash]);
        $edited = $this->edit($order, quantity: 1);

        $owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        $firstRefund = app(RecordPayment::class)->handle(
            order: $edited,
            amount: 21000,
            method: $cash,
            user: $owner,
            type: PaymentType::Refund,
        );
        app(RecordPayment::class)->handle(
            order: $edited->fresh(),
            amount: 7000,
            method: $cash,
            user: $owner,
            type: PaymentType::Refund,
        );

        // Idempotency retry / backfill repost of the first refund must
        // reproduce the stored journal instead of colliding with it.
        $journal = app(PostPaymentToAccounting::class)->handle($firstRefund);

        $this->assertSame('payment', $journal->reference_type);
        $this->assertSame('0.00', $this->journalNetForAccount('1100'));
        $this->assertSame('7000.00', $this->journalNetForAccount('4060'));
    }
}
