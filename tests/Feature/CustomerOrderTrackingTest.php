<?php

namespace Tests\Feature;

use App\Actions\Orders\ChangeOrderStatus;
use App\Actions\Orders\CreateOrder;
use App\Enums\CourierTaskStatus;
use App\Enums\CourierTaskType;
use App\Enums\OrderStatus;
use App\Models\Branch;
use App\Models\CourierTask;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\Payment;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantPaymentGatewayConfiguration;
use App\Models\TenantPaymentMethod;
use App\Services\EnsureTenantPaymentMethods;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomerOrderTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_tracking_page_shows_only_customer_safe_order_information(): void
    {
        $tenant = Tenant::factory()->create(['name' => 'Laundry Bersih']);
        $branch = Branch::factory()->for($tenant)->create(['name' => 'Cabang Pusat']);
        $customer = Customer::factory()->for($tenant)->create([
            'name' => 'Nama Rahasia',
            'phone' => '081234567890',
        ]);
        $service = Service::factory()->for($tenant)->create(['name' => 'Cuci Kiloan']);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $order = app(CreateOrder::class)->handle(
            branch: $branch,
            user: $owner,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 2]],
            notes: 'Catatan internal rahasia',
        );

        $this->get(route('customer.orders.track', ['token' => $order->tracking_token]))
            ->assertOk()
            ->assertSee('Laundry Bersih')
            ->assertSee('Cabang Pusat')
            ->assertSee($order->invoice_no)
            ->assertSee(OrderStatus::Received->label())
            ->assertDontSee('Nama Rahasia')
            ->assertDontSee('081234567890')
            ->assertDontSee('Catatan internal rahasia')
            ->assertSee('Pembayaran')
            ->assertSee('Sisa tagihan')
            ->assertDontSee('Scan QRIS');

    }


    public function test_tracking_page_works_when_visitor_is_logged_in_as_another_tenant_staff(): void
    {
        // Regression (UAT-002): the public tracking page must not 404 just
        // because the browser session belongs to staff of another tenant;
        // relation queries were filtered by that user's tenant scope.
        $tenant = Tenant::factory()->create(['name' => 'Laundry Bersih']);
        $branch = Branch::factory()->for($tenant)->create(['name' => 'Cabang Pusat']);
        $customer = Customer::factory()->for($tenant)->create();
        $service = Service::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $order = app(CreateOrder::class)->handle(
            branch: $branch,
            user: $owner,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 1]],
        );

        $otherTenant = Tenant::factory()->create();
        $otherStaff = User::factory()->for($otherTenant)->withRole('cashier')->create();

        $this->actingAs($otherStaff)
            ->get(route('customer.orders.track', ['token' => $order->tracking_token]))
            ->assertOk()
            ->assertSee('Laundry Bersih')
            ->assertSee('Cabang Pusat')
            ->assertSee($order->invoice_no);
    }

    public function test_tracking_page_preserves_fractional_amounts_for_total_paid_and_balance(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $service = Service::factory()->for($tenant)->create(['price' => '7000.50']);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $order = app(CreateOrder::class)->handle(
            branch: $branch,
            user: $owner,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => '1.5']],
        );

        Payment::factory()->for($order)->create(['amount' => '1000.25']);
        $order->recalculatePayment();

        $this->get(route('customer.orders.track', ['token' => $order->tracking_token]))
            ->assertOk()
            ->assertSee('Rp 10.500,75')
            ->assertSee('Rp 1.000,25')
            ->assertSee('Rp 9.500,50');
    }

    public function test_tracking_page_shows_paid_status_and_never_displays_a_qris_for_a_paid_order(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $service = Service::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $order = app(CreateOrder::class)->handle(
            branch: $branch,
            user: $owner,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 1]],
        );

        Payment::factory()->for($order)->create([
            'amount' => $order->total,
        ]);
        $order->recalculatePayment();

        $this->get(route('customer.orders.track', ['token' => $order->tracking_token]))
            ->assertOk()
            ->assertSee('LUNAS')
            ->assertSee('Pembayaran')
            ->assertDontSee('Scan QRIS')
            ->assertDontSee('QRIS pembayaran pesanan');
    }

    public function test_invalid_expired_and_revoked_tracking_tokens_return_not_found(): void
    {
        $order = Order::factory()->create();

        $this->get(route('customer.orders.track', ['token' => str_repeat('x', 64)]))
            ->assertNotFound();

        $expiredToken = $order->tracking_token;
        $order->forceFill(['tracking_expires_at' => now()->subMinute()])->save();

        $this->get(route('customer.orders.track', ['token' => $expiredToken]))
            ->assertNotFound();

        $order->forceFill(['tracking_expires_at' => null])->save();
        $order->revokeTracking();

        $this->get(route('customer.orders.track', ['token' => $expiredToken]))
            ->assertNotFound();
    }

    public function test_inactive_tenant_tracking_links_return_not_found(): void
    {
        $order = Order::factory()->create();
        $token = $order->tracking_token;
        $order->tenant()->update(['is_active' => false]);

        $this->get(route('customer.orders.track', ['token' => $token]))
            ->assertNotFound();
    }


    public function test_tracking_page_reflects_order_status_changes(): void
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $service = Service::factory()->for($tenant)->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $order = app(CreateOrder::class)->handle(
            branch: $branch,
            user: $owner,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 1]],
        );

        app(ChangeOrderStatus::class)->handle($order, OrderStatus::Washing, $owner);

        $this->get(route('customer.orders.track', ['token' => $order->tracking_token]))
            ->assertOk()
            ->assertSee(OrderStatus::Washing->label());
    }

    public function test_a_tracking_token_only_displays_the_order_that_owns_that_token(): void
    {
        $firstTenant = Tenant::factory()->create(['name' => 'Laundry Pertama']);
        $first = Order::factory()->create([
            'branch_id' => Branch::factory()->for($firstTenant),
        ]);

        $foreignTenant = Tenant::factory()->create(['name' => 'Laundry Tenant Lain']);
        $foreignBranch = Branch::factory()->for($foreignTenant)->create();
        $foreign = Order::factory()->create(['branch_id' => $foreignBranch]);

        $this->get(route('customer.orders.track', ['token' => $first->tracking_token]))
            ->assertOk()
            ->assertSee('Laundry Pertama')
            ->assertSee($first->invoice_no)
            ->assertDontSee('Laundry Tenant Lain')
            ->assertDontSee($foreign->invoice_no);
    }


    public function test_tracking_page_includes_pickup_and_delivery_task_progress_without_private_addresses(): void
    {
        $order = Order::factory()->create(['status' => OrderStatus::Ready]);
        $owner = User::factory()->for($order->tenant)->withRole('tenant_owner')->create();
        $courier = User::factory()->for($order->tenant)->withRole('courier')->create();

        CourierTask::query()->create([
            'tenant_id' => $order->tenant_id,
            'order_id' => $order->id,
            'courier_id' => $courier->id,
            'created_by' => $owner->id,
            'task_type' => CourierTaskType::Pickup,
            'address' => 'Alamat penjemputan rahasia',
            'status' => CourierTaskStatus::Completed,
            'completed_at' => now()->subDay(),
        ]);

        CourierTask::query()->create([
            'tenant_id' => $order->tenant_id,
            'order_id' => $order->id,
            'courier_id' => $courier->id,
            'created_by' => $owner->id,
            'task_type' => CourierTaskType::Delivery,
            'address' => 'Alamat pengantaran rahasia',
            'status' => CourierTaskStatus::InProgress,
            'started_at' => now(),
        ]);

        $this->get(route('customer.orders.track', ['token' => $order->tracking_token]))
            ->assertOk()
            ->assertSee(CourierTaskType::Pickup->label())
            ->assertSee(CourierTaskType::Delivery->label())
            ->assertSee(CourierTaskStatus::Completed->label())
            ->assertSee(CourierTaskStatus::InProgress->label())
            ->assertDontSee('Alamat penjemputan rahasia')
            ->assertDontSee('Alamat pengantaran rahasia')
            ->assertDontSee($courier->name);
    }

    public function test_tracking_tokens_are_unique_and_receipt_contains_the_public_tracking_url(): void
    {
        $first = Order::factory()->create();
        $second = Order::factory()->create();

        $this->assertNotSame($first->tracking_token, $second->tracking_token);
        $this->assertSame(hash('sha256', $first->tracking_token), $first->tracking_token_hash);

        $owner = User::factory()->for($first->tenant)->withRole('tenant_owner')->create();
        $this->actingAs($owner)
            ->get(route('orders.receipt', $first))
            ->assertOk()
            ->assertSee(route('customer.orders.track', ['token' => $first->tracking_token]), false);
    }

    public function test_tracking_page_shows_qris_button_without_creating_a_payment_attempt(): void
    {
        [$order] = $this->orderWithPublicQrisEnabled();

        Http::fake();

        $this->get(route('customer.orders.track', ['token' => $order->tracking_token]))
            ->assertOk()
            ->assertSee('Bayar dengan QRIS')
            ->assertDontSee('Scan QRIS')
            ->assertDontSee('Transfer Bank');

        $this->assertDatabaseCount('order_gateway_payment_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_customer_creates_qris_only_after_pressing_the_pay_button(): void
    {
        [$order] = $this->orderWithPublicQrisEnabled();
        $amount = (int) round((float) $order->balanceDue());

        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($amount) {
            if ($request->method() === 'POST') {
                return Http::response([
                    'status_code' => '201',
                    'transaction_id' => 'customer-qris-transaction',
                    'order_id' => $request['transaction_details']['order_id'],
                    'gross_amount' => number_format($amount, 2, '.', ''),
                    'currency' => 'IDR',
                    'payment_type' => 'qris',
                    'transaction_status' => 'pending',
                    'qr_string' => '000201010212CUSTOMERTRACKING',
                    'acquirer' => 'gopay',
                ], 201);
            }

            $segments = explode('/', trim((string) parse_url($request->url(), PHP_URL_PATH), '/'));
            $providerReference = $segments[count($segments) - 2];

            return Http::response([
                'order_id' => $providerReference,
                'transaction_id' => 'customer-qris-transaction',
                'gross_amount' => number_format($amount, 2, '.', ''),
                'currency' => 'IDR',
                'payment_type' => 'qris',
                'transaction_status' => 'pending',
            ]);
        });

        $this->post(route('customer.orders.track.qris.start', ['token' => $order->tracking_token]))
            ->assertRedirect(route('customer.orders.track', ['token' => $order->tracking_token]));

        $this->assertDatabaseCount('order_gateway_payment_attempts', 1);
        $attempt = \App\Models\OrderGatewayPaymentAttempt::query()->firstOrFail();
        $this->assertSame('pending', $attempt->status);
        $this->assertSame('qris', $attempt->payment_type);
        $this->assertSame('customer-qris-transaction', $attempt->provider_transaction_id);

        // A repeated click reconciles and reuses the active attempt instead of charging again.
        $this->post(route('customer.orders.track.qris.start', ['token' => $order->tracking_token]))
            ->assertRedirect(route('customer.orders.track', ['token' => $order->tracking_token]));

        $this->assertDatabaseCount('order_gateway_payment_attempts', 1);
        Http::assertSentCount(2); // One charge request and one status lookup.

        Http::assertSent(fn (\Illuminate\Http\Client\Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.sandbox.midtrans.com/v2/charge'
            && $request['payment_type'] === 'qris'
            && (int) $request['transaction_details']['gross_amount'] === $amount);
    }

    public function test_tracking_page_does_not_offer_qris_when_branch_is_soft_deleted(): void
    {
        // Regression (Codex review on PR #399): bypassing global scopes for
        // the public tracking page must not resurrect a soft-deleted outlet
        // as a valid QRIS location; the payment service reloads the branch
        // with normal scopes, where it is null and payment would fail. The
        // tracking page itself must still render.
        [$order] = $this->orderWithPublicQrisEnabled();

        Branch::query()
            ->whereKey($order->branch_id)
            ->update(['deleted_at' => now()]);

        Http::fake();

        $this->get(route('customer.orders.track', ['token' => $order->tracking_token]))
            ->assertOk()
            ->assertSee($order->invoice_no)
            ->assertDontSee('Bayar dengan QRIS')
            ->assertSee('Pembayaran QRIS belum tersedia saat ini');

        $this->assertDatabaseCount('order_gateway_payment_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_tracking_page_does_not_offer_qris_for_fractional_idr_balance(): void
    {
        [$order] = $this->orderWithPublicQrisEnabled('10000.50');

        Http::fake();

        $this->get(route('customer.orders.track', ['token' => $order->tracking_token]))
            ->assertOk()
            ->assertDontSee('Bayar dengan QRIS')
            ->assertSee('Pembayaran QRIS belum tersedia saat ini');

        $this->assertDatabaseCount('order_gateway_payment_attempts', 0);
        Http::assertNothingSent();
    }

    public function test_legacy_failed_qris_attempt_is_reconciled_before_customer_can_retry(): void
    {
        [$order, $tenant] = $this->orderWithPublicQrisEnabled();
        $method = TenantPaymentMethod::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', 'midtrans')
            ->firstOrFail();

        $attempt = OrderGatewayPaymentAttempt::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $order->branch_id,
            'order_id' => $order->getKey(),
            'payment_method_id' => $method->getKey(),
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'provider_reference' => 'legacy-qris-'.\Illuminate\Support\Str::ulid(),
            'provider_transaction_id' => 'legacy-midtrans-transaction',
            'amount' => $order->balanceDue(),
            'currency' => 'IDR',
            'status' => OrderGatewayPaymentAttempt::STATUS_FAILED,
            'payment_type' => 'qris',
            'expires_at' => now()->addMinutes(10),
            'failure_reason' => 'QRIS transaction creation failed.',
        ]);

        Http::fake([
            '*' => Http::response([
                'order_id' => $attempt->provider_reference,
                'transaction_id' => 'legacy-midtrans-transaction',
                'gross_amount' => number_format((float) $attempt->amount, 2, '.', ''),
                'currency' => 'IDR',
                'payment_type' => 'qris',
                'transaction_status' => 'pending',
                'expiry_time' => now()->addMinutes(10)->toIso8601String(),
            ]),
        ]);

        $trackingUrl = route('customer.orders.track', ['token' => $order->tracking_token]);
        $this->get($trackingUrl)
            ->assertOk()
            ->assertSee('Scan QRIS untuk membayar');

        $this->assertDatabaseHas('order_gateway_payment_attempts', [
            'id' => $attempt->getKey(),
            'status' => OrderGatewayPaymentAttempt::STATUS_PENDING,
        ]);

        $this->post(route('customer.orders.track.qris.start', ['token' => $order->tracking_token]))
            ->assertRedirect($trackingUrl);

        $this->assertDatabaseCount('order_gateway_payment_attempts', 1);
        Http::assertSentCount(2); // One status lookup on page load and one on the retry click.
        Http::assertNotSent(fn (\Illuminate\Http\Client\Request $request): bool => $request->method() === 'POST');
    }

    public function test_tracking_page_keeps_public_relations_after_qris_refresh_for_other_tenant_staff(): void
    {
        // Regression (Codex review on PR #399): when a QRIS attempt is
        // reconciled, $order->refresh() reloads the already-loaded branch /
        // courierTasks / statusLogs relations through their normal tenant
        // scopes. For a visitor logged in as staff of another tenant that
        // dropped the public tracking details (and, once the attempt turned
        // terminal, the null branch suppressed the QRIS retry button). The
        // public relation constraints must be reapplied after the refresh.
        [$order, $tenant] = $this->orderWithPublicQrisEnabled();
        $method = TenantPaymentMethod::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', 'midtrans')
            ->firstOrFail();
        $branchName = Branch::query()
            ->withoutGlobalScopes()
            ->whereKey($order->branch_id)
            ->value('name');

        $attempt = OrderGatewayPaymentAttempt::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $order->branch_id,
            'order_id' => $order->getKey(),
            'payment_method_id' => $method->getKey(),
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'provider_reference' => 'pending-qris-'.\Illuminate\Support\Str::ulid(),
            'provider_transaction_id' => 'pending-midtrans-transaction',
            'amount' => $order->balanceDue(),
            'currency' => 'IDR',
            'status' => OrderGatewayPaymentAttempt::STATUS_PENDING,
            'payment_type' => 'qris',
            'expires_at' => now()->addMinutes(10),
        ]);

        Http::fake([
            '*' => Http::response([
                'order_id' => $attempt->provider_reference,
                'transaction_id' => 'pending-midtrans-transaction',
                'gross_amount' => number_format((float) $attempt->amount, 2, '.', ''),
                'currency' => 'IDR',
                'payment_type' => 'qris',
                'transaction_status' => 'pending',
                'expiry_time' => now()->addMinutes(10)->toIso8601String(),
            ]),
        ]);

        $otherTenant = Tenant::factory()->create();
        $otherStaff = User::factory()->for($otherTenant)->withRole('cashier')->create();

        $this->actingAs($otherStaff)
            ->get(route('customer.orders.track', ['token' => $order->tracking_token]))
            ->assertOk()
            ->assertSee($order->invoice_no)
            ->assertSee($branchName)
            ->assertSee('Scan QRIS untuk membayar');
    }

    public function test_other_tenant_staff_visitor_can_start_qris_from_tracking_link(): void
    {
        // The tracking token authorizes QRIS creation, not the visitor's
        // session: being logged in as staff of another tenant must not make
        // the tenant saving guard reject the new payment attempt.
        [$order] = $this->orderWithPublicQrisEnabled();
        $amount = (int) round((float) $order->balanceDue());

        Http::fake(fn (\Illuminate\Http\Client\Request $request) => Http::response([
            'status_code' => '201',
            'transaction_id' => 'other-tenant-visitor-qris',
            'order_id' => $request['transaction_details']['order_id'],
            'gross_amount' => number_format($amount, 2, '.', ''),
            'currency' => 'IDR',
            'payment_type' => 'qris',
            'transaction_status' => 'pending',
            'qr_string' => '000201010212CUSTOMERTRACKING',
            'acquirer' => 'gopay',
        ], 201));

        $otherTenant = Tenant::factory()->create();
        $otherStaff = User::factory()->for($otherTenant)->withRole('cashier')->create();

        $this->actingAs($otherStaff)
            ->post(route('customer.orders.track.qris.start', ['token' => $order->tracking_token]))
            ->assertRedirect(route('customer.orders.track', ['token' => $order->tracking_token]))
            ->assertSessionMissing('qris_error');

        $this->assertDatabaseCount('order_gateway_payment_attempts', 1);
        $attempt = OrderGatewayPaymentAttempt::query()
            ->withoutGlobalScope('tenant')
            ->firstOrFail();
        $this->assertSame($order->tenant_id, $attempt->tenant_id);
        $this->assertSame('pending', $attempt->status);
    }

    public function test_other_tenant_staff_visitor_can_reconcile_settled_qris_from_tracking_link(): void
    {
        // Regression (Codex review on PR #399): settlement reconciliation
        // posts accounting journals via CreateJournal, which rejected the
        // journal because the visitor was logged in as staff of another
        // tenant, rolling the whole reconciliation back. The tracking-token
        // flow must reconcile exactly like the unauthenticated webhook.
        [$order, $tenant] = $this->orderWithPublicQrisEnabled();
        $method = TenantPaymentMethod::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', 'midtrans')
            ->firstOrFail();

        $attempt = OrderGatewayPaymentAttempt::query()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $order->branch_id,
            'order_id' => $order->getKey(),
            'payment_method_id' => $method->getKey(),
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'provider_reference' => 'settled-qris-'.\Illuminate\Support\Str::ulid(),
            'provider_transaction_id' => 'settled-midtrans-transaction',
            'amount' => $order->balanceDue(),
            'currency' => 'IDR',
            'status' => OrderGatewayPaymentAttempt::STATUS_PENDING,
            'payment_type' => 'qris',
            'expires_at' => now()->addMinutes(10),
        ]);

        Http::fake([
            '*' => Http::response([
                'order_id' => $attempt->provider_reference,
                'transaction_id' => 'settled-midtrans-transaction',
                'gross_amount' => number_format((float) $attempt->amount, 2, '.', ''),
                'currency' => 'IDR',
                'payment_type' => 'qris',
                'transaction_status' => 'settlement',
                'settlement_time' => now()->toDateTimeString(),
            ]),
        ]);

        $otherTenant = Tenant::factory()->create();
        $otherStaff = User::factory()->for($otherTenant)->withRole('cashier')->create();

        $this->actingAs($otherStaff)
            ->get(route('customer.orders.track', ['token' => $order->tracking_token]))
            ->assertOk()
            ->assertSee($order->invoice_no);

        $this->assertDatabaseHas('order_gateway_payment_attempts', [
            'id' => $attempt->getKey(),
            'status' => OrderGatewayPaymentAttempt::STATUS_SETTLED,
        ]);
        $this->assertDatabaseHas('payments', [
            'tenant_id' => $tenant->id,
            'order_id' => $order->getKey(),
            'idempotency_key' => 'midtrans:'.$attempt->getKey(),
        ]);
        $this->assertSame('paid', $order->fresh()->payment_status?->value);
        $this->assertDatabaseHas('journals', [
            'tenant_id' => $tenant->id,
            'reference_type' => 'payment',
        ]);
    }

    public function test_midtrans_connection_failure_does_not_return_a_server_error_to_customer(): void
    {
        [$order] = $this->orderWithPublicQrisEnabled();

        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('Midtrans connection timed out.');
        });

        $this->post(route('customer.orders.track.qris.start', ['token' => $order->tracking_token]))
            ->assertRedirect(route('customer.orders.track', ['token' => $order->tracking_token]))
            ->assertSessionHas('qris_error');

        $this->assertDatabaseCount('order_gateway_payment_attempts', 1);
        $this->assertDatabaseHas('order_gateway_payment_attempts', [
            'order_id' => $order->getKey(),
            'status' => OrderGatewayPaymentAttempt::STATUS_CREATING,
        ]);
    }

    /**
     * @return array{Order, Tenant}
     */
    private function orderWithPublicQrisEnabled(string $servicePrice = '10000'): array
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create();
        $service = Service::factory()->for($tenant)->create(['price' => $servicePrice]);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        $order = app(CreateOrder::class)->handle(
            branch: $branch,
            user: $owner,
            customerId: $customer->id,
            items: [['service_id' => $service->id, 'quantity' => 1]],
        );

        app(EnsureTenantPaymentMethods::class)->handle($tenant);

        TenantPaymentMethod::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', 'midtrans')
            ->update([
                'category' => 'gateway',
                'processing_type' => 'gateway',
                'is_active' => true,
                'available_to_all_branches' => true,
            ]);

        $method = TenantPaymentMethod::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenant->id)
            ->where('code', 'midtrans')
            ->firstOrFail();

        $configuration = TenantPaymentGatewayConfiguration::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'server_key' => 'sandbox-server-secret',
            'signature_secret_key' => 'sandbox-signature-secret',
            'is_active' => true,
        ]);

        $freshMethod = $method->fresh();
        $freshBranch = $branch->fresh();
        $freshOrder = $order->fresh();
        $freshTenant = $tenant->fresh();

        $this->assertSame('gateway', $freshMethod->category?->value);
        $this->assertSame('gateway', $freshMethod->processing_type);
        $this->assertTrue($freshMethod->is_active);
        $this->assertTrue($freshMethod->isAvailableAt($freshBranch));
        $this->assertTrue($freshBranch->is_active);
        $this->assertFalse($freshBranch->is_workshop);
        $this->assertTrue($freshTenant->is_active);
        $this->assertSame('received', $freshOrder->status?->value);
        $this->assertSame('unpaid', $freshOrder->payment_status?->value);
        $this->assertTrue($configuration->fresh()->is_active);
        $this->assertTrue($configuration->fresh()->isConfigured());
        $this->assertSame(number_format((float) $servicePrice, 2, '.', ''), $freshOrder->balanceDue());

        return [$order, $tenant];
    }


    public function test_customer_can_start_a_new_qris_only_after_midtrans_confirms_the_previous_attempt_expired(): void
    {
        [$order] = $this->orderWithPublicQrisEnabled();
        $amount = (int) round((float) $order->balanceDue());
        $chargeCount = 0;

        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($amount, &$chargeCount) {
            if ($request->method() === 'POST') {
                $chargeCount++;

                return Http::response([
                    'status_code' => '201',
                    'transaction_id' => 'customer-qris-transaction-'.$chargeCount,
                    'order_id' => $request['transaction_details']['order_id'],
                    'gross_amount' => number_format($amount, 2, '.', ''),
                    'currency' => 'IDR',
                    'payment_type' => 'qris',
                    'transaction_status' => 'pending',
                    'qr_string' => '000201010212CUSTOMERTRACKING',
                    'acquirer' => 'gopay',
                ], 201);
            }

            $segments = explode('/', trim((string) parse_url($request->url(), PHP_URL_PATH), '/'));
            $providerReference = $segments[count($segments) - 2];

            return Http::response([
                'order_id' => $providerReference,
                'transaction_id' => 'customer-qris-transaction-1',
                'gross_amount' => number_format($amount, 2, '.', ''),
                'currency' => 'IDR',
                'payment_type' => 'qris',
                'transaction_status' => 'expire',
                'expiry_time' => now()->subMinute()->toIso8601String(),
            ]);
        });

        $trackingUrl = route('customer.orders.track', ['token' => $order->tracking_token]);
        $startUrl = route('customer.orders.track.qris.start', ['token' => $order->tracking_token]);

        $this->post($startUrl)->assertRedirect($trackingUrl);
        $this->assertDatabaseCount('order_gateway_payment_attempts', 1);

        // The next attempt is allowed only after the provider reports "expire".
        $this->post($startUrl)->assertRedirect($trackingUrl);

        $attempts = \App\Models\OrderGatewayPaymentAttempt::query()
            ->withoutGlobalScope('tenant')
            ->where('order_id', $order->getKey())
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $attempts);
        $this->assertSame('expired', $attempts[0]->status);
        $this->assertTrue($attempts[0]->expires_at->isPast());
        $this->assertSame('pending', $attempts[1]->status);
        $this->assertSame(2, $chargeCount);
    }

}
