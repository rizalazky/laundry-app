<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\RecordPayment;
use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Filament\App\Resources\PaymentMethods\Pages\EditPaymentMethod;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Journal;
use App\Models\Order;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\Payment;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\TenantPaymentGatewayConfiguration;
use App\Models\TenantPaymentMethod;
use App\Models\User;
use App\Services\PaymentGateways\TenantOrderMidtransPaymentService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

class TenantPaymentMethodCatalogTest extends TestCase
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
        $this->service = Service::factory()->for($this->tenant)->create(['price' => 10000]);
    }

    private function createOrder(?Branch $branch = null): Order
    {
        return app(CreateOrder::class)->handle(
            branch: $branch ?? $this->branch,
            user: $this->cashier,
            customerId: $this->customer->getKey(),
            items: [['service_id' => $this->service->getKey(), 'quantity' => 1]],
        );
    }

    public function test_new_tenants_receive_the_builtin_manual_payment_catalog(): void
    {
        $methods = TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->orderBy('code')
            ->get()
            ->keyBy('code');

        $this->assertSame(
            ['cash', 'edc_credit', 'edc_debit', 'midtrans', 'qris', 'transfer'],
            $methods->keys()->all(),
        );

        foreach ($methods as $code => $method) {
            if ($code === 'midtrans') {
                continue;
            }

            $this->assertTrue($method->is_builtin, $code.' should be built-in.');
            $this->assertTrue($method->is_active, $code.' should be active.');
            $this->assertTrue($method->available_to_all_branches, $code.' should be available to all outlets.');
            $this->assertSame('manual', $method->processing_type, $code.' should be manual.');
        }

        $this->assertTrue($methods['midtrans']->is_builtin);
        $this->assertFalse($methods['midtrans']->is_active);
        $this->assertSame('gateway', $methods['midtrans']->processing_type);
    }

    public function test_builtin_midtrans_method_can_be_activated_when_disabled_category_is_omitted_from_form_state(): void
    {
        $owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();
        $method = TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', 'midtrans')
            ->firstOrFail();

        $this->actingAs($owner);

        // Filament does not dehydrate disabled fields, including the built-in
        // Payment Gateway category. The edit handler must use the model value.
        $page = app(EditPaymentMethod::class);
        $update = new ReflectionMethod(EditPaymentMethod::class, 'handleRecordUpdate');
        $update->setAccessible(true);

        $updated = $update->invoke($page, $method, [
            'name' => $method->name,
            'processing_type' => 'gateway',
            'available_to_all_branches' => true,
            'is_active' => true,
        ]);

        $this->assertTrue($updated->fresh()->is_active);
        $this->assertSame('gateway', $updated->fresh()->category->value);
        $this->assertSame('gateway', $updated->fresh()->processing_type);
    }

    public function test_payment_ledger_keeps_method_name_and_details_snapshot_after_catalog_edit(): void
    {
        $method = TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', 'transfer')
            ->firstOrFail();

        $method->forceFill([
            'name' => 'Transfer BCA',
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder' => 'Laundry Owner',
            'instructions' => 'Cantumkan nomor invoice.',
        ])->save();

        $payment = app(RecordPayment::class)->handle(
            order: $this->createOrder(),
            amount: 5000,
            method: $method,
            user: $this->cashier,
        );

        $method->forceFill([
            'name' => 'Transfer Bank',
            'bank_name' => 'Bank Baru',
            'account_number' => '999999',
        ])->save();

        $payment->refresh();

        $this->assertSame('Transfer BCA', $payment->method_name_snapshot);
        $this->assertSame('BCA', $payment->method_details_snapshot['bank_name']);
        $this->assertSame('1234567890', $payment->method_details_snapshot['account_number']);
        $this->assertSame('Cantumkan nomor invoice.', $payment->method_details_snapshot['instructions']);
        $this->assertSame(PaymentMethod::Transfer, $payment->method);
    }

    public function test_payment_method_must_be_available_at_the_order_outlet(): void
    {
        $method = TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', 'transfer')
            ->firstOrFail();

        $method->forceFill(['available_to_all_branches' => false])->save();
        $method->syncAvailableBranches([$this->branch->getKey()]);

        $otherBranch = Branch::factory()->for($this->tenant)->create(['code' => 'DGO']);
        $this->cashier->branches()->attach($otherBranch);
        $otherOrder = $this->createOrder($otherBranch);

        try {
            app(RecordPayment::class)->handle(
                order: $otherOrder,
                amount: 5000,
                method: $method,
                user: $this->cashier,
            );

            $this->fail('A method unavailable at this outlet must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame('Metode pembayaran tidak tersedia di outlet ini.', $exception->getMessage());
        }

        $this->assertSame(0, Payment::query()->where('order_id', $otherOrder->getKey())->count());
    }

    public function test_inactive_or_foreign_tenant_payment_methods_are_rejected(): void
    {
        $order = $this->createOrder();
        $inactive = TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', 'cash')
            ->firstOrFail();

        $inactive->forceFill(['is_active' => false])->save();

        try {
            app(RecordPayment::class)->handle(
                order: $order,
                amount: 1000,
                method: $inactive,
                user: $this->cashier,
            );

            $this->fail('Inactive methods must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame('Metode pembayaran tidak tersedia atau sudah dinonaktifkan.', $exception->getMessage());
        }

        $foreignTenant = Tenant::factory()->create();
        $foreignMethod = TenantPaymentMethod::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $foreignTenant->getKey())
            ->where('code', 'cash')
            ->firstOrFail();

        try {
            app(RecordPayment::class)->handle(
                order: $order,
                amount: 1000,
                method: $foreignMethod,
                user: $this->cashier,
            );

            $this->fail('Foreign tenant methods must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame('Metode pembayaran tidak tersedia atau sudah dinonaktifkan.', $exception->getMessage());
        }

        $this->assertSame(0, Payment::query()->where('order_id', $order->getKey())->count());
    }

    public function test_custom_other_category_can_be_recorded_and_posted_to_accounting(): void
    {
        $method = TenantPaymentMethod::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'code' => 'custom_other_123',
            'name' => 'Pembayaran Manual Lainnya',
            'category' => PaymentMethod::Other,
            'processing_type' => 'manual',
            'available_to_all_branches' => true,
            'is_builtin' => false,
            'is_active' => true,
        ]);

        $payment = app(RecordPayment::class)->handle(
            order: $this->createOrder(),
            amount: 5000,
            method: $method,
            user: $this->cashier,
        );

        $this->assertSame(PaymentMethod::Other, $payment->method);
        $this->assertSame('Pembayaran Manual Lainnya', $payment->method_name_snapshot);
    }

    public function test_refund_can_reference_a_method_that_has_since_been_deactivated(): void
    {
        $method = TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', 'cash')
            ->firstOrFail();

        $order = $this->createOrder();
        app(RecordPayment::class)->handle(
            order: $order,
            amount: 5000,
            method: $method,
            user: $this->cashier,
        );

        $method->forceFill(['is_active' => false])->save();
        $owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();

        $refund = app(RecordPayment::class)->handle(
            order: $order->fresh(),
            amount: 2000,
            method: $method,
            user: $owner,
            type: PaymentType::Refund,
        );

        $this->assertSame('Tunai', $refund->method_name_snapshot);
        // UAT-027: refund is a sales return; paid_amount stays gross.
        $this->assertSame('5000.00', $order->fresh()->paid_amount);
        $this->assertSame('3000.00', $order->fresh()->netPaidAmount());
    }

    public function test_settled_tenant_midtrans_webhook_posts_one_order_payment(): void
    {
        Http::preventStrayRequests();

        $order = $this->createOrder();
        $method = TenantPaymentMethod::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('code', 'midtrans')
            ->firstOrFail();
        $method->forceFill(['is_active' => true])->save();

        TenantPaymentGatewayConfiguration::query()->create([
            'tenant_id' => $this->tenant->getKey(),
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'server_key' => 'tenant-server-key',
            'client_key' => 'tenant-client-key',
            'signature_secret_key' => 'tenant-signature-secret',
            'is_active' => true,
        ]);

        $providerReference = null;
        $amount = null;

        Http::fake(function (Request $request) use (&$providerReference, &$amount) {
            if (str_contains($request->url(), '/v2/charge')) {
                $payload = $request->data();

                return Http::response([
                    'status_code' => '201',
                    'transaction_id' => 'tenant-qris-transaction',
                    'order_id' => $payload['transaction_details']['order_id'],
                    'gross_amount' => number_format((float) $payload['transaction_details']['gross_amount'], 2, '.', ''),
                    'currency' => 'IDR',
                    'payment_type' => 'qris',
                    'transaction_status' => 'pending',
                    'actions' => [[
                        'name' => 'generate-qr-code',
                        'method' => 'GET',
                        'url' => 'https://api.sandbox.midtrans.com/v2/qris/tenant-qris-transaction/qr-code',
                    ]],
                    'qr_string' => '000201010212TESTQRIS',
                    'acquirer' => 'gopay',
                ], 201);
            }

            if (str_contains($request->url(), '/status')) {
                return Http::response([
                    'order_id' => $providerReference,
                    'transaction_status' => 'settlement',
                    'payment_type' => 'qris',
                    'gross_amount' => $amount,
                    'currency' => 'IDR',
                    'settlement_time' => now()->toDateTimeString(),
                ]);
            }

            return Http::response([], 404);
        });

        $checkout = app(TenantOrderMidtransPaymentService::class)->start(
            order: $order,
            method: $method,
            user: $this->cashier,
        );

        /** @var OrderGatewayPaymentAttempt $attempt */
        $attempt = $checkout['attempt'];
        $providerReference = $attempt->provider_reference;
        $amount = $attempt->amount;

        $payload = [
            'order_id' => $providerReference,
            'status_code' => '200',
            'gross_amount' => $amount,
        ];
        $payload['signature_key'] = hash(
            'sha512',
            $payload['order_id'].$payload['status_code'].$payload['gross_amount'].'tenant-signature-secret',
        );

        $this->postJson(route('webhooks.midtrans'), $payload)
            ->assertOk()
            ->assertJsonPath('result', 'paid');

        $this->assertSame('settled', $attempt->fresh()->status);
        $this->assertSame('10000.00', $order->fresh()->paid_amount);
        $payment = Payment::query()
            ->where('order_id', $order->getKey())
            ->sole();

        $this->assertSame(PaymentMethod::Gateway, $payment->method);
        $this->assertSame('QRIS (Midtrans)', $payment->method_name_snapshot);
        $this->assertSame('10000.00', $payment->amount);
        $this->assertSame('midtrans:'.$attempt->getKey(), $payment->idempotency_key);

        $journal = Journal::query()
            ->where('tenant_id', $this->tenant->getKey())
            ->where('reference_type', 'payment')
            ->where('reference_id', $payment->getKey())
            ->with('entries.account')
            ->sole();

        $this->assertSame(
            [
                '1020' => ['debit' => '10000.00', 'credit' => '0.00'],
                '1100' => ['debit' => '0.00', 'credit' => '10000.00'],
            ],
            $journal->entries->mapWithKeys(fn ($entry): array => [
                $entry->account->code => [
                    'debit' => $entry->debit,
                    'credit' => $entry->credit,
                ],
            ])->sortKeys()->all(),
        );

        $this->postJson(route('webhooks.midtrans'), $payload)
            ->assertOk()
            ->assertJsonPath('result', 'already_processed');

        $this->assertSame(1, Payment::query()->where('order_id', $order->getKey())->count());
        Http::assertSentCount(2);
    }
}
