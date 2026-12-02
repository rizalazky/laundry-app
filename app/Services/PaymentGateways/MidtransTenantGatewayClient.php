<?php

namespace App\Services\PaymentGateways;

use App\Models\TenantPaymentGatewayConfiguration;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class MidtransTenantGatewayClient
{
    public function testConnection(TenantPaymentGatewayConfiguration $configuration): bool
    {
        $this->assertConfigured($configuration);

        // A synthetic, non-existent order should return 404 when the server
        // key is accepted. A 401 indicates invalid credentials.
        $response = $this->request($configuration)->get(
            '/v2/GTW-'.Str::ulid().'/status',
        );

        if ($response->status() === 401) {
            return false;
        }

        if ($response->status() === 404) {
            return true;
        }

        return $response->successful();
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{token: string, redirect_url: string}
     */
    public function createSnapTransaction(
        TenantPaymentGatewayConfiguration $configuration,
        array $payload,
    ): array {
        $this->assertConfigured($configuration);

        $response = $this->request($configuration, snap: true)
            ->post('/snap/v1/transactions', $payload);

        if (! $response->successful()) {
            throw new RuntimeException('Midtrans gagal membuat sesi pembayaran (HTTP '.$response->status().').');
        }

        $data = $response->json();

        if (! is_array($data) || ! filled($data['token'] ?? null) || ! filled($data['redirect_url'] ?? null)) {
            throw new RuntimeException('Respons Snap Midtrans tidak lengkap.');
        }

        return [
            'token' => (string) $data['token'],
            'redirect_url' => (string) $data['redirect_url'],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function verifyWebhook(
        TenantPaymentGatewayConfiguration $configuration,
        array $payload,
    ): bool {
        if (! filled($configuration->signature_secret_key)) {
            return false;
        }

        foreach (['order_id', 'status_code', 'gross_amount', 'signature_key'] as $field) {
            if (! isset($payload[$field]) || ! is_scalar($payload[$field])) {
                return false;
            }
        }

        $expected = hash(
            'sha512',
            (string) $payload['order_id']
                .(string) $payload['status_code']
                .(string) $payload['gross_amount']
                .$configuration->signature_secret_key,
        );

        return hash_equals($expected, (string) $payload['signature_key']);
    }

    /**
     * @return array<string, mixed>
     */
    public function getTransactionStatus(
        TenantPaymentGatewayConfiguration $configuration,
        string $providerReference,
    ): array {
        $this->assertConfigured($configuration);

        $response = $this->request($configuration)->get(
            '/v2/'.rawurlencode($providerReference).'/status',
        );

        if ($response->notFound()) {
            // Snap can return 404 before the customer chooses a payment channel.
            // Treat this as pending; never infer settlement from the browser flow.
            return [
                'order_id' => $providerReference,
                'transaction_status' => 'pending',
                '_status_not_found' => true,
            ];
        }

        if (! $response->successful()) {
            throw new RuntimeException('Midtrans gagal memeriksa status transaksi (HTTP '.$response->status().').');
        }

        return $response->json() ?? [];
    }

    private function request(
        TenantPaymentGatewayConfiguration $configuration,
        bool $snap = false,
    ): PendingRequest {
        $baseUrl = $snap
            ? $configuration->snapBaseUrl()
            : $configuration->apiBaseUrl();

        return Http::baseUrl($baseUrl)
            ->withBasicAuth((string) $configuration->server_key, '')
            ->acceptJson()
            ->asJson()
            ->connectTimeout(3)
            ->timeout(15);
    }

    private function assertConfigured(TenantPaymentGatewayConfiguration $configuration): void
    {
        if (! $configuration->isConfigured()) {
            throw new RuntimeException('Konfigurasi Midtrans tenant belum lengkap.');
        }
    }
}
