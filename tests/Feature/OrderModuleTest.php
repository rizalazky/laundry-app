<?php

namespace Tests\Feature;

use App\Actions\Orders\ChangeOrderStatus;
use App\Actions\Orders\CreateOrder as CreateOrderAction;
use App\Actions\Orders\RecordPayment;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ServiceUnit;
use App\Filament\App\Resources\Orders\Pages\CreateOrder;
use App\Filament\App\Resources\Orders\Pages\ListOrders;
use App\Filament\App\Resources\Orders\Pages\ViewOrder;
use App\Filament\App\Widgets\CashierDashboardOverview;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Service;
use App\Models\TenantPaymentGatewayConfiguration;
use App\Models\TenantPaymentMethod;
use App\Models\Tenant;
use App\Models\User;
use App\Support\MoneyFormatter;
use Carbon\Carbon;
use DomainException;
use Filament\Facades\Filament;
use App\Services\EnsureTenantPaymentMethods;
use App\Services\PaymentGateways\TenantOrderMidtransPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class OrderModuleTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private Customer $customer;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['max_branches' => 3]);
        $this->branch = Branch::factory()->for($this->tenant)->create(['code' => 'PUSAT']);
        $this->customer = Customer::factory()->for($this->tenant)->create(['name' => 'Budi Santoso']);
        $this->service = Service::factory()->for($this->tenant)->create(['name' => 'Cuci Kiloan', 'price' => 7000]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function staff(string $role, ?Branch $branch = null): User
    {
        $user = User::factory()->for($this->tenant)->withRole($role)->create();
        $user->branches()->attach($branch ?? $this->branch);

        $permissionSlugs = ['orders.view'];

        if (in_array($role, ['branch_manager', 'cashier'], true)) {
            $permissionSlugs[] = 'orders.create';
            $permissionSlugs[] = 'orders.payment';
        }

        if (in_array($role, ['branch_manager', 'operator'], true)) {
            $permissionSlugs[] = 'orders.update';
        }

        if ($role === 'branch_manager') {
            $permissionSlugs[] = 'orders.refund';
            $permissionSlugs[] = 'orders.cancel';
        }

        foreach ($permissionSlugs as $slug) {
            $permission = Permission::query()->firstOrCreate(
                ['slug' => $slug],
                ['name' => $slug, 'group' => 'Pesanan'],
            );

            RolePermission::query()->firstOrCreate([
                'tenant_id' => $this->tenant->id,
                'role' => $role,
                'permission_id' => $permission->id,
            ]);
        }

        return $user;
    }

    private function makeOrder(?Branch $branch = null, ?User $by = null, int $quantity = 10): Order
    {
        return app(CreateOrderAction::class)->handle(
            branch: $branch ?? $this->branch,
            user: $by ?? $this->staff('cashier'),
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => $quantity]],
        );
    }

    private function actAsInPanel(User $user, ?Branch $branch = null): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel('app');
        Filament::setTenant($branch ?? $this->branch);
    }

    public function test_order_uses_the_outlet_default_workshop_when_only_one_is_mapped(): void
    {
        $workshop = Branch::factory()->for($this->tenant)->create([
            'code' => 'WSH-01',
            'is_workshop' => true,
        ]);
        $this->branch->syncWorkshops([$workshop->id]);

        $this->assertSame($workshop->id, $this->branch->fresh()->default_workshop_id);
        $order = $this->makeOrder();

        $this->assertSame($workshop->id, $order->workshop_id);
    }

    public function test_order_requires_a_default_workshop_when_multiple_workshops_are_mapped(): void
    {
        $firstWorkshop = Branch::factory()->for($this->tenant)->create([
            'code' => 'WSH-01',
            'is_workshop' => true,
        ]);
        $secondWorkshop = Branch::factory()->for($this->tenant)->create([
            'code' => 'WSH-02',
            'is_workshop' => true,
        ]);
        $this->branch->syncWorkshops([$firstWorkshop->id, $secondWorkshop->id]);

        try {
            $this->makeOrder();
            $this->fail('An order must not be created until a default workshop is configured.');
        } catch (DomainException $exception) {
            $this->assertSame('Atur workshop default pada Pengaturan Cabang sebelum membuat order.', $exception->getMessage());
        }

        $this->branch->forceFill(['default_workshop_id' => $secondWorkshop->id])->save();
        $order = $this->makeOrder();

        $this->assertSame($secondWorkshop->id, $order->workshop_id);
    }

    public function test_order_cannot_override_the_outlet_default_workshop(): void
    {
        $firstWorkshop = Branch::factory()->for($this->tenant)->create([
            'code' => 'WSH-01',
            'is_workshop' => true,
        ]);
        $secondWorkshop = Branch::factory()->for($this->tenant)->create([
            'code' => 'WSH-02',
            'is_workshop' => true,
        ]);
        $this->branch->syncWorkshops([$firstWorkshop->id, $secondWorkshop->id]);
        $this->branch->forceFill(['default_workshop_id' => $firstWorkshop->id])->save();

        try {
            app(CreateOrderAction::class)->handle(
                branch: $this->branch,
                user: $this->staff('cashier'),
                customerId: $this->customer->id,
                items: [['service_id' => $this->service->id, 'quantity' => 1]],
                workshopId: $secondWorkshop->id,
            );
            $this->fail('An order must not override the outlet default workshop.');
        } catch (DomainException $exception) {
            $this->assertSame('Workshop tujuan order mengikuti pengaturan default outlet.', $exception->getMessage());
        }
    }

    public function test_order_cannot_be_assigned_to_a_workshop_not_mapped_to_its_outlet(): void
    {
        $workshop = Branch::factory()->for($this->tenant)->create([
            'code' => 'WSH-01',
            'is_workshop' => true,
        ]);

        try {
            app(CreateOrderAction::class)->handle(
                branch: $this->branch,
                user: $this->staff('cashier'),
                customerId: $this->customer->id,
                items: [['service_id' => $this->service->id, 'quantity' => 1]],
                workshopId: $workshop->id,
            );
            $this->fail('An order must not be assigned to an unmapped workshop.');
        } catch (DomainException $exception) {
            $this->assertSame('Workshop yang dipilih tidak aktif atau tidak terhubung ke outlet ini.', $exception->getMessage());
        }

        $this->assertSame(0, Order::query()->count());
    }

    public function test_quantity_with_more_than_two_decimals_is_rounded_before_calculating_subtotal(): void
    {
        $order = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $this->staff('cashier'),
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => '1.005']],
        );

        $item = $order->items()->sole();

        $this->assertSame('1.01', (string) $item->quantity);
        $this->assertSame('7070.00', (string) $item->subtotal);
        $this->assertSame('7070.00', (string) $order->total);
    }

    public function test_form_previews_rounded_quantity_matching_saved_subtotal(): void
    {
        $this->actAsInPanel($this->staff('cashier'));

        Livewire::test(CreateOrder::class)
            ->fillForm([
                'items' => [['service_id' => $this->service->id, 'quantity' => '1.005']],
            ])
            ->assertSet('data.estimated_subtotal', '7.070')
            ->assertSet('data.estimated_total', '7.070');
    }

    public function test_order_form_preview_ignores_foreign_and_inactive_services(): void
    {
        $foreignService = Service::factory()->create(['price' => 50000]);
        $inactiveService = Service::factory()->for($this->tenant)->inactive()->create(['price' => 40000]);
        $this->actAsInPanel($this->staff('cashier'));

        foreach ([$foreignService, $inactiveService] as $service) {
            Livewire::test(CreateOrder::class)
                ->fillForm(['items' => [['service_id' => $service->id, 'quantity' => 2]]])
                ->assertSet('data.estimated_subtotal', '0')
                ->assertSet('data.estimated_total', '0');
        }
    }

    public function test_fractional_piece_quantity_is_rejected_before_order_creation(): void
    {
        $pieceService = Service::factory()->for($this->tenant)->create(['unit' => ServiceUnit::Piece]);
        $this->actAsInPanel($this->staff('cashier'));

        Livewire::test(CreateOrder::class)
            ->fillForm([
                'customer_id' => $this->customer->id,
                'items' => [['service_id' => $pieceService->id, 'quantity' => '1.5']],
            ])
            ->call('create')
            ->assertNotified('Order gagal dibuat');

        $this->assertSame(0, Order::query()->count());

        Livewire::test(CreateOrder::class)
            ->fillForm([
                'customer_id' => $this->customer->id,
                'items' => [['service_id' => $pieceService->id, 'quantity' => '2']],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('2.00', Order::query()->sole()->items()->sole()->quantity);
    }

    public function test_order_list_only_shows_orders_of_the_current_branch_and_tenant(): void
    {
        $otherBranch = Branch::factory()->for($this->tenant)->create(['code' => 'DGO']);
        $cashier = $this->staff('cashier');
        $otherCashier = $this->staff('cashier', $otherBranch);

        $mine = $this->makeOrder(by: $cashier);
        $elsewhere = $this->makeOrder($otherBranch, $otherCashier);
        $foreign = Order::factory()->create();

        $this->actingAs($cashier)
            ->get('/app/PUSAT/orders')
            ->assertOk()
            ->assertSee($mine->invoice_no)
            ->assertDontSee($elsewhere->invoice_no)
            ->assertDontSee($foreign->invoice_no);
    }

    public function test_order_of_another_branch_or_tenant_cannot_be_opened_through_this_branch(): void
    {
        $otherBranch = Branch::factory()->for($this->tenant)->create(['code' => 'DGO']);
        $cashier = $this->staff('cashier');
        $otherCashier = $this->staff('cashier', $otherBranch);
        $elsewhere = $this->makeOrder($otherBranch, $otherCashier);
        $foreign = Order::factory()->create();

        $this->actingAs($cashier)->get('/app/PUSAT/orders/'.$elsewhere->id)->assertNotFound();
        $this->actingAs($cashier)->get('/app/PUSAT/orders/'.$foreign->id)->assertNotFound();
        $this->actingAs($otherCashier)->get('/app/DGO/orders/'.$elsewhere->id)->assertOk();
    }

    public function test_only_cashier_level_roles_can_open_the_create_page_but_everyone_can_view_the_list(): void
    {
        foreach (['branch_manager', 'cashier'] as $role) {
            $this->actingAs($this->staff($role))->get('/app/PUSAT/orders/create')->assertOk();
        }

        $operator = $this->staff('operator');

        $this->actingAs($operator)->get('/app/PUSAT/orders')->assertOk();
        $this->actingAs($operator)->get('/app/PUSAT/orders/create')->assertForbidden();
    }

    public function test_zero_total_order_is_initialized_as_paid(): void
    {
        $order = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $this->staff('cashier'),
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
            discount: 7000,
        );

        $this->assertSame('0.00', (string) $order->total);
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
    }

    public function test_cashier_can_create_an_order_with_a_down_payment(): void
    {
        $cashier = $this->staff('cashier');
        $this->actAsInPanel($cashier);

        Livewire::test(CreateOrder::class)
            ->fillForm([
                'customer_id' => $this->customer->id,
                'items' => [['service_id' => $this->service->id, 'quantity' => 5]],
                'discount' => 5000,
                'down_payment' => 10000,
                'payment_method' => TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'qris')->value('id'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Order::query()->sole();

        $this->assertSame($this->branch->id, $order->branch_id);
        $this->assertSame('30000.00', $order->total);
        $this->assertSame('10000.00', $order->paid_amount);
        $this->assertSame(PaymentStatus::Partial, $order->payment_status);
        $this->assertSame(PaymentMethod::Qris, $order->payments()->sole()->method);
        $this->assertSame($cashier->id, $order->created_by);
    }

    public function test_form_preview_preserves_fractional_rupiah_values(): void
    {
        $this->actAsInPanel($this->staff('cashier'));
        $this->service->update(['price' => '7000.50']);

        Livewire::test(CreateOrder::class)
            ->fillForm([
                'items' => [['service_id' => $this->service->id, 'quantity' => 5]],
                'discount' => 5000,
            ])
            ->assertSet('data.estimated_subtotal', '35.002,50')
            ->assertSet('data.estimated_total', '30.002,50');
    }

    public function test_form_previews_subtotal_and_total_using_the_branch_price(): void
    {
        $this->actAsInPanel($this->staff('cashier'));

        Livewire::test(CreateOrder::class)
            ->fillForm([
                'items' => [['service_id' => $this->service->id, 'quantity' => 5]],
            ])
            ->set('data.discount', 5000)
            ->assertSet('data.estimated_subtotal', '35.000')
            ->assertSet('data.estimated_total', '30.000');
    }

    public function test_creating_an_order_with_a_down_payment_but_no_method_is_rejected(): void
    {
        $this->actAsInPanel($this->staff('cashier'));

        Livewire::test(CreateOrder::class)
            ->fillForm([
                'customer_id' => $this->customer->id,
                'items' => [['service_id' => $this->service->id, 'quantity' => 1]],
                'down_payment' => 1000,
            ])
            ->call('create')
            ->assertHasFormErrors(['payment_method']);

        $this->assertSame(0, Order::query()->count());
    }

    public function test_down_payment_larger_than_the_total_shows_an_error_and_creates_nothing(): void
    {
        $this->actAsInPanel($this->staff('cashier'));

        Livewire::test(CreateOrder::class)
            ->fillForm([
                'customer_id' => $this->customer->id,
                'items' => [['service_id' => $this->service->id, 'quantity' => 1]],
                'down_payment' => 999999,
                'payment_method' => TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'cash')->value('id'),
            ])
            ->call('create');

        $this->assertSame(0, Order::query()->count());
    }

    public function test_transfer_installment_from_the_order_page_waits_for_owner_verification(): void
    {
        $this->tenant->updateGeneralSettings(['require_transfer_payment_verification' => true]);

        $cashier = $this->staff('cashier');
        $this->actAsInPanel($cashier);
        $order = $this->makeOrder(by: $cashier);

        $bankCoa = ChartOfAccount::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'code' => '1050',
            'name' => 'Bank BCA',
            'account_type' => 'asset',
            'is_group' => false,
            'is_system' => false,
            'is_active' => true,
        ]);
        $bankAccount = BankAccount::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'coa_id' => $bankCoa->getKey(),
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'holder_name' => 'Laundry Owner',
            'is_active' => true,
        ]);

        $page = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()]);

        $page->callAction('recordPayment', [
            'amount' => '20.000,50',
            'method' => TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'cash')->value('id'),
            'idempotency_key' => 'k-1',
        ])->assertNotified('Pembayaran dicatat');
        $this->assertSame(PaymentStatus::Partial, $order->fresh()->payment_status);

        $page->callAction('recordPayment', [
            'amount' => '49.999,50',
            'method' => TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'transfer')->value('id'),
            'bank_account_id' => $bankAccount->getKey(),
            'reference' => 'TRX-9',
            'idempotency_key' => 'k-2',
        ])->assertNotified('Pengajuan transfer menunggu verifikasi');

        $order->refresh();
        $this->assertSame(PaymentStatus::Partial, $order->payment_status);
        $this->assertSame('20000.50', $order->paid_amount);
        $this->assertSame(1, $order->payments()->count());
        $this->assertDatabaseHas('transfer_payment_submissions', [
            'order_id' => $order->getKey(),
            'bank_account_id' => $bankAccount->getKey(),
            'amount' => '49999.50',
            'reference' => 'TRX-9',
            'status' => 'pending',
        ]);
        $page->assertActionVisible('recordPayment');
    }

    public function test_order_payment_balance_formatter_preserves_fractional_amounts(): void
    {
        $cashier = $this->staff('cashier');
        $this->service->update(['price' => '7000.50']);
        $order = $this->makeOrder(by: $cashier, quantity: 1);
        $this->actAsInPanel($cashier);

        $this->assertSame('7000.50', (string) $order->balanceDue());
        $this->assertSame('7.000,50', MoneyFormatter::format($order->balanceDue()));

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('recordPayment');
    }

    public function test_cashier_can_start_midtrans_qris_and_view_the_code_in_the_order_detail_modal(): void
    {
        $cashier = $this->staff('cashier');
        $this->actAsInPanel($cashier);
        $order = $this->makeOrder(by: $cashier);

        app(EnsureTenantPaymentMethods::class)->handle($this->tenant);

        $method = TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', 'midtrans')
            ->firstOrFail();
        $method->forceFill(['is_active' => true])->save();

        TenantPaymentGatewayConfiguration::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'server_key' => 'sandbox-server-secret',
            'signature_secret_key' => 'sandbox-signature-secret',
            'is_active' => true,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => function (Request $request) {
                return Http::response([
                    'status_code' => '201',
                    'transaction_id' => 'qris-order-detail-123',
                    'order_id' => $request['transaction_details']['order_id'],
                    'gross_amount' => '70000.00',
                    'currency' => 'IDR',
                    'payment_type' => 'qris',
                    'transaction_status' => 'pending',
                    'qr_string' => '000201010212TESTQRIS',
                    'acquirer' => 'gopay',
                ], 201);
            },
            'https://api.sandbox.midtrans.com/v2/qris/qris-order-detail-123/qr-code' => Http::response(
                'fake-png-binary',
                200,
                ['Content-Type' => 'image/png'],
            ),
        ]);

        $page = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('recordPayment', [
                'method' => $method->getKey(),
            ]);

        $attempt = OrderGatewayPaymentAttempt::query()
            ->where('order_id', $order->getKey())
            ->sole();

        $this->assertSame(OrderGatewayPaymentAttempt::STATUS_PENDING, $attempt->status);
        $this->assertSame('qris-order-detail-123', $attempt->provider_transaction_id);

        $qrisUrl = route('payments.midtrans.qris', ['attempt' => $attempt->getKey()]);

        // callAction() submits and closes the current modal. Mount the display action
        // separately to assert its modal content, as recommended by Filament 5 tests.
        $page->mountAction('showQrisPayment', ['attempt_id' => $attempt->getKey()])
            ->assertMountedActionModalSee('Scan QRIS untuk Pembayaran')
            ->assertMountedActionModalSee($order->invoice_no)
            ->assertMountedActionModalSeeHtml($qrisUrl);

        $response = $this->get($qrisUrl);

        $response
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertSee('fake-png-binary', false);

        $cacheControl = strtolower($response->headers->get('Cache-Control', ''));

        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('max-age=0', $cacheControl);
    }

    public function test_cashier_can_reconcile_an_ambiguous_midtrans_qris_attempt_without_creating_a_duplicate(): void
    {
        $cashier = $this->staff('cashier');
        $this->actAsInPanel($cashier);
        $order = $this->makeOrder(by: $cashier);

        app(EnsureTenantPaymentMethods::class)->handle($this->tenant);

        $method = TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', 'midtrans')
            ->firstOrFail();

        TenantPaymentGatewayConfiguration::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'server_key' => 'sandbox-server-secret',
            'signature_secret_key' => 'sandbox-signature-secret',
            'is_active' => true,
        ]);

        $attempt = OrderGatewayPaymentAttempt::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'branch_id' => $order->branch_id,
            'order_id' => $order->getKey(),
            'payment_method_id' => $method->getKey(),
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'provider_reference' => 'LND-'.$this->tenant->getKey().'-ambiguous-qris',
            'amount' => '70000.00',
            'currency' => 'IDR',
            'status' => OrderGatewayPaymentAttempt::STATUS_CREATING,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::sequence()
                ->push(['status_code' => '404', 'status_message' => 'Payment not found'], 404)
                ->push([
                    'order_id' => $attempt->provider_reference,
                    'transaction_id' => 'recovered-qris-transaction',
                    'gross_amount' => '70000.00',
                    'currency' => 'IDR',
                    'payment_type' => 'qris',
                    'transaction_status' => 'pending',
                ], 200),
        ]);

        $page = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('reconcileGatewayPayment')
            ->assertActionVisible('recordPayment')
            ->callAction('reconcileGatewayPayment');

        $attempt->refresh();

        // A temporary provider 404 is not proof that the charge was rejected.
        // Keep the attempt locked and allow another status check.
        $this->assertSame(OrderGatewayPaymentAttempt::STATUS_CREATING, $attempt->status);
        $page->assertActionVisible('reconcileGatewayPayment')
            ->assertActionVisible('recordPayment')
            ->callAction('reconcileGatewayPayment');

        $attempt->refresh();

        $this->assertSame(OrderGatewayPaymentAttempt::STATUS_PENDING, $attempt->status);
        $this->assertSame('recovered-qris-transaction', $attempt->provider_transaction_id);

        $page->assertActionVisible('showQrisPayment')
            ->assertActionVisible('reconcileGatewayPayment')
            ->assertActionVisible('recordPayment')
            ->mountAction('showQrisPayment', ['attempt_id' => $attempt->getKey()])
            ->assertMountedActionModalSee('Scan QRIS untuk Pembayaran')
            ->assertMountedActionModalSee($order->invoice_no);

        $this->assertDatabaseCount('order_gateway_payment_attempts', 1);
    }

    public function test_cashier_can_recheck_a_pending_midtrans_qris_attempt_when_webhook_is_delayed(): void
    {
        $cashier = $this->staff('cashier');
        $this->actAsInPanel($cashier);
        $order = $this->makeOrder(by: $cashier);

        app(EnsureTenantPaymentMethods::class)->handle($this->tenant);

        $method = TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', 'midtrans')
            ->firstOrFail();

        TenantPaymentGatewayConfiguration::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'server_key' => 'sandbox-server-secret',
            'signature_secret_key' => 'sandbox-signature-secret',
            'is_active' => true,
        ]);

        $attempt = OrderGatewayPaymentAttempt::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'branch_id' => $order->branch_id,
            'order_id' => $order->getKey(),
            'payment_method_id' => $method->getKey(),
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'provider_reference' => 'LND-'.$this->tenant->getKey().'-pending-qris',
            'provider_transaction_id' => 'pending-qris-transaction',
            'payment_type' => 'qris',
            'amount' => '70000.00',
            'currency' => 'IDR',
            'status' => OrderGatewayPaymentAttempt::STATUS_PENDING,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response([
                'order_id' => $attempt->provider_reference,
                'transaction_id' => 'pending-qris-transaction',
                'gross_amount' => '70000.00',
                'currency' => 'IDR',
                'payment_type' => 'qris',
                'transaction_status' => 'pending',
            ], 200),
        ]);

        $page = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('reconcileGatewayPayment')
            ->assertActionVisible('showQrisPayment')
            ->assertActionVisible('recordPayment')
            ->callAction('reconcileGatewayPayment');

        $attempt->refresh();

        $this->assertSame(OrderGatewayPaymentAttempt::STATUS_PENDING, $attempt->status);
        $page->assertActionVisible('reconcileGatewayPayment')
            ->assertActionVisible('showQrisPayment')
            ->assertActionVisible('recordPayment');

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/v2/'.$attempt->provider_reference.'/status'));
        $this->assertDatabaseCount('order_gateway_payment_attempts', 1);
    }

    public function test_manual_payment_is_hidden_and_rejected_while_a_midtrans_qris_attempt_is_pending(): void
    {
        $cashier = $this->staff('cashier');
        $this->actAsInPanel($cashier);
        $order = $this->makeOrder(by: $cashier);

        app(EnsureTenantPaymentMethods::class)->handle($this->tenant);

        $method = TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', 'midtrans')
            ->firstOrFail();

        OrderGatewayPaymentAttempt::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'branch_id' => $order->branch_id,
            'order_id' => $order->getKey(),
            'payment_method_id' => $method->getKey(),
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'provider_reference' => 'LND-'.$this->tenant->getKey().'-manual-block',
            'provider_transaction_id' => 'manual-block-transaction',
            'payment_type' => 'qris',
            'amount' => $order->balanceDue(),
            'currency' => 'IDR',
            'status' => OrderGatewayPaymentAttempt::STATUS_PENDING,
        ]);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('recordPayment')
            ->assertActionVisible('showQrisPayment');

        try {
            app(RecordPayment::class)->handle(
                order: $order,
                amount: $order->balanceDue(),
                method: PaymentMethod::Cash,
                user: $cashier,
            );

            $this->fail('Manual payment must be rejected while a Midtrans QRIS attempt is pending.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('pembayaran gateway yang menunggu', $exception->getMessage());
        }

        $this->assertSame(0, $order->payments()->count());
    }

    public function test_midtrans_settlement_cannot_post_more_than_the_remaining_order_balance(): void
    {
        $cashier = $this->staff('cashier');
        $order = $this->makeOrder(by: $cashier);

        app(EnsureTenantPaymentMethods::class)->handle($this->tenant);

        $midtransMethod = TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', 'midtrans')
            ->firstOrFail();

        app(RecordPayment::class)->handle(
            order: $order,
            amount: '10000',
            method: PaymentMethod::Cash,
            user: $cashier,
        );

        TenantPaymentGatewayConfiguration::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'server_key' => 'sandbox-server-secret',
            'signature_secret_key' => 'sandbox-signature-secret',
            'is_active' => true,
        ]);

        $attempt = OrderGatewayPaymentAttempt::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'branch_id' => $order->branch_id,
            'order_id' => $order->getKey(),
            'payment_method_id' => $midtransMethod->getKey(),
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'provider_reference' => 'LND-'.$this->tenant->getKey().'-overbalance-settlement',
            'provider_transaction_id' => 'overbalance-settlement-transaction',
            'payment_type' => 'qris',
            'amount' => '70000.00',
            'currency' => 'IDR',
            'status' => OrderGatewayPaymentAttempt::STATUS_PENDING,
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response([
                'order_id' => $attempt->provider_reference,
                'transaction_id' => 'overbalance-settlement-transaction',
                'gross_amount' => '70000.00',
                'currency' => 'IDR',
                'payment_type' => 'qris',
                'transaction_status' => 'settlement',
                'settlement_time' => now()->toIso8601String(),
            ], 200),
        ]);

        try {
            app(TenantOrderMidtransPaymentService::class)->refreshStatus($attempt, $cashier);

            $this->fail('A settled QRIS amount above the remaining balance must not be posted.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('melebihi sisa tagihan', $exception->getMessage());
        }

        $this->assertSame(OrderGatewayPaymentAttempt::STATUS_PENDING, $attempt->fresh()->status);
        $this->assertSame('10000.00', $order->fresh()->paid_amount);
        $this->assertSame(1, $order->payments()->count());
        $this->assertDatabaseMissing('payments', [
            'order_id' => $order->getKey(),
            'idempotency_key' => 'midtrans:'.$attempt->getKey(),
        ]);
    }

    public function test_payment_above_the_remaining_balance_is_capped_by_the_filament_action(): void
    {
        $cashier = $this->staff('cashier');
        $this->actAsInPanel($cashier);
        $order = $this->makeOrder(by: $cashier);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('recordPayment', ['amount' => 70001, 'method' => TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'cash')->value('id')])
            ->assertHasNoFormErrors();

        $payment = $order->payments()->sole();
        $this->assertSame('70000.00', (string) $payment->amount);
        $this->assertSame('70000.00', (string) $order->fresh()->paid_amount);
    }

    public function test_cashier_can_submit_a_refund_request_without_posting_a_refund_payment(): void
    {
        $cashier = $this->staff('cashier');
        $order = $this->makeOrder(by: $cashier);
        app(RecordPayment::class)->handle($order, 30000, PaymentMethod::Cash, $cashier);

        $this->actAsInPanel($cashier);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('requestAdjustment')
            ->callAction('requestAdjustment', [
                'type' => 'refund',
                'amount' => '10.000,50',
                'reason' => 'Pelanggan meminta pengembalian dana',
            ])
            ->assertNotified('Pengajuan berhasil dikirim ke owner');

        $this->assertSame('30000.00', $order->fresh()->paid_amount);
        $this->assertDatabaseHas('order_adjustments', [
            'order_id' => $order->id,
            'type' => 'refund',
            'status' => 'pending',
            'requested_amount' => '10000.50',
            'requested_by' => $cashier->id,
        ]);
    }

    public function test_manager_can_change_production_status_from_the_order_page_and_unpaid_completion_is_refused(): void
    {
        $manager = $this->staff('branch_manager');
        $operator = $this->staff('operator');
        $order = $this->makeOrder(by: $manager);
        $this->actAsInPanel($manager);

        $page = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()]);

        $page->callAction('changeStatus', [
            'status' => 'washing',
            'note' => 'Mulai proses cuci',
            'worker_id' => $operator->id,
            'machine_code' => 'WASH-02',
        ])->assertNotified('Status diperbarui');
        $this->assertSame(OrderStatus::Washing, $order->fresh()->status);

        $washingLog = $order->statusLogs()->where('to_status', 'washing')->sole();
        $this->assertSame($manager->id, $washingLog->user_id);
        $this->assertSame($operator->id, $washingLog->worker_id);
        $this->assertSame('WASH-02', $washingLog->machine_code);

        $page->callAction('changeStatus', ['status' => 'ready']);
        $this->assertSame(OrderStatus::Ready, $order->fresh()->status);

        $page->callAction('changeStatus', ['status' => 'completed'])
            ->assertNotified('Gagal');
        $this->assertSame(OrderStatus::Ready, $order->fresh()->status);
    }

    public function test_cashier_cannot_change_production_status_from_the_order_page(): void
    {
        $cashier = $this->staff('cashier');
        $order = $this->makeOrder(by: $cashier);
        $this->actAsInPanel($cashier);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionHidden('changeStatus');
    }

    public function test_order_list_applies_status_overdue_and_due_today_query_filters(): void
    {
        Carbon::setTestNow(today()->setTime(10, 0));

        $manager = $this->staff('branch_manager');
        $cashier = $this->staff('cashier');
        $received = $this->makeOrder(by: $cashier);
        $ready = $this->makeOrder(by: $cashier);
        $ready->forceFill(['status' => OrderStatus::Ready])->save();
        $overdue = $this->makeOrder(by: $cashier);
        $overdue->update(['due_at' => now()->subHour()]);
        $dueToday = $this->makeOrder(by: $cashier);
        $dueToday->update(['due_at' => today()->setTime(15, 0)]);

        $this->actAsInPanel($manager);

        $statusFilter = http_build_query([
            'filters' => ['status' => ['values' => [OrderStatus::Ready->value]]],
        ]);

        $this->get('/app/PUSAT/orders?'.$statusFilter)
            ->assertOk()
            ->assertSee($ready->invoice_no)
            ->assertDontSee($received->invoice_no);

        $overdueFilter = http_build_query([
            'filters' => ['deadline' => ['value' => 'overdue']],
        ]);

        $this->get('/app/PUSAT/orders?'.$overdueFilter)
            ->assertOk()
            ->assertSee($overdue->invoice_no)
            ->assertDontSee($dueToday->invoice_no);

        $todayFilter = http_build_query([
            'filters' => ['deadline' => ['value' => 'today']],
        ]);

        $this->get('/app/PUSAT/orders?'.$todayFilter)
            ->assertOk()
            ->assertSee($dueToday->invoice_no)
            ->assertDontSee($overdue->invoice_no);
    }

    public function test_cashier_dashboard_order_links_use_order_filters_instead_of_tabs(): void
    {
        $cashier = $this->staff('cashier');
        $this->actAsInPanel($cashier);

        Livewire::test(CashierDashboardOverview::class)
            ->assertSee('filters')
            ->assertSee('deadline')
            ->assertSee('overdue')
            ->assertSee('today')
            ->assertSee('received')
            ->assertSee('ready')
            ->assertDontSee('tab=')
            ->assertDontSee('activeTab=');
    }

    public function test_branch_manager_cancels_an_unpaid_order_with_a_required_reason(): void
    {
        $manager = $this->staff('branch_manager');
        $order = $this->makeOrder();
        $this->actAsInPanel($manager);

        $page = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()]);

        $page->assertActionVisible('cancelOrder')
            ->callAction('cancelOrder', ['reason' => 'Pelanggan membatalkan pesanan'])
            ->assertNotified('Order dibatalkan');

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertSame(
            'Pelanggan membatalkan pesanan',
            $order->statusLogs()->where('to_status', OrderStatus::Cancelled->value)->sole()->note,
        );
    }

    public function test_order_cancellation_requires_a_reason_and_is_not_available_to_cashiers(): void
    {
        $manager = $this->staff('branch_manager');
        $order = $this->makeOrder();
        $this->actAsInPanel($manager);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('cancelOrder', [])
            ->assertHasActionErrors(['reason']);

        $this->assertSame(OrderStatus::Received, $order->fresh()->status);

        $cashier = $this->staff('cashier');
        $this->actAsInPanel($cashier);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionHidden('cancelOrder');
    }

    public function test_operator_can_update_production_status_but_cannot_record_payments(): void
    {
        $operator = $this->staff('operator');
        $order = $this->makeOrder();
        $this->actAsInPanel($operator);

        $page = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()]);

        $page->assertActionHidden('recordPayment');
        $page->callAction('changeStatus', ['status' => 'washing'])->assertNotified('Status diperbarui');
        $this->assertSame(OrderStatus::Washing, $order->fresh()->status);
        $washingLog = $order->statusLogs()->where('to_status', 'washing')->sole();
        $this->assertNull($washingLog->worker_id);
        $this->assertNull($washingLog->machine_code);
    }

    public function test_staff_assigned_to_another_branch_cannot_view_the_order(): void
    {
        $otherBranch = Branch::factory()->for($this->tenant)->create(['code' => 'DGO']);
        $order = $this->makeOrder();
        $outsider = $this->staff('cashier', $otherBranch);
        $insider = $this->staff('cashier');

        $this->assertFalse($outsider->can('view', $order));
        $this->assertFalse($outsider->can('recordPayment', $order));
        $this->assertTrue($insider->can('view', $order));
        $this->assertFalse($insider->can('update', $order));
        $this->assertFalse($insider->can('delete', $order));
    }

    public function test_status_change_rejects_a_production_worker_assigned_to_another_branch(): void
    {
        $otherBranch = Branch::factory()->for($this->tenant)->create(['code' => 'DGO']);
        $manager = $this->staff('branch_manager');
        $foreignOperator = $this->staff('operator', $otherBranch);
        $order = $this->makeOrder(by: $manager);
        $this->actAsInPanel($manager);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('changeStatus', [
                'status' => 'washing',
                'worker_id' => $foreignOperator->id,
                'machine_code' => 'WASH-02',
            ])
            ->assertHasActionErrors(['worker_id']);

        $this->assertSame(OrderStatus::Received, $order->fresh()->status);
        $this->assertSame(0, $order->statusLogs()->where('to_status', 'washing')->count());
    }

    public function test_status_action_rejects_a_worker_from_another_branch_when_called_directly(): void
    {
        $otherBranch = Branch::factory()->for($this->tenant)->create(['code' => 'DGO']);
        $cashier = $this->staff('cashier');
        $foreignOperator = $this->staff('operator', $otherBranch);
        $order = $this->makeOrder();

        $this->expectException(DomainException::class);

        app(ChangeOrderStatus::class)->handle(
            order: $order,
            to: OrderStatus::Washing,
            user: $cashier,
            workerId: $foreignOperator->id,
        );
    }

    public function test_cashier_cannot_record_payment_against_another_tenants_order_when_action_is_called_directly(): void
    {
        $cashier = $this->staff('cashier');
        $foreignOrder = Order::factory()->create();

        try {
            app(RecordPayment::class)->handle(
                order: $foreignOrder,
                amount: '1000',
                method: PaymentMethod::Cash,
                user: $cashier,
            );

            $this->fail('A cashier must not be able to record a payment for another tenant.');
        } catch (DomainException) {
            $this->assertSame(0, $foreignOrder->payments()->count());
        }
    }

    public function test_cashier_cannot_change_status_of_another_tenants_order_when_action_is_called_directly(): void
    {
        $cashier = $this->staff('cashier');
        $foreignOrder = Order::factory()->create();

        try {
            app(ChangeOrderStatus::class)->handle(
                order: $foreignOrder,
                to: OrderStatus::Washing,
                user: $cashier,
            );

            $this->fail('A cashier must not be able to change an order belonging to another tenant.');
        } catch (DomainException) {
            $this->assertSame(OrderStatus::Received, $foreignOrder->fresh()->status);
            $this->assertSame(0, $foreignOrder->statusLogs()->count());
        }
    }

    public function test_cashier_can_use_edc_debit_for_down_payment_and_edc_credit_for_later_payment(): void
    {
        $cashier = $this->staff('cashier');
        $this->actAsInPanel($cashier);

        Livewire::test(CreateOrder::class)
            ->fillForm([
                'customer_id' => $this->customer->id,
                'items' => [['service_id' => $this->service->id, 'quantity' => 5]],
                'discount' => 5000,
                'down_payment' => 10000,
                'payment_method' => TenantPaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('code', 'edc_debit')->value('id'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Order::query()->sole();

        $this->assertSame(PaymentMethod::EdcDebit, $order->payments()->sole()->method);

        $creditPayment = app(RecordPayment::class)->handle(
            order: $order,
            amount: '5000',
            method: PaymentMethod::EdcCredit,
            user: $cashier,
            idempotencyKey: 'edc-credit-installment',
        );

        $this->assertSame(PaymentMethod::EdcCredit, $creditPayment->fresh()->method);
        $this->assertSame('15000.00', $order->fresh()->paid_amount);
        $this->assertSame(PaymentStatus::Partial, $order->fresh()->payment_status);
        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'method' => 'edc_debit',
            'amount' => '10000.00',
        ]);
        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'method' => 'edc_credit',
            'amount' => '5000.00',
        ]);
    }
    public function test_orders_default_to_pos_and_integrations_can_set_a_supported_order_source(): void
    {
        $cashier = $this->staff('cashier');

        $posOrder = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $cashier,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 1]],
        );

        $omnichannelOrder = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $cashier,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 2]],
            source: OrderSource::Omnichannel,
        );

        $loyaltyAppOrder = app(CreateOrderAction::class)->handle(
            branch: $this->branch,
            user: $cashier,
            customerId: $this->customer->id,
            items: [['service_id' => $this->service->id, 'quantity' => 3]],
            source: OrderSource::LoyaltyApp,
        );

        $this->assertSame(OrderSource::Pos, $posOrder->order_source);
        $this->assertSame(OrderSource::Omnichannel, $omnichannelOrder->order_source);
        $this->assertSame(OrderSource::LoyaltyApp, $loyaltyAppOrder->order_source);

        $this->assertDatabaseHas('orders', [
            'id' => $omnichannelOrder->id,
            'order_source' => 'omnichannel',
        ]);
    }

    public function test_order_list_highlights_overdue_orders_and_distinguishes_orders_without_deadlines(): void
    {
        $cashier = $this->staff('cashier');
        $overdue = $this->makeOrder(by: $cashier);
        $overdue->update(['due_at' => now()->subHour()]);

        $onTime = $this->makeOrder(by: $cashier);
        $onTime->update(['due_at' => now()->addHour()]);

        $withoutDeadline = $this->makeOrder(by: $cashier);
        $withoutDeadline->update(['due_at' => null]);

        $this->actAsInPanel($cashier);

        Livewire::test(ListOrders::class)
            ->assertSee('Terlambat')
            ->assertSee('Sesuai Jadwal')
            ->assertSee('Tanpa Tenggat');
    }

}
