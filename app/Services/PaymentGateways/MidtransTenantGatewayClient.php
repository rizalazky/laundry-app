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
     * @return array{transaction_id: string, order_id: string, gross_amount: string, currency: string, transaction_status: string, payment_type: string, qr_code_url: string, qr_string: ?string, acquirer: ?string}
     */
    public function createQrisTransaction(TenantPaymentGatewayConfiguration $configuration, array $payload): array
    {
        $this->assertConfigured($configuration);
        $response = $this->request($configuration)
            ->withHeaders(['X-Override-Notification' => route('webhooks.midtrans')])
            ->post('/v2/charge', $payload);
        if (! $response->successful()) {
            throw new RuntimeException('Midtrans gagal membuat transaksi QRIS (HTTP '.$response->status().').');
        }
        $data = $response->json();
        if (! is_array($data)) {
            throw new RuntimeException('Respons transaksi QRIS Midtrans tidak valid.');
        }
        $qrCodeUrl = null;
        foreach (['generate-qr-code-v2', 'generate-qr-code'] as $actionName) {
            foreach (($data['actions'] ?? []) as $action) {
                if (! is_array($action)) {
                    continue;
                }
                if (($action['name'] ?? null) === $actionName && filled($action['url'] ?? null)) {
                    $qrCodeUrl = (string) $action['url'];
                    break 2;
                }
            }
        }
        $expectedHost = parse_url($configuration->apiBaseUrl(), PHP_URL_HOST);
        $qrCodeHost = is_string($qrCodeUrl) ? parse_url($qrCodeUrl, PHP_URL_HOST) : null;
        if (blank($data['transaction_id'] ?? null) || blank($data['order_id'] ?? null)
            || blank($data['gross_amount'] ?? null) || blank($data['transaction_status'] ?? null)
            || blank($qrCodeUrl) || parse_url($qrCodeUrl, PHP_URL_SCHEME) !== 'https'
            || $qrCodeHost !== $expectedHost) {
            throw new RuntimeException('Respons transaksi QRIS Midtrans tidak memuat identitas transaksi dan QR Code yang valid.');
        }
        return [
            'transaction_id' => (string) $data['transaction_id'],
            'order_id' => (string) $data['order_id'],
            'gross_amount' => (string) $data['gross_amount'],
            'currency' => strtoupper((string) ($data['currency'] ?? 'IDR')),
            'transaction_status' => strtolower((string) $data['transaction_status']),
            'payment_type' => (string) ($data['payment_type'] ?? 'qris'),
            'qr_code_url' => $qrCodeUrl,
            'qr_string' => filled($data['qr_string'] ?? null) ? (string) $data['qr_string'] : null,
            'acquirer' => filled($data['acquirer'] ?? null) ? (string) $data['acquirer'] : null,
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
            // A newly created Core API transaction may not be immediately visible to status lookup.
            // Treat 404 as pending; never infer settlement from the browser flow.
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
