<?php

namespace Tests\Feature;

use App\Filament\Pages\SubscriptionInvoices;
use App\Filament\Pages\SubscriptionManagement;
use App\Filament\Pages\SubscriptionPayments;
use App\Filament\Pages\SubscriptionEvents;
use App\Filament\Pages\SubscriptionPaymentReviews;
use App\Filament\Pages\PaymentGatewayConfiguration;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class PlatformSubscriptionOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_tenantless_platform_admin_can_open_subscription_operations_pages(): void
    {
        $admin = User::factory()->superAdmin()->create();

        Livewire::actingAs($admin)->test(SubscriptionManagement::class)->assertOk();
        Livewire::actingAs($admin)->test(SubscriptionInvoices::class)->assertOk();
        Livewire::actingAs($admin)->test(SubscriptionPayments::class)->assertOk();
        Livewire::actingAs($admin)->test(SubscriptionEvents::class)->assertOk();
        Livewire::actingAs($admin)->test(SubscriptionPaymentReviews::class)->assertOk();
        Livewire::actingAs($admin)->test(PaymentGatewayConfiguration::class)->assertOk();
    }

    public function test_inactive_or_tenant_bound_super_admin_cannot_access_subscription_operations_pages(): void
    {
        $tenant = Tenant::factory()->create();
        $inactiveAdmin = User::factory()->superAdmin()->create(['is_active' => false]);
        $tenantBoundAdmin = User::factory()->superAdmin()->create(['tenant_id' => $tenant->id]);

        foreach ([
            SubscriptionManagement::class,
            SubscriptionInvoices::class,
            SubscriptionPayments::class,
            SubscriptionEvents::class,
            SubscriptionPaymentReviews::class,
            PaymentGatewayConfiguration::class,
        ] as $page) {
            $this->actingAs($inactiveAdmin);
            $this->assertFalse($page::canAccess());

            $this->actingAs($tenantBoundAdmin);
            $this->assertFalse($page::canAccess());
        }
    }



    public function test_gateway_configuration_page_shows_readiness_without_exposing_secrets(): void
    {
        $admin = User::factory()->superAdmin()->create();

        config([
            'services.payment_gateway.driver' => 'midtrans',
            'services.midtrans.server_key' => 'server-secret-value',
            'services.midtrans.client_key' => 'client-secret-value',
            'services.midtrans.signature_secret_key' => 'signature-secret-value',
            'services.midtrans.snap_base_url' => 'https://app.sandbox.midtrans.com',
            'services.midtrans.api_base_url' => 'https://api.sandbox.midtrans.com',
        ]);

        Livewire::actingAs($admin)
            ->test(PaymentGatewayConfiguration::class)
            ->assertOk()
            ->assertSee('MIDTRANS')
            ->assertSee('Sandbox')
            ->assertSee('Siap digunakan')
            ->assertSee('app.sandbox.midtrans.com')
            ->assertDontSee('server-secret-value')
            ->assertDontSee('client-secret-value')
            ->assertDontSee('signature-secret-value');
    }

    public function test_gateway_configuration_page_reports_missing_required_credentials(): void
    {
        $admin = User::factory()->superAdmin()->create();

        config([
            'services.payment_gateway.driver' => 'midtrans',
            'services.midtrans.server_key' => null,
            'services.midtrans.signature_secret_key' => null,
            'services.midtrans.snap_base_url' => 'https://app.sandbox.midtrans.com',
            'services.midtrans.api_base_url' => 'https://api.sandbox.midtrans.com',
        ]);

        Livewire::actingAs($admin)
            ->test(PaymentGatewayConfiguration::class)
            ->assertOk()
            ->assertSee('Belum siap')
            ->assertSee('Belum diatur');
    }

    public function test_platform_admin_access_is_rechecked_after_account_deactivation(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $subscriptionPage = Livewire::actingAs($admin)->test(SubscriptionManagement::class);
        $invoicePage = Livewire::actingAs($admin)->test(SubscriptionInvoices::class);
        $paymentPage = Livewire::actingAs($admin)->test(SubscriptionPayments::class);

        User::query()->whereKey($admin->id)->update(['is_active' => false]);

        $subscriptionPage->searchTable('tenant')->assertForbidden();
        $invoicePage->searchTable('invoice')->assertForbidden();
        $paymentPage->searchTable('payment')->assertForbidden();
    }

    public function test_platform_admin_can_search_and_filter_tenant_subscriptions(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $alpha = $this->makeRecords('Alpha Laundry', 'alpha@example.test');
        $this->makeRecords('Beta Laundry', 'beta@example.test', 'trialing', 'expired', 'failed');

        Livewire::actingAs($admin)
            ->test(SubscriptionManagement::class)
            ->assertSee('Alpha Laundry')
            ->assertSee('Beta Laundry')
            ->searchTable('alpha@example.test')
            ->assertSee('Alpha Laundry')
            ->assertDontSee('Beta Laundry')
            ->searchTable('')
            ->filterTable('status', 'active')
            ->assertSee('Alpha Laundry')
            ->assertDontSee('Beta Laundry');
    }

    public function test_platform_admin_subscription_invoice_and_payment_pages_preserve_fractional_amounts(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $records = $this->makeRecords('Fractional Laundry', 'fractional@example.test');

        $records['invoice']->forceFill(['total_amount' => '250000.50'])->save();
        $records['payment']->forceFill(['amount' => '250000.50'])->save();

        Livewire::actingAs($admin)
            ->test(SubscriptionInvoices::class)
            ->assertOk()
            ->assertSee('IDR 250.000,50');

        Livewire::actingAs($admin)
            ->test(SubscriptionPayments::class)
            ->assertOk()
            ->assertSee('IDR 250.000,50');
    }

    public function test_platform_admin_can_search_and_filter_subscription_invoices(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $alpha = $this->makeRecords('Alpha Laundry', 'alpha@example.test');
        $beta = $this->makeRecords('Beta Laundry', 'beta@example.test', 'trialing', 'expired', 'failed');

        Livewire::actingAs($admin)
            ->test(SubscriptionInvoices::class)
            ->assertSee($alpha['invoice']->invoice_number)
            ->assertSee($beta['invoice']->invoice_number)
            ->searchTable($alpha['invoice']->invoice_number)
            ->assertSee($alpha['invoice']->invoice_number)
            ->assertDontSee($beta['invoice']->invoice_number)
            ->searchTable('')
            ->filterTable('status', 'paid')
            ->assertSee($alpha['invoice']->invoice_number)
            ->assertDontSee($beta['invoice']->invoice_number);
    }

    public function test_platform_admin_can_search_and_filter_subscription_payments(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $alpha = $this->makeRecords('Alpha Laundry', 'alpha@example.test');
        $beta = $this->makeRecords('Beta Laundry', 'beta@example.test', 'trialing', 'expired', 'failed');

        Livewire::actingAs($admin)
            ->test(SubscriptionPayments::class)
            ->assertSee($alpha['payment']->provider_reference)
            ->assertSee($beta['payment']->provider_reference)
            ->searchTable($alpha['payment']->provider_reference)
            ->assertSee($alpha['payment']->provider_reference)
            ->assertDontSee($beta['payment']->provider_reference)
            ->searchTable('')
            ->filterTable('status', 'succeeded')
            ->assertSee($alpha['payment']->provider_reference)
            ->assertDontSee($beta['payment']->provider_reference);
    }

    /**
     * @return array{tenant: Tenant, subscription: Subscription, invoice: SubscriptionInvoice, payment: SubscriptionPayment}
     */
    private function makeRecords(
        string $tenantName,
        string $ownerEmail,
        string $subscriptionStatus = 'active',
        string $invoiceStatus = 'paid',
        string $paymentStatus = 'succeeded',
    ): array
    {
        $tenant = Tenant::factory()->create([
            'name' => $tenantName,
            'owner_email' => $ownerEmail,
        ]);

        $plan = Plan::query()->create([
            'code' => 'plan-'.Str::lower(Str::random(10)),
            'name' => 'Professional',
            'monthly_price' => '250000.00',
            'yearly_price' => '2500000.00',
            'currency' => 'IDR',
            'is_active' => true,
        ]);

        $subscription = Subscription::query()->create([
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => $subscriptionStatus,
            'current_period_start' => $subscriptionStatus === 'active' ? now()->subDay() : null,
            'current_period_end' => $subscriptionStatus === 'active' ? now()->addMonth() : null,
        ]);

        $invoice = SubscriptionInvoice::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_id' => $subscription->id,
            'plan_id' => $plan->id,
            'invoice_number' => 'SUB-'.Str::upper(Str::random(12)),
            'type' => 'renewal',
            'plan_code_snapshot' => $plan->code,
            'plan_name_snapshot' => $plan->name,
            'billing_interval' => 'monthly',
            'unit_price_snapshot' => '250000.00',
            'subtotal' => '250000.00',
            'discount_amount' => '0.00',
            'total_amount' => '250000.00',
            'currency' => 'IDR',
            'status' => $invoiceStatus,
            'period_start' => now(),
            'period_end' => now()->addMonth(),
            'due_at' => now()->addDay(),
            'paid_at' => $invoiceStatus === 'paid' ? now() : null,
        ]);

        $payment = SubscriptionPayment::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_invoice_id' => $invoice->id,
            'provider' => 'midtrans',
            'provider_reference' => 'MID-'.Str::upper(Str::random(12)),
            'payment_method' => 'qris',
            'amount' => '250000.00',
            'status' => $paymentStatus,
            'paid_at' => $paymentStatus === 'succeeded' ? now() : null,
        ]);

        return compact('tenant', 'subscription', 'invoice', 'payment');
    }
}
