<?php

namespace Tests\Feature;

use App\Actions\Loyalty\RedeemCustomerReward;
use App\Actions\Orders\ChangeOrderStatus;
use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\ManageOrderAdjustment;
use App\Actions\Payroll\CreatePayroll;
use App\Filament\App\Resources\Vouchers\Pages\CreateVoucher;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Branch;
use App\Models\CommissionLog;
use App\Models\Customer;
use App\Models\LoyaltyPointRule;
use App\Models\Order;
use App\Models\OrderAdjustment;
use App\Models\PointLog;
use App\Models\PointReward;
use App\Models\ProductionLog;
use App\Models\Promo;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Voucher;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RefundReversalTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private User $owner;

    private User $cashier;

    private User $worker;

    private Customer $customer;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'MAIN']);
        $this->owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        $this->cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $this->cashier->branches()->attach($this->branch);
        $this->worker = User::factory()->for($this->tenant)->withRole('operator')->create([
            'monthly_base_salary' => '3000000.00',
        ]);
        $this->worker->branches()->attach($this->branch);
        $this->customer = Customer::factory()->for($this->tenant)->create();
        $this->service = Service::factory()->for($this->tenant)->create([
            'price' => 10000,
            'commission_method' => 'fixed',
            'commission_value' => 1000,
        ]);
    }

    public function test_full_refund_cancels_unpaid_commission_and_payroll_excludes_it(): void
    {
        $order = $this->createCompletedPaidOrder();
        $commission = CommissionLog::query()->where('order_id', $order->id)->sole();
        $this->assertSame('2000.00', $commission->amount);
        $this->assertSame(CommissionLog::STATUS_EARNED, $commission->status);

        $this->refund($order, '20000');

        $commission->refresh();
        // Audit trail stays: the original entry remains, marked cancelled.
        $this->assertSame('2000.00', $commission->amount);
        $this->assertSame(CommissionLog::STATUS_CANCELLED, $commission->status);
        $this->assertNotNull($commission->cancelled_at);

        $payroll = app(CreatePayroll::class)->handle(
            $this->owner,
            (int) $this->worker->getKey(),
            now()->format('Y-m'),
        );
        $this->assertSame('0.00', $payroll->commission_total);
        $this->assertSame('3000000.00', $payroll->net_salary);
    }

    public function test_partial_refund_does_not_cancel_commission_until_fully_refunded(): void
    {
        $order = $this->createCompletedPaidOrder();

        $this->refund($order, '5000');
        $this->assertSame(
            CommissionLog::STATUS_EARNED,
            CommissionLog::query()->where('order_id', $order->id)->sole()->status,
        );

        $this->refund($order, '15000');
        $this->assertSame(
            CommissionLog::STATUS_CANCELLED,
            CommissionLog::query()->where('order_id', $order->id)->sole()->status,
        );
    }

    public function test_full_refund_adjusts_draft_payroll_that_already_includes_the_commission(): void
    {
        $order = $this->createCompletedPaidOrder();

        $payroll = app(CreatePayroll::class)->handle(
            $this->owner,
            (int) $this->worker->getKey(),
            now()->format('Y-m'),
        );
        $this->assertSame('2000.00', $payroll->commission_total);
        $this->assertSame('3002000.00', $payroll->net_salary);
        $this->assertSame(
            $payroll->id,
            CommissionLog::query()->where('order_id', $order->id)->sole()->payroll_id,
        );

        $this->refund($order, '20000');

        $payroll->refresh();
        $this->assertSame('0.00', $payroll->commission_total);
        $this->assertSame('3000000.00', $payroll->net_salary);
        $this->assertSame(
            CommissionLog::STATUS_CANCELLED,
            CommissionLog::query()->where('order_id', $order->id)->sole()->status,
        );
    }

    public function test_full_refund_does_not_cancel_commission_already_paid_through_payroll(): void
    {
        $order = $this->createCompletedPaidOrder();

        $payroll = app(CreatePayroll::class)->handle(
            $this->owner,
            (int) $this->worker->getKey(),
            now()->format('Y-m'),
        );
        $payroll->forceFill(['status' => 'paid', 'paid_at' => now()])->save();

        $this->refund($order, '20000');

        $this->assertSame(
            CommissionLog::STATUS_EARNED,
            CommissionLog::query()->where('order_id', $order->id)->sole()->status,
        );
        $this->assertSame('2000.00', $payroll->fresh()->commission_total);
    }

