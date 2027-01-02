<?php

namespace Tests\Feature;

use App\Actions\Loyalty\RedeemCustomerReward;
use App\Actions\Orders\CreateOrder as CreateOrderAction;
use App\Actions\Orders\ManageOrderAdjustment;
use App\Enums\PaymentMethod;
use App\Filament\App\Pages\TukarPoin;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\OrderAdjustment;
use App\Models\Permission;
use App\Models\PointLog;
use App\Models\PointReward;
use App\Models\Promo;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Voucher;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PointRedemptionMenuTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private User $owner;

    private User $cashier;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'MAIN']);
        $this->owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        $this->cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $this->cashier->branches()->attach($this->branch);
        $this->service = Service::factory()->for($this->tenant)->create(['price' => 20000]);
    }

    private function grantRedeemPermission(string $role): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => 'loyalty.redeem'],
            ['name' => 'Tukar Poin Pelanggan', 'group' => 'Promosi'],
        );

        RolePermission::query()->firstOrCreate([
            'tenant_id' => $this->tenant->id,
            'role' => $role,
            'permission_id' => $permission->id,
        ]);
    }

    private function customer(int $points): Customer
    {
        return Customer::factory()->for($this->tenant)->create(['loyalty_points' => $points]);
    }

    private function reward(array $attributes = []): PointReward
    {
        return PointReward::query()->create(array_merge([
            'tenant_id' => $this->tenant->id,
            'reward_name' => 'Voucher Diskon Rp5.000',
            'points_required' => 50,
            'discount_amount' => 5000,
            'stock' => null,
            'is_active' => true,
        ], $attributes));
    }

    public function test_discount_reward_redemption_issues_customer_bound_voucher_and_debits_points_and_stock(): void
    {
        $this->grantRedeemPermission('cashier');
        $customer = $this->customer(120);
        $reward = $this->reward(['stock' => 3]);

        $this->actingAs($this->cashier);
        $result = app(RedeemCustomerReward::class)->handle($this->cashier, $customer->id, $reward->id);

        $voucher = $result['voucher'];
        $this->assertNotNull($voucher);
        $this->assertSame($customer->id, (int) $voucher->customer_id);
        $this->assertSame(Voucher::TYPE_GENERAL, $voucher->voucher_type);
        $this->assertSame(1, (int) $voucher->quota);
        $this->assertSame(0, (int) $voucher->used_count);
        $this->assertTrue($voucher->is_active);
        $this->assertMatchesRegularExpression('/^POIN-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $voucher->code);
        $this->assertTrue($voucher->expires_at->between(now()->addDays(29), now()->addDays(31)));

        $promo = $voucher->promo;
        $this->assertNotNull($promo);
        $this->assertSame(Promo::CATEGORY_POINT_REWARD, $promo->category);
        $this->assertSame(Promo::REWARD_FIXED, $promo->reward_type);
        $this->assertSame('5000.00', $promo->reward_value);
        $this->assertTrue($promo->is_active);

        $this->assertSame(70, (int) $customer->fresh()->loyalty_points);
        $this->assertSame('2.00', $reward->fresh()->stock);
        $this->assertSame(PointLog::TYPE_REDEEM, $result['point_log']->type);
        $this->assertSame(50, $result['point_log']->points);
        $this->assertStringContainsString($voucher->code, (string) $result['point_log']->description);

        // A second redemption issues a different code.
        $second = app(RedeemCustomerReward::class)->handle($this->cashier, $customer->id, $reward->id);
        $this->assertNotSame($voucher->code, $second['voucher']->code);
        $this->assertSame(20, (int) $customer->fresh()->loyalty_points);
    }

    public function test_item_reward_redemption_returns_no_voucher(): void
    {
        $customer = $this->customer(100);
        $reward = $this->reward(['reward_name' => 'Gratis Cuci 5 Kg', 'discount_amount' => 0, 'stock' => 2]);

        $this->actingAs($this->owner);
        $result = app(RedeemCustomerReward::class)->handle($this->owner, $customer->id, $reward->id);

        $this->assertNull($result['voucher']);
        $this->assertSame(50, (int) $customer->fresh()->loyalty_points);
        $this->assertSame('1.00', $reward->fresh()->stock);
        $this->assertDatabaseCount('vouchers', 0);
        $this->assertDatabaseCount('promos', 0);
    }

    public function test_redemption_requires_redeem_permission_and_an_allowed_role(): void
    {
        $customer = $this->customer(100);
        $reward = $this->reward();

        // Cashier without the loyalty.redeem grant (revoke the default).
        RolePermission::query()->where('tenant_id', $this->tenant->id)->where('role', 'cashier')
            ->whereHas('permission', fn ($query) => $query->where('slug', 'loyalty.redeem'))->delete();
        $this->actingAs($this->cashier);
        try {
            app(RedeemCustomerReward::class)->handle($this->cashier, $customer->id, $reward->id);
            $this->fail('Expected authorization rejection for cashier without loyalty.redeem.');
        } catch (AuthorizationException) {
            $this->assertSame(100, (int) $customer->fresh()->loyalty_points);
        }

        // Operator stays rejected even with the grant: redemption is a
        // cashier/manager/owner counter action.
        $this->grantRedeemPermission('operator');
        $operator = User::factory()->for($this->tenant)->withRole('operator')->create();
        $this->actingAs($operator);
        try {
            app(RedeemCustomerReward::class)->handle($operator, $customer->id, $reward->id);
            $this->fail('Expected authorization rejection for operator.');
        } catch (AuthorizationException) {
            $this->assertSame(100, (int) $customer->fresh()->loyalty_points);
        }

        $this->assertDatabaseCount('vouchers', 0);
        $this->assertDatabaseCount('point_logs', 0);
    }

    public function test_point_voucher_applies_in_pos_for_the_owning_customer_only(): void
    {
        $this->grantRedeemPermission('cashier');
        $customer = $this->customer(50);
        $other = $this->customer(0);
        $reward = $this->reward();

        $this->actingAs($this->cashier);
        $voucher = app(RedeemCustomerReward::class)->handle($this->cashier, $customer->id, $reward->id)['voucher'];
        $this->assertSame(0, (int) $customer->fresh()->loyalty_points);

        // Another customer cannot spend someone else's point voucher.
        try {
            app(CreateOrderAction::class)->handle(
                branch: $this->branch,
                user: $this->cashier,
                customerId: $other->id,
                items: [['service_id' => $this->service->id, 'quantity' => 1]],
                voucherCode: $voucher->code,
            );
            $this->fail('Expected customer-bound voucher rejection.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('hanya dapat digunakan oleh pelanggan yang menukarkan poin', $exception->getMessage());
        }
        $this->assertSame(0, (int) $voucher->fresh()->used_count);
        $this->assertDatabaseCount('orders', 0);

        // The owning customer checks out with it like a normal voucher.
        $order = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
            voucherCode: strtolower($voucher->code),
        );

        $this->assertSame('5000.00', $order->promo_discount);
        $this->assertSame('15000.00', $order->total);
        $this->assertSame($voucher->code, $order->voucher_code_snapshot);
        $this->assertSame(1, (int) $voucher->fresh()->used_count);
        // Points were already debited at redemption, not at checkout.
        $this->assertSame(0, (int) $customer->fresh()->loyalty_points);
        $this->assertSame(0, (int) $order->points_redeemed);

        // Quota is one: a second checkout with the same code is rejected.
        try {
            app(CreateOrderAction::class)->handle(
                branch: $this->branch,
                user: $this->cashier,
                customerId: $customer->id,
                items: [['service_id' => $this->service->id, 'quantity' => 1]],
                voucherCode: $voucher->code,
            );
            $this->fail('Expected exhausted quota rejection.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('Kuota voucher sudah habis', $exception->getMessage());
        }
    }

    public function test_general_voucher_without_customer_still_applies_for_any_customer(): void
    {
        $customer = $this->customer(0);
        $promo = Promo::query()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Promo Umum',
            'category' => Promo::CATEGORY_GENERAL,
            'reward_type' => Promo::REWARD_FIXED,
            'reward_value' => 3000,
            'is_active' => true,
        ]);
        Voucher::query()->create([
            'tenant_id' => $this->tenant->id,
            'promo_id' => $promo->id,
            'code' => 'UMUM3000',
            'voucher_type' => Voucher::TYPE_GENERAL,
            'quota' => null,
            'used_count' => 0,
            'is_active' => true,
        ]);

        $order = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
            voucherCode: 'UMUM3000',
        );

        $this->assertSame('3000.00', $order->promo_discount);
        $this->assertSame('17000.00', $order->total);
    }

    public function test_expired_point_voucher_is_rejected_and_points_are_not_restored(): void
    {
        $customer = $this->customer(50);
        $reward = $this->reward();

        $this->actingAs($this->owner);
        $voucher = app(RedeemCustomerReward::class)->handle($this->owner, $customer->id, $reward->id)['voucher'];
        $voucher->forceFill(['expires_at' => now()->subMinute()])->save();
        $voucher->promo->forceFill(['end_at' => now()->subMinute()])->save();
        $this->actingAs($this->cashier);

        try {
            app(CreateOrderAction::class)->handle(
                branch: $this->branch,
                user: $this->cashier,
                customerId: $customer->id,
                items: [['service_id' => $this->service->id, 'quantity' => 1]],
                voucherCode: $voucher->code,
            );
            $this->fail('Expected expired voucher rejection.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('kedaluwarsa', $exception->getMessage());
        }

        $this->assertSame(0, (int) $customer->fresh()->loyalty_points);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_full_refund_of_point_voucher_order_restores_neither_quota_nor_points(): void
    {
        $customer = $this->customer(50);
        $reward = $this->reward();

        $this->actingAs($this->owner);
        $voucher = app(RedeemCustomerReward::class)->handle($this->owner, $customer->id, $reward->id)['voucher'];
        $this->actingAs($this->cashier);

        $order = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $this->cashier,
            customerId: $customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
            voucherCode: $voucher->code,
            initialPayment: ['amount' => 15000, 'method' => PaymentMethod::Cash],
        );

        $action = app(ManageOrderAdjustment::class);
        $adjustment = $action->request($order->fresh(), OrderAdjustment::TYPE_REFUND, '15000', 'Refund penuh voucher poin', $this->cashier);
        $this->actingAs($this->owner);
        $approved = $action->approve($adjustment, '15000', $this->owner);
        $action->markPaid($approved, $this->owner, PaymentMethod::Cash);

        // Existing risk handling: consumed voucher quota is not restored
        // and redeemed points do not come back automatically.
        $this->assertSame(1, (int) $voucher->fresh()->used_count);
        $this->assertSame(0, (int) $customer->fresh()->loyalty_points);
        $this->assertSame(0, PointLog::query()->where('type', PointLog::TYPE_REVERSAL)->count());
    }

    public function test_tukar_poin_page_access_and_redemption_flow(): void
    {
        $customer = $this->customer(80);
        $reward = $this->reward();

        // Cashier without the grant cannot open the menu (revoke default).
        RolePermission::query()->where('tenant_id', $this->tenant->id)->where('role', 'cashier')
            ->whereHas('permission', fn ($query) => $query->where('slug', 'loyalty.redeem'))->delete();
        $this->actingAs($this->cashier);
        $this->assertFalse(TukarPoin::canAccess());

        $this->grantRedeemPermission('cashier');
        $this->assertTrue(TukarPoin::canAccess());

        $operator = User::factory()->for($this->tenant)->withRole('operator')->create();
        $this->actingAs($operator);
        $this->assertFalse(TukarPoin::canAccess());

        $this->actingAs($this->owner);
        $this->assertTrue(TukarPoin::canAccess());
        $this->assertSame('Pelanggan & CRM', TukarPoin::getNavigationGroup());
        $this->assertSame('Tukar Poin', TukarPoin::getNavigationLabel());

        $this->actingAs($this->cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);

        $component = Livewire::test(TukarPoin::class)
            ->set('customerId', $customer->id)
            ->set('pointRewardId', $reward->id)
            ->call('redeem');

        $component->assertSet('lastVoucherCode', fn (?string $code): bool => $code !== null
            && preg_match('/^POIN-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $code) === 1);
        $component->assertSee($component->get('lastVoucherCode'));
        $this->assertSame(30, (int) $customer->fresh()->loyalty_points);
        $this->assertDatabaseHas('vouchers', [
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
            'code' => $component->get('lastVoucherCode'),
        ]);
    }

    public function test_tukar_poin_confirmation_uses_filament_modal_not_native_confirm(): void
    {
        $customer = $this->customer(80);
        $reward = $this->reward();

        $blade = file_get_contents(resource_path('views/filament/app/pages/tukar-poin.blade.php'));
        $this->assertStringNotContainsString('wire:confirm', $blade);

        $this->grantRedeemPermission('cashier');
        $this->actingAs($this->cashier);
        Filament::setCurrentPanel('app');
        Filament::setTenant($this->branch);

        $component = Livewire::test(TukarPoin::class)
            ->set('customerId', $customer->id)
            ->set('pointRewardId', $reward->id)
            ->mountAction('redeem')
            ->assertActionMounted('redeem');

        $mountedAction = $component->instance()->getMountedAction();
        $this->assertSame('Konfirmasi Tukar Poin', $mountedAction->getModalHeading());
        $this->assertStringContainsString($customer->name, $mountedAction->getModalDescription());
        $this->assertStringContainsString('50 poin', $mountedAction->getModalDescription());
        $this->assertStringContainsString($reward->reward_name, $mountedAction->getModalDescription());

        // Mounting the confirmation must not redeem anything yet.
        $this->assertSame(80, (int) $customer->fresh()->loyalty_points);
        $this->assertSame(0, Voucher::query()->count());

        $component->callMountedAction();

        $component->assertSet('lastVoucherCode', fn (?string $code): bool => $code !== null
            && preg_match('/^POIN-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $code) === 1);
        $this->assertSame(30, (int) $customer->fresh()->loyalty_points);
    }
}
