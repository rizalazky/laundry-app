<?php

namespace Tests\Feature;

use App\Filament\App\Pages\PaymentGatewaySettings;
use App\Models\Tenant;
use App\Models\User;
use App\Models\TenantPaymentGatewayConfiguration;
use App\Services\PaymentGateways\MidtransTenantGatewayClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class TenantMidtransPaymentGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_qris_core_api_configuration_does_not_require_a_client_key(): void
    {
        $configuration = new TenantPaymentGatewayConfiguration([
            'server_key' => 'sandbox-server-secret',
            'signature_secret_key' => 'sandbox-signature-secret',
        ]);

        $this->assertTrue($configuration->isConfigured());
    }

    public function test_tenant_gateway_credentials_are_encrypted_at_rest_and_hidden_from_serialization(): void
    {
        $tenant = Tenant::factory()->create();
        $configuration = TenantPaymentGatewayConfiguration::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'midtrans',
            'environment' => 'sandbox',
            'server_key' => 'SB-server-secret',
            'client_key' => 'SB-client-public',
            'signature_secret_key' => 'SB-signature-secret',
        ]);

        $stored = DB::table('tenant_payment_gateway_configurations')
            ->where('id', $configuration->id)
            ->first();

        $this->assertNotSame('SB-server-secret', $stored->server_key);
        $this->assertNotSame('SB-client-public', $stored->client_key);
        $this->assertNotSame('SB-signature-secret', $stored->signature_secret_key);
        $this->assertSame('SB-server-secret', $configuration->fresh()->server_key);
        $this->assertArrayNotHasKey('server_key', $configuration->toArray());
        $this->assertArrayNotHasKey('client_key', $configuration->toArray());
        $this->assertArrayNotHasKey('signature_secret_key', $configuration->toArray());
    }

    public function test_each_tenant_can_store_independent_sandbox_and_production_credentials(): void
    {
        $firstTenant = Tenant::factory()->create();
        $secondTenant = Tenant::factory()->create();

        foreach ([
            [$firstTenant, 'sandbox', 'first-sandbox'],
            [$firstTenant, 'production', 'first-production'],
            [$secondTenant, 'sandbox', 'second-sandbox'],
        ] as [$tenant, $environment, $key]) {
            TenantPaymentGatewayConfiguration::query()->create([
                'tenant_id' => $tenant->id,
                'provider' => 'midtrans',
                'environment' => $environment,
                'server_key' => $key,
                'client_key' => $key.'-client',
                'signature_secret_key' => $key.'-signature',
            ]);
        }

        $this->assertSame(3, TenantPaymentGatewayConfiguration::query()->count());
        $this->assertSame(
            'first-production',
            TenantPaymentGatewayConfiguration::query()
                ->where('tenant_id', $firstTenant->id)
                ->where('environment', 'production')
                ->value('server_key'),
        );
        $this->assertSame(
            'second-sandbox',
            TenantPaymentGatewayConfiguration::query()
                ->where('tenant_id', $secondTenant->id)
                ->where('environment', 'sandbox')
                ->value('server_key'),
        );
    }

    public function test_it_creates_snap_session_using_the_selected_tenant_server_key(): void
    {
        $configuration = $this->configuration('sandbox');

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-token-tenant-a',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token-tenant-a',
            ], 201),
        ]);

        $result = app(MidtransTenantGatewayClient::class)->createSnapTransaction($configuration, [
            'transaction_details' => [
                'order_id' => 'LND-1-01JXYZ',
                'gross_amount' => 125000,
            ],
        ]);

        $this->assertSame('snap-token-tenant-a', $result['token']);
        $this->assertSame(
            'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-token-tenant-a',
            $result['redirect_url'],
        );

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://app.sandbox.midtrans.com/snap/v1/transactions'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('sandbox-server-secret:'))
            && $request['transaction_details']['order_id'] === 'LND-1-01JXYZ'
            && $request['transaction_details']['gross_amount'] === 125000);
    }

    public function test_it_creates_a_qris_core_api_charge_and_returns_the_qr_code_url(): void
    {
        $configuration = $this->configuration('sandbox');
        $notificationUrl = route('webhooks.midtrans');
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201', 'transaction_id' => 'qris-transaction-123',
                'order_id' => 'LND-1-01JXYZ', 'gross_amount' => '125000.00', 'currency' => 'IDR',
                'payment_type' => 'qris', 'transaction_status' => 'pending',
                'actions' => [['name' => 'generate-qr-code', 'method' => 'GET', 'url' => 'https://api.sandbox.midtrans.com/v2/qris/qris-transaction-123/qr-code']],
                'qr_string' => '000201010212TESTQRIS', 'acquirer' => 'gopay',
            ], 201),
        ]);
        $result = app(MidtransTenantGatewayClient::class)->createQrisTransaction($configuration, [
            'payment_type' => 'qris', 'qris' => ['acquirer' => 'gopay'], 'transaction_details' => ['order_id' => 'LND-1-01JXYZ', 'gross_amount' => 125000],
        ]);
        $this->assertSame('qris-transaction-123', $result['transaction_id']);
        $this->assertSame('https://api.sandbox.midtrans.com/v2/qris/qris-transaction-123/qr-code', $result['qr_code_url']);
        $this->assertSame('000201010212TESTQRIS', $result['qr_string']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.sandbox.midtrans.com/v2/charge'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('sandbox-server-secret:'))
            && $request->hasHeader('X-Override-Notification', $notificationUrl)
            && $request['payment_type'] === 'qris'
            && $request['qris']['acquirer'] === 'gopay'
            && $request['transaction_details']['gross_amount'] === 125000);
    }

    public function test_it_builds_a_trusted_qris_endpoint_when_charge_response_omits_actions(): void
    {
        $configuration = $this->configuration('sandbox');

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '201',
                'transaction_id' => 'qris-without-actions',
                'order_id' => 'LND-1-01JXYZ',
                'gross_amount' => '125000.00',
                'currency' => 'IDR',
                'payment_type' => 'qris',
                'transaction_status' => 'pending',
            ], 201),
        ]);

        $result = app(MidtransTenantGatewayClient::class)->createQrisTransaction($configuration, [
            'payment_type' => 'qris',
            'qris' => ['acquirer' => 'gopay'],
            'transaction_details' => [
                'order_id' => 'LND-1-01JXYZ',
                'gross_amount' => 125000,
            ],
        ]);

        $this->assertSame(
            'https://api.sandbox.midtrans.com/v2/qris/qris-without-actions/qr-code',
            $result['qr_code_url'],
        );
    }

    public function test_it_fetches_qris_images_server_side_with_the_tenant_server_key(): void
    {
        $configuration = $this->configuration('sandbox');

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/qris/qris-image-123/qr-code' => Http::response(
                'fake-png-binary',
                200,
                ['Content-Type' => 'image/png'],
            ),
        ]);

        $result = app(MidtransTenantGatewayClient::class)->getQrisCodeImage(
            $configuration,
            'qris-image-123',
        );

        $this->assertSame('fake-png-binary', $result['body']);
        $this->assertSame('image/png', $result['content_type']);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.sandbox.midtrans.com/v2/qris/qris-image-123/qr-code'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('sandbox-server-secret:'))
            && $request->hasHeader('Accept', 'image/png'));
    }

    public function test_connection_check_accepts_midtrans_payment_not_found_response_as_valid_credentials(): void
    {
        $configuration = $this->configuration('sandbox');

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/GTW-*/status' => Http::response([
                'status_code' => '404',
                'status_message' => 'Payment not found',
            ], 404),
        ]);

        $this->assertTrue(app(MidtransTenantGatewayClient::class)->testConnection($configuration));
    }

    public function test_webhook_signature_uses_tenant_signature_secret_key(): void
    {
        $configuration = $this->configuration('sandbox');
        $payload = [
            'order_id' => 'LND-1-01JXYZ',
            'status_code' => '200',
            'gross_amount' => '125000.00',
        ];
        $payload['signature_key'] = hash(
            'sha512',
            $payload['order_id'].$payload['status_code'].$payload['gross_amount'].'sandbox-signature-secret',
        );

        $client = app(MidtransTenantGatewayClient::class);

        $this->assertTrue($client->verifyWebhook($configuration, $payload));
        $this->assertFalse($client->verifyWebhook($configuration, [...$payload, 'gross_amount' => '1.00']));
    }

    public function test_owner_can_test_unsaved_credentials_and_must_retest_after_changing_them_before_saving(): void
    {
        $tenant = Tenant::factory()->create();
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/GTW-*/status' => Http::response([
                'status_code' => '404',
                'status_message' => 'Payment not found',
            ], 404),
        ]);

        $component = Livewire::actingAs($owner)
            ->test(PaymentGatewaySettings::class)
            ->set('data.server_key', 'sandbox-server-secret')
            ->set('data.client_key', 'sandbox-client-public')
            ->set('data.signature_secret_key', 'sandbox-signature-secret')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('tenant_payment_gateway_configurations', 0);

        $component
            ->call('testConnection')
            ->assertHasNoErrors()
            ->assertSet('lastTestStatus', 'connected');

        // Testing the draft credentials must not persist them.
        $this->assertDatabaseCount('tenant_payment_gateway_configurations', 0);

        // Changing a credential invalidates the successful test.
        $component
            ->set('data.server_key', 'another-server-secret')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseCount('tenant_payment_gateway_configurations', 0);

        $component
            ->call('testConnection')
            ->assertHasNoErrors()
            ->assertSet('lastTestStatus', 'connected')
            ->call('save')
            ->assertHasNoErrors();

        $configuration = TenantPaymentGatewayConfiguration::query()
            ->where('tenant_id', $tenant->getKey())
            ->where('environment', 'sandbox')
            ->firstOrFail();

        $this->assertSame('another-server-secret', $configuration->server_key);
        $this->assertSame('sandbox-client-public', $configuration->client_key);
        $this->assertSame('sandbox-signature-secret', $configuration->signature_secret_key);
        $this->assertSame('connected', $configuration->last_connection_test_status);
    }

    private function configuration(string $environment): TenantPaymentGatewayConfiguration
    {
        $tenant = Tenant::factory()->create();

        return TenantPaymentGatewayConfiguration::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => 'midtrans',
            'environment' => $environment,
            'server_key' => 'sandbox-server-secret',
            'client_key' => 'sandbox-client-public',
            'signature_secret_key' => 'sandbox-signature-secret',
            'is_active' => true,
        ]);
    }
}
