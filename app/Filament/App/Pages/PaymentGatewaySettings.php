<?php

namespace App\Filament\App\Pages;

use App\Models\TenantPaymentGatewayConfiguration;
use App\Models\User;
use App\Services\EntitlementService;
use App\Services\PaymentGateways\MidtransTenantGatewayClient;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use UnitEnum;

class PaymentGatewaySettings extends Page
{
    protected string $view = 'filament.app.pages.payment-gateway-settings';

    protected static ?string $slug = 'pengaturan-payment-gateway';

    protected static ?string $navigationLabel = 'Payment Gateway';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan';

    protected static ?int $navigationSort = 40;

    public string $environment = TenantPaymentGatewayConfiguration::ENVIRONMENT_SANDBOX;

    public string $serverKey = '';

    public string $clientKey = '';

    public string $signatureSecretKey = '';

    public bool $isActive = false;

    /** @var array<string, bool> */
    public array $credentialState = [];

    public ?string $lastTestStatus = null;

    public static function canAccess(): bool
    {
        $user = static::actor();

        return $user !== null
            && $user->is_active
            && $user->role === 'tenant_owner'
            && $user->tenant_id !== null
            && $user->tenant !== null;
    }

    private static function actor(): ?User
    {
        $id = Auth::id();

        return $id === null ? null : User::query()->find($id);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->loadConfiguration();
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function updatedEnvironment(): void
    {
        $this->serverKey = '';
        $this->clientKey = '';
        $this->signatureSecretKey = '';
        $this->loadConfiguration();
    }

    public function save(): void
    {
        $user = static::actor();

        abort_unless($user !== null && $user->role === 'tenant_owner' && $user->is_active, 403);

        $validated = $this->validate([
            'environment' => ['required', 'in:sandbox,production'],
            'serverKey' => ['nullable', 'string', 'max:500'],
            'clientKey' => ['nullable', 'string', 'max:500'],
            'signatureSecretKey' => ['nullable', 'string', 'max:500'],
            'isActive' => ['required', 'boolean'],
        ]);

        $tenant = $user->tenant()->firstOrFail();
        app(EntitlementService::class)->assertCanWrite($tenant);

        DB::transaction(function () use ($tenant, $validated): void {
            $configuration = TenantPaymentGatewayConfiguration::query()
                ->withoutGlobalScope('tenant')
                ->firstOrNew([
                    'tenant_id' => $tenant->getKey(),
                    'provider' => TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS,
                    'environment' => $validated['environment'],
                ]);

            foreach ([
                'serverKey' => 'server_key',
                'clientKey' => 'client_key',
                'signatureSecretKey' => 'signature_secret_key',
            ] as $input => $column) {
                if (filled($validated[$input])) {
                    $configuration->{$column} = $validated[$input];
                }
            }

            if ($validated['isActive'] && ! $configuration->isConfigured()) {
                throw new RuntimeException('Lengkapi Server Key, Client Key, dan Signature Secret Key sebelum mengaktifkan gateway.');
            }

            if ($validated['isActive']) {
                TenantPaymentGatewayConfiguration::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $tenant->getKey())
                    ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
                    ->update(['is_active' => false]);
            }

            $configuration->is_active = (bool) $validated['isActive'];
            $configuration->save();
        });

        $this->serverKey = '';
        $this->clientKey = '';
        $this->signatureSecretKey = '';
        $this->loadConfiguration();

        Notification::make()
            ->title('Konfigurasi Midtrans berhasil disimpan')
            ->success()
            ->send();
    }

    public function testConnection(): void
    {
        $user = static::actor();

        abort_unless($user !== null && $user->role === 'tenant_owner' && $user->is_active, 403);

        $configuration = TenantPaymentGatewayConfiguration::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
            ->where('environment', $this->environment)
            ->first();

        if ($configuration === null || ! $configuration->isConfigured()) {
            Notification::make()->title('Credential belum lengkap')->warning()->send();

            return;
        }

        try {
            $connected = app(MidtransTenantGatewayClient::class)->testConnection($configuration);
            $configuration->forceFill([
                'last_connection_test_at' => now(),
                'last_connection_test_status' => $connected ? 'connected' : 'failed',
            ])->save();

            $this->lastTestStatus = $connected ? 'connected' : 'failed';

            Notification::make()
                ->title($connected ? 'Koneksi Midtrans berhasil' : 'Credential Midtrans ditolak')
                ->color($connected ? 'success' : 'danger')
                ->send();
        } catch (RuntimeException) {
            $configuration->forceFill([
                'last_connection_test_at' => now(),
                'last_connection_test_status' => 'failed',
            ])->save();

            $this->lastTestStatus = 'failed';
            Notification::make()->title('Koneksi Midtrans gagal')->danger()->send();
        }

        $this->loadConfiguration();
    }

    private function loadConfiguration(): void
    {
        $user = static::actor();

        if ($user === null) {
            return;
        }

        $configuration = TenantPaymentGatewayConfiguration::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
            ->where('environment', $this->environment)
            ->first();

        $this->credentialState = $configuration?->maskedCredentialState() ?? [
            'server_key' => false,
            'client_key' => false,
            'signature_secret_key' => false,
        ];
        $this->isActive = (bool) $configuration?->is_active;
        $this->lastTestStatus = $configuration?->last_connection_test_status;
    }
}
