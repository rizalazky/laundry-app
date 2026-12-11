<?php

namespace Tests\Feature;

use App\Filament\App\Pages\Billing;
use App\Filament\Pages\SubscriptionCheckoutMonitoring;
use App\Models\Plan;
use App\Models\ScheduledSubscriptionPlanChange;
use App\Models\Subscription;
use App\Models\SubscriptionCheckoutSession;
use App\Models\SubscriptionInvoice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SubscriptionCheckoutService;
use App\Services\SubscriptionInvoiceActivationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SubscriptionCheckoutFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_initial_checkout_creates_no_invoice_until_owner_confirms_and_confirmation_is_idempotent(): void
    {
        Carbon::setTestNow('2026-12-11 09:00:00');
        [$tenant, $owner, $plan, $subscription] = $this->makeSubscription();

        $this->actingAs($owner);
        $service = app(SubscriptionCheckoutService::class);
        $session = $service->start($plan->id, 'monthly');

        $this->assertSame('review', $session->status);
        $this->assertSame('initial', $session->change_type);
        $this->assertSame('100000.00', $session->quote_snapshot['amount_due_now']);
        $this->assertDatabaseMissing('subscription_invoices', ['tenant_id' => $tenant->id]);

        $confirmed = $service->confirm($session->id);
        $duplicate = $service->confirm($session->id);

        $this->assertSame('invoice_created', $confirmed->status);
        $this->assertSame($confirmed->invoice_id, $duplicate->invoice_id);
        $this->assertSame(1, SubscriptionInvoice::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame('trialing', $subscription->fresh()->status);
    }

    public function test_upgrade_review_shows_prorated_amount_and_creates_invoice_only_after_confirmation(): void
    {
        Carbon::setTestNow('2026-12-11 09:00:00');
        [$tenant, $owner, $currentPlan, $subscription] = $this->makeSubscription('active', '200000.00');
        $subscription->forceFill([
            'current_period_start' => now()->subDays(15),
            'current_period_end' => now()->addDays(15),
        ])->save();
        $targetPlan = $this->makePlan('400000.00', 'Pro');

        $this->actingAs($owner);
        $service = app(SubscriptionCheckoutService::class);
        Livewire::actingAs($owner)
            ->test(Billing::class)
            ->call('startCheckout', $targetPlan->id)
            ->assertHasNoErrors()
            ->assertSee('Sisa masa aktif paket Anda saat ini akan otomatis dikreditkan ke tagihan upgrade.')
            ->assertSee('Kredit Prorata (Sisa Periode)')
            ->assertSee('100.000')
            ->call('cancelCheckout');

        $session = $service->start($targetPlan->id, 'monthly');

        $this->assertSame('upgrade', $session->change_type);
        $this->assertSame('200000.00', $session->quote_snapshot['prorated_subtotal']);
        $this->assertSame('100000.00', $session->quote_snapshot['prorate_credit']);
        $this->assertSame('100000.00', $session->quote_snapshot['amount_due_now']);
        $this->assertDatabaseMissing('subscription_invoices', ['tenant_id' => $tenant->id]);

        $confirmed = $service->confirm($session->id);

        $this->assertSame('invoice_created', $confirmed->status);
        $this->assertSame('upgrade', $confirmed->invoice->type);
        $this->assertSame('100000.00', $confirmed->invoice->total_amount);
        $this->assertSame($currentPlan->id, $subscription->fresh()->plan_id);
    }

    public function test_downgrade_is_scheduled_without_upfront_invoice_and_invoice_is_created_at_effective_date(): void
    {
        Carbon::setTestNow('2026-12-11 09:00:00');
        [$tenant, $owner, $currentPlan, $subscription] = $this->makeSubscription('active', '300000.00');
        $subscription->forceFill([
            'current_period_start' => now()->subDays(15),
            'current_period_end' => now()->addDays(15),
        ])->save();
        $targetPlan = $this->makePlan('100000.00', 'Basic');

        $this->actingAs($owner);
        $service = app(SubscriptionCheckoutService::class);
        $session = $service->start($targetPlan->id, 'monthly');

        $this->assertSame('downgrade', $session->change_type);
        $this->assertSame('0.00', $session->quote_snapshot['amount_due_now']);
        $this->assertSame('100000.00', $session->quote_snapshot['next_period_amount']);

        $confirmed = $service->confirm($session->id);

        $this->assertSame('scheduled', $confirmed->status);
        $this->assertDatabaseMissing('subscription_invoices', ['tenant_id' => $tenant->id]);
        $this->assertSame($currentPlan->id, $subscription->fresh()->plan_id);

        $scheduled = ScheduledSubscriptionPlanChange::query()->sole();
        $this->assertSame('scheduled', $scheduled->status);
        $this->assertTrue($scheduled->effective_at->equalTo($subscription->current_period_end));

        Carbon::setTestNow($scheduled->effective_at);
        $this->artisan('subscriptions:create-due-downgrade-invoices')->assertSuccessful();

        $invoice = SubscriptionInvoice::query()->sole();
        $this->assertSame('renewal', $invoice->type);
        $this->assertSame('100000.00', $invoice->total_amount);
        $this->assertTrue($invoice->period_start->equalTo($scheduled->effective_at));
        $this->assertSame('invoice_created', $scheduled->fresh()->status);
        $this->assertSame($currentPlan->id, $subscription->fresh()->plan_id);

        $invoice->forceFill(['status' => 'paid', 'paid_at' => now()])->save();
        $this->assertSame('activated', app(SubscriptionInvoiceActivationService::class)->activateIfDue($invoice));
        $this->assertSame($targetPlan->id, $subscription->fresh()->plan_id);
        $this->assertSame('applied', $scheduled->fresh()->status);
    }

    public function test_checkout_requires_a_second_review_when_plan_price_changes_after_quote(): void
    {
        Carbon::setTestNow('2026-12-11 09:00:00');
        [$tenant, $owner, $plan] = $this->makeSubscription();

        $this->actingAs($owner);
        $service = app(SubscriptionCheckoutService::class);
        $session = $service->start($plan->id, 'monthly');

        $plan->update(['monthly_price' => '150000.00']);

        $revalidated = $service->confirm($session->id);

        $this->assertSame('quote_changed', $revalidated->status);
        $this->assertSame('150000.00', $revalidated->quote_snapshot['amount_due_now']);
        $this->assertDatabaseMissing('subscription_invoices', ['tenant_id' => $tenant->id]);

        $confirmed = $service->confirm($session->id);

        $this->assertSame('invoice_created', $confirmed->status);
        $this->assertSame('150000.00', $confirmed->invoice->total_amount);
    }

    public function test_idle_checkout_sessions_are_recorded_as_abandoned_not_cancelled(): void
    {
        Carbon::setTestNow('2026-12-11 09:00:00');
        [, $owner, $plan] = $this->makeSubscription();

        $this->actingAs($owner);
        $session = app(SubscriptionCheckoutService::class)->start($plan->id, 'monthly');

        Carbon::setTestNow(now()->addMinutes(31));
        $this->artisan('subscriptions:expire-checkout-sessions')->assertSuccessful();

        $this->assertSame('abandoned', $session->fresh()->status);
        $this->assertDatabaseHas('subscription_checkout_events', [
            'checkout_session_id' => $session->id,
            'event_type' => 'checkout_abandoned',
            'to_status' => 'abandoned',
        ]);
    }

    public function test_platform_admin_can_access_checkout_monitoring_but_tenant_owner_cannot(): void
    {
        [, $owner] = $this->makeSubscription();
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($owner);
        $this->assertFalse(SubscriptionCheckoutMonitoring::canAccess());

        Livewire::actingAs($admin)
            ->test(SubscriptionCheckoutMonitoring::class)
            ->assertOk();
    }

    private function makeSubscription(string $status = 'trialing', string $monthlyPrice = '100000.00'): array
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $plan = $this->makePlan($monthlyPrice, 'Current');
        $subscription = Subscription::query()->create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => $status,
            'trial_starts_at' => now()->subDay(),
            'trial_ends_at' => now()->addDays(10),
            'current_period_start' => $status === 'active' ? now()->subDays(15) : null,
            'current_period_end' => $status === 'active' ? now()->addDays(15) : null,
        ]);

        return [$tenant, $owner, $plan, $subscription];
    }

    private function makePlan(string $monthlyPrice, string $prefix): Plan
    {
        return Plan::query()->create([
            'code' => Str::lower($prefix).'-'.Str::lower(Str::random(8)),
            'name' => $prefix,
            'monthly_price' => $monthlyPrice,
            'yearly_price' => (string) ((float) $monthlyPrice * 10),
            'currency' => 'IDR',
            'is_active' => true,
        ]);
    }
}
