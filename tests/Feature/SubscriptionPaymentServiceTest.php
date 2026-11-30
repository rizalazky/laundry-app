<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SubscriptionInvoiceService;
use App\Services\SubscriptionPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SubscriptionPaymentServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_start_midtrans_checkout_for_an_invoice(): void
    {
        config([
            'services.payment_gateway.driver' => 'midtrans',
            'services.midtrans.server_key' => 'sandbox-server-key',
            'services.midtrans.snap_base_url' => 'https://app.sandbox.midtrans.com',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-token',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token',
            ], 201),
        ]);

        [$tenant, $owner, $plan] = $this->makeTenantWithPlan();
        $this->actingAs($owner);

        $invoice = app(SubscriptionInvoiceService::class)->createInitialInvoice($tenant, $plan);
        $payment = app(SubscriptionPaymentService::class)->startPayment(
            invoice: $invoice,
            paymentMethod: 'bank_transfer',
            idempotencyKey: 'owner-invoice-payment-1',
        );

        $this->assertSame('midtrans', $payment->provider);
        $this->assertSame('SUBPAY-'.$tenant->id.'-'.$payment->id, $payment->provider_reference);
        $this->assertSame('https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token', $payment->payment_url);
        $this->assertSame('pending', $payment->status);
        $this->assertDatabaseHas('subscription_payments', [
            'id' => $payment->id,
            'tenant_id' => $tenant->id,
            'provider' => 'midtrans',
            'provider_reference' => $payment->provider_reference,
            'idempotency_key' => 'owner-invoice-payment-1',
        ]);

        $retry = app(SubscriptionPaymentService::class)->startPayment(
            invoice: $invoice,
            paymentMethod: 'bank_transfer',
            idempotencyKey: 'owner-invoice-payment-1',
        );

        $this->assertSame($payment->id, $retry->id);
        Http::assertSentCount(1);
    }


    public function test_failed_snap_checkout_can_be_retried_without_creating_another_payment_attempt(): void
    {
        config([
            'services.payment_gateway.driver' => 'midtrans',
            'services.midtrans.server_key' => 'sandbox-server-key',
            'services.midtrans.snap_base_url' => 'https://app.sandbox.midtrans.com',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::sequence()
                ->push(['message' => 'Temporary Snap outage.'], 503)
                ->push([
                    'token' => 'snap-retry-token',
                    'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-retry-token',
                ], 201),
        ]);

        [$tenant, $owner, $plan] = $this->makeTenantWithPlan();
        $this->actingAs($owner);
        $invoice = app(SubscriptionInvoiceService::class)->createInitialInvoice($tenant, $plan);

        try {
            app(SubscriptionPaymentService::class)->startPayment(
                invoice: $invoice,
                paymentMethod: 'bank_transfer',
                idempotencyKey: 'retry-after-snap-outage',
            );
            $this->fail('A failed Snap request must be surfaced to the caller.');
        } catch (RequestException) {
            $this->assertDatabaseCount('subscription_payments', 1);
        }

        $failedAttempt = SubscriptionPayment::query()->sole();
        $this->assertSame('pending', $failedAttempt->status);
        $this->assertNull($failedAttempt->provider_reference);
        $this->assertNull($failedAttempt->payment_url);

        $retry = app(SubscriptionPaymentService::class)->startPayment(
            invoice: $invoice,
            paymentMethod: 'bank_transfer',
            idempotencyKey: 'retry-after-snap-outage',
        );

        $this->assertSame($failedAttempt->id, $retry->id);
        $this->assertSame('pending', $retry->status);
        $this->assertSame('SUBPAY-'.$tenant->id.'-'.$failedAttempt->id, $retry->provider_reference);
        $this->assertSame(
            'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-retry-token',
            $retry->payment_url,
        );
        $this->assertDatabaseCount('subscription_payments', 1);
        Http::assertSentCount(2);
    }

    private function makeTenantWithPlan(): array
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $plan = Plan::query()->create([
            'code' => 'pro-'.Str::lower(Str::random(8)),
            'name' => 'Pro',
            'monthly_price' => '250000.00',
            'yearly_price' => '2500000.00',
            'currency' => 'IDR',
            'is_active' => true,
        ]);
        Subscription::query()->create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => 'trialing',
            'trial_starts_at' => now()->subDay(),
            'trial_ends_at' => now()->addDays(30),
        ]);

        return [$tenant, $owner, $plan];
    }
}
