<?php

namespace App\Filament\Pages;

use App\Models\User;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class PaymentGatewayConfiguration extends Page
{
    protected string $view = 'filament.pages.payment-gateway-configuration';

    protected static ?string $slug = 'payment-gateway-configuration';

    protected static ?string $navigationLabel = 'Gateway Configuration';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static string|UnitEnum|null $navigationGroup = 'SaaS Platform';

    protected static ?int $navigationSort = 50;

    public static function canAccess(): bool
    {
        $userId = Auth::id();
        $user = $userId === null ? null : User::query()->find($userId);

        return $user !== null
            && $user->is_active
            && $user->role === 'super_admin'
            && $user->tenant_id === null;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        $driver = (string) config('services.payment_gateway.driver');
        $serverKeyConfigured = filled(config('services.midtrans.server_key'));
        $clientKeyConfigured = filled(config('services.midtrans.client_key'));
        $signatureKeyConfigured = filled(config('services.midtrans.signature_secret_key'));
        $snapHost = $this->host((string) config('services.midtrans.snap_base_url'));
        $apiHost = $this->host((string) config('services.midtrans.api_base_url'));
        $isSupportedDriver = $driver === 'midtrans';

        return [
            'driver' => $driver !== '' ? $driver : 'Tidak dikonfigurasi',
            'isSupportedDriver' => $isSupportedDriver,
            'serverKeyConfigured' => $serverKeyConfigured,
            'clientKeyConfigured' => $clientKeyConfigured,
            'signatureKeyConfigured' => $signatureKeyConfigured,
            'snapHost' => $snapHost,
            'apiHost' => $apiHost,
            'environment' => str_contains(strtolower(($snapHost ?? '').' '.($apiHost ?? '')), 'sandbox')
                ? 'Sandbox'
                : 'Production / Custom',
            'isReady' => $isSupportedDriver
                && $serverKeyConfigured
                && $signatureKeyConfigured
                && $snapHost !== null
                && $apiHost !== null,
            'invoiceValidityHours' => (int) config('services.subscription.invoice_validity_hours', 24),
            'paymentExpiryHours' => (int) config('services.midtrans.expiry_hours', 24),
            'connectTimeout' => (int) config('services.midtrans.connect_timeout', 3),
            'requestTimeout' => (int) config('services.midtrans.timeout', 10),
        ];
    }

    private function host(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : null;
    }
}
