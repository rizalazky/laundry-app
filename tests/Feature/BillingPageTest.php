<?php

namespace Tests\Feature;

use App\Filament\App\Pages\Billing;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SubscriptionInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class BillingPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_owner_can_open_billing_page_and_create_initial_invoice(): void
    {
        [$tenant, $owner, $plan] = $this->makeTenantWithSubscription();

        Livewire::actingAs($owner)
            ->test(Billing::class)
            ->assertOk()
            ->set('billingInterval', 'monthly')
            ->call('startCheckout', $plan->id)
            ->assertHasNoErrors()
            ->assertSee('Konfirmasi Langganan')
            ->call('confirmCheckout')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('subscription_invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'type' => 'initial',
            'billing_interval' => 'monthly',
            'status' => 'issued',
        ]);
    }

    public function test_owner_can_select_a_different_active_plan_before_the_first_paid_period(): void
    {
        [$tenant, $owner, $currentPlan] = $this->makeTenantWithSubscription();
        $selectedPlan = Plan::query()->create([
            'code' => 'enterprise-'.Str::lower(Str::random(8)),
            'name' => 'Enterprise',
            'monthly_price' => '750000.00',
            'yearly_price' => '7500000.00',
            'currency' => 'IDR',
            'is_active' => true,
            'sort_order' => 2,
        ]);

        Livewire::actingAs($owner)
            ->test(Billing::class)
            ->assertOk()
            ->set('billingInterval', 'yearly')
            ->call('startCheckout', $selectedPlan->id)
            ->assertHasNoErrors()
            ->assertSee('Upgrade plan')
            ->assertSee('Konfirmasi Langganan')
            ->call('confirmCheckout')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('subscription_invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $selectedPlan->id,
            'type' => 'initial',
            'billing_interval' => 'yearly',
            'total_amount' => '7500000.00',
            'status' => 'issued',
        ]);
        $this->assertDatabaseMissing('subscription_invoices', [
            'tenant_id' => $tenant->id,
            'plan_id' => $currentPlan->id,
            'type' => 'initial',
        ]);
    }

    public function test_owner_can_redirect_to_midtrans_checkout_for_an_invoice(): void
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

        [$tenant, $owner, $plan] = $this->makeTenantWithSubscription();
        $this->actingAs($owner);
        $invoice = app(SubscriptionInvoiceService::class)->createInitialInvoice($tenant, $plan);

        Livewire::actingAs($owner)
            ->test(Billing::class)
            ->call('payInvoice', $invoice->id)
            ->assertRedirect('https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token');

        $this->assertDatabaseHas('subscription_payments', [
            'tenant_id' => $tenant->id,
            'subscription_invoice_id' => $invoice->id,
            'provider' => 'midtrans',
            'status' => 'pending',
        ]);
    }

    public function test_only_tenant_owner_can_access_billing_page(): void
    {
        [$tenant, $owner] = $this->makeTenantWithSubscription();
        $staff = User::factory()->for($tenant)->withRole('cashier')->create();

        $this->actingAs($owner);
        $this->assertTrue(Billing::canAccess());

        $this->actingAs($staff);
        $this->assertFalse(Billing::canAccess());
    }

    public function test_billing_page_only_displays_invoices_belonging_to_current_tenant(): void
    {
        [$tenantA, $ownerA, $planA] = $this->makeTenantWithSubscription();
        [$tenantB, $ownerB, $planB] = $this->makeTenantWithSubscription();

        $this->actingAs($ownerA);
        $invoiceA = app(SubscriptionInvoiceService::class)->createInitialInvoice($tenantA, $planA);
        $invoiceA->update(['total_amount' => '250000.50']);

        $this->actingAs($ownerB);
        $invoiceB = app(SubscriptionInvoiceService::class)->createInitialInvoice($tenantB, $planB);

        Livewire::actingAs($ownerA)
            ->test(Billing::class)
            ->assertSee($invoiceA->invoice_number)
            ->assertSee('IDR 250.000,50')
            ->assertSee('Bayar')
            ->assertDontSee($invoiceB->invoice_number);
    }

    public function test_billing_page_displays_active_pricing_plans_with_prices_and_features(): void
    {
        [, $owner, $plan] = $this->makeTenantWithSubscription();
        $plan->update(['monthly_price' => '250000.50']);

        PlanFeature::query()->create([
            'plan_id' => $plan->id,
            'feature_code' => 'max_outlets',
            'value' => 3,
        ]);

        PlanFeature::query()->create([
            'plan_id' => $plan->id,
            'feature_code' => 'custom_reports',
            'value' => true,
        ]);

        Plan::query()->create([
            'code' => 'hidden-plan',
            'name' => 'Hidden Plan',
            'monthly_price' => 999000,
            'currency' => 'IDR',
            'is_active' => false,
        ]);

        Livewire::actingAs($owner)
            ->test(Billing::class)
            ->assertOk()
            ->assertSee('Pilih paket yang tepat untuk bisnis laundry Anda')
            ->assertSee('Professional')
            ->assertSee('IDR 250.000,50')
            ->assertSee('Maksimal Outlet')
            ->assertSee('3')
            ->assertSee('Custom Reports')
            ->assertSee('Termasuk')
            ->assertSee('Paket saat ini')
            ->assertDontSee('Hidden Plan');
    }

    public function test_cheaper_plan_button_says_downgrade_not_upgrade(): void
    {
        // UAT-063: the plan button label must reflect the direction of the
        // change relative to the current paid plan.
        [, $owner] = $this->makeTenantWithSubscription();
        Subscription::query()->update([
            'status' => 'active',
            'current_period_start' => now()->subDays(5),
            'current_period_end' => now()->addDays(25),
        ]);
        Plan::query()->create([
            'code' => 'basic-'.Str::lower(Str::random(8)),
            'name' => 'Basic',
            'monthly_price' => '100000.00',
            'yearly_price' => '1000000.00',
            'currency' => 'IDR',
            'is_active' => true,
            'sort_order' => 0,
        ]);
        Plan::query()->create([
            'code' => 'enterprise-'.Str::lower(Str::random(8)),
            'name' => 'Enterprise',
            'monthly_price' => '750000.00',
            'yearly_price' => '7500000.00',
            'currency' => 'IDR',
            'is_active' => true,
            'sort_order' => 2,
        ]);

        Livewire::actingAs($owner)
            ->test(Billing::class)
            ->assertOk()
            ->assertSee('Downgrade plan')
            ->assertSee('Upgrade plan');
    }

    private function makeTenantWithSubscription(): array
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $plan = Plan::query()->create([
            'code' => 'plan-'.Str::lower(Str::random(8)),
            'name' => 'Professional',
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

    public function test_billing_page_rechecks_owner_access_on_every_livewire_request(): void
    {
        [, $owner] = $this->makeTenantWithSubscription();

        $component = Livewire::actingAs($owner)->test(Billing::class);

        $owner->update(['is_active' => false]);

        $component->set('billingInterval', 'yearly')->assertForbidden();
    }

    public function test_billing_rejects_a_stale_owner_deactivated_in_the_database(): void
    {
        [, $owner] = $this->makeTenantWithSubscription();

        $component = Livewire::actingAs($owner)->test(Billing::class);

        User::query()->whereKey($owner->getKey())->update(['is_active' => false]);

        $component->set('billingInterval', 'yearly')->assertForbidden();
    }

}
