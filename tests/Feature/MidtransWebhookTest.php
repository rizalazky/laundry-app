<?php

namespace Tests\Feature;

use App\Models\PaymentWebhookEvent;
use App\Models\Plan;
use App\Services\PaymentGateways\PaymentWebhookEventRecorder;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SubscriptionInvoiceService;
use App\Services\SubscriptionPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class MidtransWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.payment_gateway.driver' => 'midtrans',
            'services.midtrans.server_key' => 'webhook-server-key',
            'services.midtrans.signature_secret_key' => 'webhook-signature-secret',
            'services.midtrans.api_base_url' => 'https://api.sandbox.midtrans.com',
        ]);

        Http::preventStrayRequests();
    }

    public function test_valid_notification_is_verified_with_midtrans_and_activates_subscription(): void
    {
        [$tenant, $payment, $invoice] = $this->makePendingPayment();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$payment->provider_reference.'/status' => Http::response([
                'order_id' => $payment->provider_reference,
                'transaction_status' => 'settlement',
                'payment_type' => 'bank_transfer',
                'gross_amount' => '250000.00',
                'currency' => 'IDR',
                'settlement_time' => '2026-11-24 10:30:00',
            ]),
        ]);

        $response = $this->postJson(route('webhooks.midtrans'), $this->signedPayload($payment->provider_reference));

        $response->assertOk()->assertJsonPath('result', 'paid');

        $this->assertSame('succeeded', $payment->fresh()->status);
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertNotNull($invoice->fresh()->paid_at);
        $this->assertSame('active', $tenant->subscription()->firstOrFail()->fresh()->status);
        $this->assertTrue($tenant->fresh()->subscription_ends_at->equalTo($invoice->period_end));
        $event = PaymentWebhookEvent::query()->sole();
        $this->assertSame('midtrans', $event->provider);
        $this->assertSame('processed', $event->status);
        $this->assertSame('paid', $event->processing_result);
        $this->assertSame(1, $event->processing_attempts);
        $this->assertDatabaseHas('subscription_events', [
            'subscription_id' => $tenant->subscription()->value('id'),
            'event_type' => 'payment_received',
            'invoice_id' => $invoice->id,
        ]);
        $this->assertDatabaseHas('subscription_events', [
            'subscription_id' => $tenant->subscription()->value('id'),
            'event_type' => 'subscription_activated',
            'invoice_id' => $invoice->id,
        ]);
        $this->assertNotNull($event->signature_verified_at);
        $this->assertArrayNotHasKey('signature_key', $event->payload);
        Http::assertSentCount(1);
    }

    public function test_invalid_signature_is_rejected_without_calling_midtrans(): void
    {
        [, $payment] = $this->makePendingPayment();
        $payload = $this->signedPayload($payment->provider_reference);
        $payload['signature_key'] = str_repeat('0', 128);

        $this->postJson(route('webhooks.midtrans'), $payload)->assertForbidden();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, PaymentWebhookEvent::query()->count());
        Http::assertNothingSent();
    }

    public function test_server_key_signature_is_rejected_when_signature_secret_key_is_configured(): void
    {
        [, $payment] = $this->makePendingPayment();
        $payload = [
            'order_id' => $payment->provider_reference,
            'status_code' => '200',
            'gross_amount' => '250000.00',
        ];
        $payload['signature_key'] = hash(
            'sha512',
            $payload['order_id'].$payload['status_code'].$payload['gross_amount'].'webhook-server-key',
        );

        $this->postJson(route('webhooks.midtrans'), $payload)->assertForbidden();

        $this->assertSame('pending', $payment->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_notification_with_missing_required_fields_returns_bad_request(): void
    {
        $this->postJson(route('webhooks.midtrans'), [
            'order_id' => 'SUBPAY-missing-fields',
        ])->assertBadRequest();

        Http::assertNothingSent();
    }

    public function test_late_pending_notification_does_not_downgrade_failed_payment(): void
    {
        [, $payment] = $this->makePendingPayment();

        $payment->forceFill([
            'status' => 'failed',
            'failure_reason' => 'Payment was denied.',
        ])->save();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$payment->provider_reference.'/status' => Http::response([
                'order_id' => $payment->provider_reference,
                'transaction_status' => 'pending',
                'gross_amount' => '250000.00',
                'currency' => 'IDR',
            ]),
        ]);

        $this->postJson(route('webhooks.midtrans'), $this->signedPayload($payment->provider_reference))
            ->assertOk()
            ->assertJsonPath('result', 'stale_notification_ignored');

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame('Payment was denied.', $payment->fresh()->failure_reason);
    }

    public function test_successful_provider_status_with_wrong_amount_does_not_activate_subscription(): void
    {
        [$tenant, $payment, $invoice] = $this->makePendingPayment();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$payment->provider_reference.'/status' => Http::response([
                'order_id' => $payment->provider_reference,
                'transaction_status' => 'settlement',
                'gross_amount' => '249999.00',
                'currency' => 'IDR',
            ]),
        ]);

        $response = $this->postJson(route('webhooks.midtrans'), $this->signedPayload($payment->provider_reference));

        $response->assertOk()->assertJsonPath('result', 'amount_mismatch');
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame('trialing', $tenant->subscription()->firstOrFail()->status);
    }

    public function test_duplicate_success_notification_does_not_extend_subscription_twice(): void
    {
        [$tenant, $payment, $invoice] = $this->makePendingPayment();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$payment->provider_reference.'/status' => Http::response([
                'order_id' => $payment->provider_reference,
                'transaction_status' => 'settlement',
                'gross_amount' => '250000.00',
                'currency' => 'IDR',
                'settlement_time' => '2026-11-24 10:30:00',
            ]),
        ]);

        $payload = $this->signedPayload($payment->provider_reference);

        $this->postJson(route('webhooks.midtrans'), $payload)->assertOk();
        $periodEndAfterFirstNotification = $tenant->subscription()->firstOrFail()->fresh()->current_period_end;

        $this->postJson(route('webhooks.midtrans'), $payload)
            ->assertOk()
            ->assertJsonPath('result', 'already_processed');

        $this->assertTrue(
            $periodEndAfterFirstNotification->equalTo(
                $tenant->subscription()->firstOrFail()->fresh()->current_period_end,
            ),
        );
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame(1, PaymentWebhookEvent::query()->count());
        $this->assertSame(1, PaymentWebhookEvent::query()->sole()->processing_attempts);
        Http::assertSentCount(1);
    }

    public function test_pending_provider_status_does_not_mark_invoice_paid(): void
    {
        [$tenant, $payment, $invoice] = $this->makePendingPayment();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$payment->provider_reference.'/status' => Http::response([
                'order_id' => $payment->provider_reference,
                'transaction_status' => 'pending',
                'gross_amount' => '250000.00',
                'currency' => 'IDR',
            ]),
        ]);

        $this->postJson(route('webhooks.midtrans'), $this->signedPayload($payment->provider_reference))
            ->assertOk()
            ->assertJsonPath('result', 'pending');

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame('trialing', $tenant->subscription()->firstOrFail()->status);
    }


    public function test_signed_midtrans_dashboard_test_notification_is_acknowledged_without_reconciliation(): void
    {
        $payload = [
            'order_id' => 'payment_notif_test_M171656689_test-id',
            'status_code' => '200',
            'gross_amount' => '105000.00',
        ];

        $payload['signature_key'] = hash(
            'sha512',
            $payload['order_id'].$payload['status_code'].$payload['gross_amount'].'webhook-signature-secret',
        );

        $this->postJson(route('webhooks.midtrans'), $payload)
            ->assertOk()
            ->assertJsonPath('received', true)
            ->assertJsonPath('test', true);

        $event = PaymentWebhookEvent::query()->sole();
        $this->assertSame('ignored', $event->status);
        $this->assertSame('test_notification', $event->processing_result);
        Http::assertNothingSent();
    }



    public function test_concurrent_delivery_of_an_in_flight_event_requests_provider_retry(): void
    {
        [, $payment] = $this->makePendingPayment();
        $payload = $this->signedPayload($payment->provider_reference);
        $event = app(PaymentWebhookEventRecorder::class)->recordMidtrans($payload);

        $event->forceFill([
            'status' => 'processing',
            'processing_started_at' => now(),
        ])->save();

        $this->postJson(route('webhooks.midtrans'), $payload)
            ->assertServiceUnavailable()
            ->assertJsonPath('result', 'already_processing');

        $this->assertSame(0, $event->fresh()->processing_attempts);
        Http::assertNothingSent();
    }

    public function test_stale_processing_claim_can_be_recovered_by_provider_retry(): void
    {
        [, $payment] = $this->makePendingPayment();
        $payload = $this->signedPayload($payment->provider_reference);
        $event = app(PaymentWebhookEventRecorder::class)->recordMidtrans($payload);

        $event->forceFill([
            'status' => 'processing',
            'processing_started_at' => now()->subMinutes(6),
        ])->save();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$payment->provider_reference.'/status' => Http::response([
                'order_id' => $payment->provider_reference,
                'transaction_status' => 'pending',
                'gross_amount' => '250000.00',
                'currency' => 'IDR',
            ]),
        ]);

        $this->postJson(route('webhooks.midtrans'), $payload)
            ->assertOk()
            ->assertJsonPath('result', 'pending');

        $event->refresh();
        $this->assertSame('processed', $event->status);
        $this->assertSame(1, $event->processing_attempts);
    }

    public function test_failed_provider_reconciliation_is_persisted_and_can_be_retried(): void
    {
        [, $payment] = $this->makePendingPayment();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$payment->provider_reference.'/status' => Http::sequence()
                ->push(['message' => 'Temporary provider outage.'], 503)
                ->push([
                    'order_id' => $payment->provider_reference,
                    'transaction_status' => 'settlement',
                    'payment_type' => 'bank_transfer',
                    'gross_amount' => '250000.00',
                    'currency' => 'IDR',
                    'settlement_time' => '2026-11-24 10:30:00',
                ]),
        ]);

        $payload = $this->signedPayload($payment->provider_reference);

        $this->postJson(route('webhooks.midtrans'), $payload)->assertServerError();

        $event = PaymentWebhookEvent::query()->sole();
        $this->assertSame('failed', $event->status);
        $this->assertSame(1, $event->processing_attempts);
        $this->assertNotNull($event->last_error);

        $this->postJson(route('webhooks.midtrans'), $payload)
            ->assertOk()
            ->assertJsonPath('result', 'paid');

        $event->refresh();
        $this->assertSame('processed', $event->status);
        $this->assertSame(2, $event->processing_attempts);
        $this->assertNotNull($event->processed_at);
        $this->assertSame('succeeded', $payment->fresh()->status);
    }

    public function test_distinct_midtrans_transaction_statuses_have_distinct_event_fingerprints(): void
    {
        $recorder = app(PaymentWebhookEventRecorder::class);

        $base = [
            'order_id' => 'SUBPAY-STATUS-TRANSITIONS',
            'transaction_id' => 'midtrans-transaction-123',
            'status_code' => '200',
            'gross_amount' => '250000.00',
            'transaction_time' => '2026-11-25 10:00:00',
        ];

        $pending = $recorder->recordMidtrans([...$base, 'transaction_status' => 'pending']);
        $settled = $recorder->recordMidtrans([...$base, 'transaction_status' => 'settlement']);

        $this->assertNotSame($pending->provider_event_id, $settled->provider_event_id);
        $this->assertSame(2, PaymentWebhookEvent::query()->count());
    }


    public function test_failed_provider_status_keeps_invoice_unpaid_and_subscription_unchanged(): void
    {
        [$tenant, $payment, $invoice] = $this->makePendingPayment();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$payment->provider_reference.'/status' => Http::response([
                'order_id' => $payment->provider_reference,
                'transaction_status' => 'deny',
                'status_message' => 'Payment denied by bank.',
                'gross_amount' => '250000.00',
                'currency' => 'IDR',
            ]),
        ]);

        $this->postJson(route('webhooks.midtrans'), $this->signedPayload($payment->provider_reference))
            ->assertOk()
            ->assertJsonPath('result', 'failed');

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame('Payment denied by bank.', $payment->fresh()->failure_reason);
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertNull($invoice->fresh()->paid_at);
        $this->assertSame('trialing', $tenant->subscription()->firstOrFail()->fresh()->status);
        $this->assertDatabaseHas('subscription_events', [
            'subscription_id' => $tenant->subscription()->value('id'),
            'event_type' => 'payment_status_changed',
        ]);
    }

    public function test_paid_upgrade_purchase_flow_activates_new_plan_only_after_verified_payment(): void
    {
        [$tenant, $owner, $currentPlan, $targetPlan, $subscription] = $this->makeActivePlanPurchase(
            currentPrice: '100000.00',
            targetPrice: '200000.00',
        );
        $originalPeriodStart = $subscription->current_period_start->copy();
        $originalPeriodEnd = $subscription->current_period_end->copy();

        $providerReference = null;
        $amount = null;
        $this->fakeCheckoutAndSettlement($providerReference, $amount);

        $this->actingAs($owner);
        $invoice = app(SubscriptionInvoiceService::class)->createPlanPurchaseInvoice($tenant, $targetPlan);
        $this->assertSame('upgrade', $invoice->type);

        $payment = app(SubscriptionPaymentService::class)->startPayment(
            $invoice,
            'bank_transfer',
            'upgrade-e2e-'.$tenant->id,
        );
        $providerReference = $payment->provider_reference;
        $amount = $invoice->total_amount;

        $this->assertSame('pending', $payment->status);
        $this->assertSame($currentPlan->id, $subscription->fresh()->plan_id);

        $this->postJson(route('webhooks.midtrans'), $this->signedPayload($providerReference, $amount))
            ->assertOk()
            ->assertJsonPath('result', 'paid');

        $this->assertSame('succeeded', $payment->fresh()->status);
        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame($targetPlan->id, $subscription->fresh()->plan_id);
        $this->assertTrue($originalPeriodStart->equalTo($subscription->fresh()->current_period_start));
        $this->assertTrue($originalPeriodEnd->equalTo($subscription->fresh()->current_period_end));
        $this->assertDatabaseHas('subscription_events', [
            'subscription_id' => $subscription->id,
            'event_type' => 'plan_upgraded',
            'invoice_id' => $invoice->id,
        ]);
    }

    public function test_paid_renewal_purchase_extends_the_subscription_when_the_new_period_begins(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        [$tenant, $owner, $currentPlan, , $subscription] = $this->makeActivePlanPurchase(
            currentPrice: '100000.00',
            targetPrice: '200000.00',
        );
        $currentPeriodEnd = $subscription->current_period_end->copy();

        $providerReference = null;
        $amount = null;
        $this->fakeCheckoutAndSettlement($providerReference, $amount);

        $this->actingAs($owner);
        $invoice = app(SubscriptionInvoiceService::class)->createRenewalInvoice($tenant);
        $this->assertSame('renewal', $invoice->type);
        $this->assertSame($currentPlan->id, $invoice->plan_id);
        $this->assertTrue($invoice->period_start->equalTo($currentPeriodEnd));

        $payment = app(SubscriptionPaymentService::class)->startPayment(
            $invoice,
            'bank_transfer',
            'renewal-e2e-'.$tenant->id,
        );
        $providerReference = $payment->provider_reference;
        $amount = $invoice->total_amount;

        $this->postJson(route('webhooks.midtrans'), $this->signedPayload($providerReference, $amount))
            ->assertOk()
            ->assertJsonPath('result', 'paid');

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('succeeded', $payment->fresh()->status);
        $this->assertSame($currentPlan->id, $subscription->fresh()->plan_id);
        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertTrue($currentPeriodEnd->equalTo($subscription->fresh()->current_period_end));

        Carbon::setTestNow($invoice->period_start);
        $this->artisan('subscriptions:activate-paid-invoices')->assertSuccessful();

        $this->assertSame($currentPlan->id, $subscription->fresh()->plan_id);
        $this->assertTrue($invoice->period_start->equalTo($subscription->fresh()->current_period_start));
        $this->assertTrue($invoice->period_end->equalTo($subscription->fresh()->current_period_end));
        $this->assertTrue($tenant->fresh()->subscription_ends_at->equalTo($invoice->period_end));
        $this->assertDatabaseHas('subscription_events', [
            'subscription_id' => $subscription->id,
            'event_type' => 'subscription_renewed',
            'invoice_id' => $invoice->id,
        ]);
    }

    public function test_paid_cheaper_plan_purchase_waits_for_current_period_then_activates_via_scheduler(): void
    {
        [$tenant, $owner, $currentPlan, $targetPlan, $subscription] = $this->makeActivePlanPurchase(
            currentPrice: '200000.00',
            targetPrice: '100000.00',
        );
        $currentPeriodEnd = $subscription->current_period_end->copy();

        $providerReference = null;
        $amount = null;
        $this->fakeCheckoutAndSettlement($providerReference, $amount);

        $this->actingAs($owner);
        $invoice = app(SubscriptionInvoiceService::class)->createPlanPurchaseInvoice($tenant, $targetPlan);
        $this->assertSame('renewal', $invoice->type);
        $this->assertTrue($invoice->period_start->equalTo($currentPeriodEnd));

        $payment = app(SubscriptionPaymentService::class)->startPayment(
            $invoice,
            'bank_transfer',
            'future-plan-e2e-'.$tenant->id,
        );
        $providerReference = $payment->provider_reference;
        $amount = $invoice->total_amount;

        $this->postJson(route('webhooks.midtrans'), $this->signedPayload($providerReference, $amount))
            ->assertOk()
            ->assertJsonPath('result', 'paid');

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertSame('succeeded', $payment->fresh()->status);
        $this->assertSame($currentPlan->id, $subscription->fresh()->plan_id);
        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertTrue($currentPeriodEnd->equalTo($subscription->fresh()->current_period_end));

        Carbon::setTestNow($invoice->period_start);
        $this->artisan('subscriptions:activate-paid-invoices')->assertSuccessful();

        $this->assertSame($targetPlan->id, $subscription->fresh()->plan_id);
        $this->assertTrue($invoice->period_start->equalTo($subscription->fresh()->current_period_start));
        $this->assertTrue($invoice->period_end->equalTo($subscription->fresh()->current_period_end));
        $this->assertDatabaseHas('subscription_events', [
            'subscription_id' => $subscription->id,
            'event_type' => 'plan_changed',
            'invoice_id' => $invoice->id,
        ]);
    }

    private function fakeCheckoutAndSettlement(?string &$providerReference, ?string &$amount): void
    {
        config([
            'services.midtrans.snap_base_url' => 'https://app.sandbox.midtrans.com',
        ]);

        Http::fake(function (Request $request) use (&$providerReference, &$amount) {
            if (str_contains($request->url(), '/snap/v1/transactions')) {
                return Http::response([
                    'token' => 'snap-token',
                    'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token',
                ], 201);
            }

            if (str_contains($request->url(), '/status')) {
                return Http::response([
                    'order_id' => $providerReference,
                    'transaction_status' => 'settlement',
                    'payment_type' => 'bank_transfer',
                    'gross_amount' => $amount,
                    'currency' => 'IDR',
                    'settlement_time' => now()->toDateTimeString(),
                ]);
            }

            return Http::response([], 404);
        });
    }

    private function makeActivePlanPurchase(string $currentPrice, string $targetPrice): array
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $currentPlan = $this->makePlan($currentPrice, 'Current');
        $targetPlan = $this->makePlan($targetPrice, 'Target');
        $subscription = Subscription::query()->create([
            'tenant_id' => $tenant->id,
            'plan_id' => $currentPlan->id,
            'status' => 'active',
            'current_period_start' => now()->subDays(15),
            'current_period_end' => now()->addDays(15),
        ]);

        return [$tenant, $owner, $currentPlan, $targetPlan, $subscription];
    }

    private function makePlan(string $price, string $prefix): Plan
    {
        return Plan::query()->create([
            'code' => Str::lower($prefix).'-'.Str::lower(Str::random(8)),
            'name' => $prefix,
            'monthly_price' => $price,
            'yearly_price' => (string) ((float) $price * 10),
            'currency' => 'IDR',
            'is_active' => true,
        ]);
    }

    private function makePendingPayment(): array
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

        $subscription = Subscription::query()->create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => 'trialing',
            'trial_starts_at' => now()->subDay(),
            'trial_ends_at' => now()->addDays(5),
        ]);

        $invoice = SubscriptionInvoice::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_id' => $subscription->id,
            'plan_id' => $plan->id,
            'invoice_number' => 'SUB-'.$tenant->id.'-'.Str::upper(Str::random(8)),
            'type' => 'initial',
            'plan_code_snapshot' => $plan->code,
            'plan_name_snapshot' => $plan->name,
            'billing_interval' => 'monthly',
            'unit_price_snapshot' => '250000.00',
            'subtotal' => '250000.00',
            'discount_amount' => '0.00',
            'total_amount' => '250000.00',
            'currency' => 'IDR',
            'status' => 'pending',
            'period_start' => now()->addDays(5),
            'period_end' => now()->addDays(5)->addMonth(),
        ]);

        $payment = SubscriptionPayment::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_invoice_id' => $invoice->id,
            'provider' => 'midtrans',
            'provider_reference' => 'SUBPAY-'.$tenant->id.'-'.Str::random(12),
            'amount' => '250000.00',
            'status' => 'pending',
        ]);

        return [$tenant, $payment, $invoice];
    }

    private function signedPayload(string $orderId, string $grossAmount = '250000.00'): array
    {
        $payload = [
            'order_id' => $orderId,
            'status_code' => '200',
            'gross_amount' => $grossAmount,
        ];

        $payload['signature_key'] = hash(
            'sha512',
            $payload['order_id'].$payload['status_code'].$payload['gross_amount'].'webhook-signature-secret',
        );

        return $payload;
    }
}