public function test_commission_reversal_on_refund_defaults_to_on(): void
    {
        // Legacy tenants without the setting keep the reversal behaviour.
        $this->assertTrue($this->tenant->reversesCommissionOnRefund());
    }

    public function test_full_refund_keeps_commission_when_tenant_disabled_reversal(): void
    {
        $this->tenant->updateGeneralSettings(['reverse_commission_on_refund' => false]);
        $order = $this->createCompletedPaidOrder();

        $payroll = app(CreatePayroll::class)->handle(
            $this->owner,
            (int) $this->worker->getKey(),
            now()->format('Y-m'),
        );
        $this->assertSame('2000.00', $payroll->commission_total);

        $this->refund($order, '20000');

        // Toggle OFF: commission stays earned and the draft payroll that
        // already includes it is not adjusted.
        $commission = CommissionLog::query()->where('order_id', $order->id)->sole();
        $this->assertSame(CommissionLog::STATUS_EARNED, $commission->status);
        $this->assertNull($commission->cancelled_at);
        $payroll->refresh();
        $this->assertSame('2000.00', $payroll->commission_total);
        $this->assertSame('3002000.00', $payroll->net_salary);
    }

    public function test_commission_is_still_awarded_after_refund_when_reversal_disabled(): void
    {
        $this->tenant->updateGeneralSettings(['reverse_commission_on_refund' => false]);
        $order = app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 2]],
            initialPayment: ['amount' => 20000, 'method' => PaymentMethod::Cash],
        );
        ProductionLog::factory()->forOrder($order)->forWorker($this->worker)->create([
            'stage' => 'washer',
            'finished_at' => now(),
        ]);

        $this->refund($order, '20000');

        app(ChangeOrderStatus::class)->handle($order->fresh(), OrderStatus::Ready, $this->cashier);
        app(ChangeOrderStatus::class)->handle($order->fresh(), OrderStatus::Completed, $this->cashier);

        $this->assertSame(
            CommissionLog::STATUS_EARNED,
            CommissionLog::query()->where('order_id', $order->id)->sole()->status,
        );
    }

    public function test_full_refund_does_not_restore_voucher_quota(): void
    {
        [$order, $voucher] = $this->createPaidOrderWithVoucher();
        $this->assertSame(1, $voucher->fresh()->used_count);
        $this->assertSame(0, $voucher->fresh()->remainingQuota());

        $this->refund($order, '9000');
        $this->assertSame(1, $voucher->fresh()->used_count);

        // Revised UAT-093 decision: voucher quota is NOT restored on a
        // full refund; the consumed quota is the customer's risk.
        $this->refund($order, '9000');
        $this->assertSame(1, $voucher->fresh()->used_count);
        $this->assertSame(0, $voucher->fresh()->remainingQuota());
    }

    public function test_voucher_form_states_quota_is_not_restored_on_refund(): void
    {
        $this->actingAs($this->owner);
        Filament::setCurrentPanel('owner');
        Filament::setTenant($this->tenant);

        Livewire::test(CreateVoucher::class)
            ->assertSee('Kuota voucher tidak kembali bila order direfund');
    }

    public function test_points_earned_on_completion_are_withdrawn_on_full_refund(): void
    {
        $this->createPointRule();
        $order = $this->createCompletedPaidOrder();

        // Earn is recorded when the paid order completes (UAT-025 leg).
        $this->assertSame(2, (int) $this->customer->fresh()->loyalty_points);
        $this->assertDatabaseHas('point_logs', [
            'transaction_id' => $order->id, 'type' => PointLog::TYPE_EARN, 'points' => 2,
        ]);
        $this->assertDatabaseHas('loyalty_point_lots', [
            'transaction_id' => $order->id, 'points_remaining' => 2,
        ]);

        $this->refund($order, '5000');
        $this->assertSame(2, (int) $this->customer->fresh()->loyalty_points);

        $this->refund($order, '15000');
        $this->assertSame(0, (int) $this->customer->fresh()->loyalty_points);
        $this->assertDatabaseHas('point_logs', [
            'transaction_id' => $order->id, 'type' => PointLog::TYPE_REVERSAL, 'points' => 2,
        ]);
        $this->assertDatabaseHas('loyalty_point_lots', [
            'transaction_id' => $order->id, 'points_remaining' => 0,
        ]);

        // Expiry after reversal must not subtract the same points twice.
        $this->travel(31)->days();
        $this->artisan('loyalty:expire-points')->assertExitCode(0);
        $this->assertSame(0, (int) $this->customer->fresh()->loyalty_points);
    }

    public function test_points_already_redeemed_still_come_back_as_negative_balance_on_full_refund(): void
    {
        $this->createPointRule();
        $order = $this->createCompletedPaidOrder();
        $this->assertSame(2, (int) $this->customer->fresh()->loyalty_points);

        $reward = PointReward::query()->create([
            'tenant_id' => $this->tenant->id,
            'reward_name' => 'Gratis Cuci',
            'points_required' => 2,
            'stock' => null,
            'is_active' => true,
        ]);
        $this->actingAs($this->owner);
        app(RedeemCustomerReward::class)->handle($this->owner, $this->customer->id, $reward->id);
        $this->assertSame(0, (int) $this->customer->fresh()->loyalty_points);
        auth()->logout();

        $this->refund($order, '20000');

        // The redeemed benefit is not free: balance goes negative so the
        // same points cannot be redeemed twice.
        $this->assertSame(-2, (int) $this->customer->fresh()->loyalty_points);
        $this->assertDatabaseHas('point_logs', [
            'transaction_id' => $order->id, 'type' => PointLog::TYPE_REVERSAL, 'points' => 2,
        ]);
        $this->assertDatabaseHas('loyalty_point_lots', [
            'transaction_id' => $order->id, 'points_remaining' => 0,
        ]);
    }

    public function test_no_commission_or_points_are_awarded_after_a_full_refund(): void
    {
        $this->createPointRule();
        $order = app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 2]],
            initialPayment: ['amount' => 20000, 'method' => PaymentMethod::Cash],
        );
        ProductionLog::factory()->forOrder($order)->forWorker($this->worker)->create([
            'stage' => 'washer',
            'finished_at' => now(),
        ]);

        $this->refund($order, '20000');

        app(ChangeOrderStatus::class)->handle($order->fresh(), OrderStatus::Ready, $this->cashier);
        app(ChangeOrderStatus::class)->handle($order->fresh(), OrderStatus::Completed, $this->cashier);

        $this->assertSame(0, CommissionLog::query()->where('order_id', $order->id)->count());
        $this->assertSame(0, (int) $this->customer->fresh()->loyalty_points);
        $this->assertSame(0, PointLog::query()->where('transaction_id', $order->id)->count());
    }

    public function test_cancelling_commission_keeps_draft_payroll_net_non_negative(): void
    {
        $order = $this->createCompletedPaidOrder();
        $payroll = app(CreatePayroll::class)->handle(
            $this->owner,
            (int) $this->worker->getKey(),
            now()->format('Y-m'),
        );
        // Simulate a loan deduction that consumed base salary + commission.
        $payroll->forceFill([
            'loan_deduction' => '3002000.00',
            'net_salary' => '0.00',
        ])->save();

        $this->refund($order, '20000');

        $payroll->refresh();
        $this->assertSame('0.00', $payroll->commission_total);
        $this->assertSame('3000000.00', $payroll->loan_deduction);
        $this->assertSame('0.00', $payroll->net_salary);
    }

    public function test_cancelling_an_unpaid_ready_order_cancels_its_unpaid_commission(): void
    {
        // Commission is awarded at Ready, before payment. Cancelling the
        // unpaid order afterwards must not leave payable commission for
        // an order that will never be completed or paid.
        $order = $this->createReadyUnpaidOrder();
        $commission = CommissionLog::query()->where('order_id', $order->id)->sole();
        $this->assertSame(CommissionLog::STATUS_EARNED, $commission->status);

        app(ChangeOrderStatus::class)->handle(
            $order->fresh(),
            OrderStatus::Cancelled,
            $this->owner,
            note: 'Pelanggan tidak mengambil cucian.',
        );

        $commission->refresh();
        $this->assertSame(CommissionLog::STATUS_CANCELLED, $commission->status);
        $this->assertNotNull($commission->cancelled_at);

        $payroll = app(CreatePayroll::class)->handle(
            $this->owner,
            (int) $this->worker->getKey(),
            now()->format('Y-m'),
        );
        $this->assertSame('0.00', $payroll->commission_total);
    }

    public function test_cancelling_adjusts_draft_payroll_that_already_includes_the_commission(): void
    {
        $order = $this->createReadyUnpaidOrder();
        $payroll = app(CreatePayroll::class)->handle(
            $this->owner,
            (int) $this->worker->getKey(),
            now()->format('Y-m'),
        );
        $this->assertSame('2000.00', $payroll->commission_total);

        app(ChangeOrderStatus::class)->handle(
            $order->fresh(),
            OrderStatus::Cancelled,
            $this->owner,
            note: 'Pelanggan tidak mengambil cucian.',
        );

        $payroll->refresh();
        $this->assertSame('0.00', $payroll->commission_total);
        $this->assertSame('3000000.00', $payroll->net_salary);
    }

    public function test_cancelling_keeps_commission_when_tenant_disabled_reversal(): void
    {
        // Same tenant toggle as the refund path: owners who still want to
        // pay commission on cancelled orders can turn reversal off.
        $this->tenant->updateGeneralSettings(['reverse_commission_on_refund' => false]);
        $order = $this->createReadyUnpaidOrder();

        app(ChangeOrderStatus::class)->handle(
            $order->fresh(),
            OrderStatus::Cancelled,
            $this->owner,
            note: 'Pelanggan tidak mengambil cucian.',
        );

        $commission = CommissionLog::query()->where('order_id', $order->id)->sole();
        $this->assertSame(CommissionLog::STATUS_EARNED, $commission->status);
        $this->assertNull($commission->cancelled_at);
    }

    private function createReadyUnpaidOrder(): Order
    {
        $order = app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 2]],
        );

        ProductionLog::factory()->forOrder($order)->forWorker($this->worker)->create([
            'stage' => 'washer',
            'finished_at' => now(),
        ]);

        app(ChangeOrderStatus::class)->handle($order->fresh(), OrderStatus::Ready, $this->cashier);

        return $order->fresh();
    }

    private function createPointRule(): LoyaltyPointRule
    {
        return LoyaltyPointRule::query()->create([
            'tenant_id' => $this->tenant->id,
            'branch_id' => $this->branch->id,
            'name' => 'Program Refund',
            'target_type' => LoyaltyPointRule::TARGET_ALL_CUSTOMERS,
            'member_tier_id' => null,
            'amount_step' => 10000,
            'points_per_step' => 1,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(30),
            'is_active' => true,
        ]);
    }

    private function createPaidOrderWithVoucher(): array
    {
        $promo = Promo::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Promo Refund',
            'category' => Promo::CATEGORY_GENERAL,
            'reward_type' => Promo::REWARD_PERCENT,
            'reward_value' => 10,
            'is_active' => true,
            'rules' => ['minimum_order' => '0'],
        ]);
        $voucher = Voucher::query()->create([
            'tenant_id' => $this->tenant->id,
            'promo_id' => $promo->id,
            'code' => 'REFUND10',
            'voucher_type' => Voucher::TYPE_GENERAL,
            'quota' => 1,
            'used_count' => 0,
            'is_active' => true,
        ]);

        $order = app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 2]],
            voucherCode: 'REFUND10',
            initialPayment: ['amount' => 18000, 'method' => PaymentMethod::Cash],
        );

        return [$order->fresh(), $voucher];
    }

    private function createCompletedPaidOrder(): Order
    {
        $order = app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 2]],
            initialPayment: ['amount' => 20000, 'method' => PaymentMethod::Cash],
        );

        ProductionLog::factory()->forOrder($order)->forWorker($this->worker)->create([
            'stage' => 'washer',
            'finished_at' => now(),
        ]);

        app(ChangeOrderStatus::class)->handle($order->fresh(), OrderStatus::Ready, $this->cashier);
        app(ChangeOrderStatus::class)->handle($order->fresh(), OrderStatus::Completed, $this->cashier);

        return $order->fresh();
    }

    private function refund(Order $order, string $amount): void
    {
        $action = app(ManageOrderAdjustment::class);
        $adjustment = $action->request(
            $order->fresh(), OrderAdjustment::TYPE_REFUND, $amount, 'Refund penuh UAT-093', $this->cashier,
        );
        $approved = $action->approve($adjustment, $amount, $this->owner);
        $action->markPaid($approved, $this->owner, PaymentMethod::Cash);
    }
}
