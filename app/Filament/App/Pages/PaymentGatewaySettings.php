<?php

namespace App\\Filament\\App\\Pages;

use App\\Models\\TenantPaymentGatewayConfiguration;
use App\\Models\\User;
use App\\Services\\EntitlementService;
use App\\Services\\PaymentGateways\\MidtransTenantGatewayClient;
use Filament\\Forms\\Components\\Select;
use Filament\\Forms\\Components\\TextInput;
use Filament\\Forms\\Components\\Toggle;
use Filament\\Notifications\\Notification;
use Filament\\Pages\\Page;
use Filament\\Schemas\\Components\\Grid;
use Filament\\Schemas\\Components\\Section;
use Filament\\Schemas\\Components\\Utilities\\Set;
use Filament\\Schemas\\Concerns\\InteractsWithSchemas;
use Filament\\Schemas\\Concerns\\RestrictsFileUploadsToSchemaComponents;
use Filament\\Schemas\\Contracts\\HasSchemas;
use Filament\\Schemas\\Schema;
use Illuminate\\Http\\Client\\ConnectionException;
use Illuminate\\Support\\Facades\\Auth;
use Illuminate\\Support\\Facades\\DB;
use RuntimeException;
use Throwable;
use UnitEnum;

class PaymentGatewaySettings extends Page implements HasSchemas
{
    use InteractsWithSchemas;
    use RestrictsFileUploadsToSchemaComponents;

    protected string $view = 'filament.app.pages.payment-gateway-settings';

    protected static ?string $slug = 'pengaturan-payment-gateway';

    protected static ?string $navigationLabel = 'Payment Gateway';

    protected static string|\\BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan';

    protected static ?int $navigationSort = 40;

    public ?array $data = [];

    /** @var array<string, bool> */
    public array $credentialState = [];

    public ?string $lastTestStatus = null;

    public ?string $testedConfigurationFingerprint = null;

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

        $this->fillFormForEnvironment(TenantPaymentGatewayConfiguration::ENVIRONMENT_SANDBOX);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Konfigurasi Midtrans')
                    ->description('Credential Sandbox dan Production disimpan terpisah. Kosongkan input credential jika ingin tetap menggunakan nilai yang sudah tersimpan.')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Select::make('environment')
                                    ->label('Environment')
                                    ->options([
                                        TenantPaymentGatewayConfiguration::ENVIRONMENT_SANDBOX => 'Sandbox (pengujian)',
                                        TenantPaymentGatewayConfiguration::ENVIRONMENT_PRODUCTION => 'Production (transaksi nyata)',
                                    ])
                                    ->native(false)
                                    ->required()
                                    ->live()
                                    ->afterStateUpdated(function (Set $set, ?string $state): void {
                                        $this->invalidateConnectionTest();
                                        $this->loadCredentialState($state);
                                        $set('server_key', '');
                                        $set('client_key', '');
                                        $set('signature_secret_key', '');
                                        $set('is_active', (bool) $this->configurationForEnvironment($state)?->is_active);
                                    }),
                                Toggle::make('is_active')
                                    ->label('Aktifkan environment ini untuk pembayaran')
                                    ->default(false),
                            ]),
                        Grid::make(2)
                            ->schema([
                                TextInput::make('server_key')
                                    ->label('Server Key')
                                    ->password()
                                    ->revealable()
                                    ->autocomplete('new-password')
                                    ->maxLength(500)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn () => $this->invalidateConnectionTest())
                                    ->placeholder(fn (): string => ($this->credentialState['server_key'] ?? false)
                                        ? 'Tersimpan — isi hanya untuk mengganti'
                                        : 'Masukkan Server Key')
                                    ->helperText('Dipakai server untuk membuat sesi Snap dan memeriksa status transaksi.'),
                                TextInput::make('client_key')
                                    ->label('Client Key')
                                    ->password()
                                    ->revealable()
                                    ->autocomplete('new-password')
                                    ->maxLength(500)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn () => $this->invalidateConnectionTest())
                                    ->placeholder(fn (): string => ($this->credentialState['client_key'] ?? false)
                                        ? 'Tersimpan — isi hanya untuk mengganti'
                                        : 'Masukkan Client Key')
                                    ->helperText('Dipakai frontend saat memuat Snap.js.'),
                                TextInput::make('signature_secret_key')
                                    ->label('Signature Secret Key')
                                    ->password()
                                    ->revealable()
                                    ->autocomplete('new-password')
                                    ->maxLength(500)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn () => $this->invalidateConnectionTest())
                                    ->placeholder(fn (): string => ($this->credentialState['signature_secret_key'] ?? false)
                                        ? 'Tersimpan — isi hanya untuk mengganti'
                                        : 'Masukkan Signature Secret Key')
                                    ->helperText('Digunakan untuk memverifikasi signature webhook Midtrans.')
                                    ->columnSpanFull(),
                            ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $user = static::actor();

        abort_unless($user !== null && $user->role === 'tenant_owner' && $user->is_active, 403);

        $validated = $this->form->getState();
        $configuration = $this->configurationForTesting($validated);

        if (! $configuration->isConfigured()) {
            Notification::make()
                ->title('Credential belum lengkap')
                ->body('Lengkapi Server Key, Client Key, dan Signature Secret Key sebelum menyimpan.')
                ->warning()
                ->send();

            return;
        }

        if (! $this->hasSuccessfulConnectionTest($validated, $configuration)) {
            Notification::make()
                ->title('Tes koneksi diperlukan')
                ->body('Jalankan tes koneksi dan pastikan berhasil sebelum menyimpan konfigurasi.')
                ->warning()
                ->send();

            return;
        }

        $tenant = $user->tenant()->firstOrFail();
        app(EntitlementService::class)->assertCanWrite($tenant);

        DB::transaction(function () use ($tenant, $validated, $configuration): void {
            $storedConfiguration = TenantPaymentGatewayConfiguration::query()
                ->withoutGlobalScope('tenant')
                ->firstOrNew([
                    'tenant_id' => $tenant->getKey(),
                    'provider' => TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS,
                    'environment' => $validated['environment'],
                ]);

            $storedConfiguration->server_key = $configuration->server_key;
            $storedConfiguration->client_key = $configuration->client_key;
            $storedConfiguration->signature_secret_key = $configuration->signature_secret_key;

            if ($validated['is_active'] && ! $configuration->isConfigured()) {
                throw new RuntimeException('Lengkapi credential Midtrans sebelum mengaktifkan gateway.');
            }

            if ($validated['is_active']) {
                TenantPaymentGatewayConfiguration::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $tenant->getKey())
                    ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
                    ->update(['is_active' => false]);
            }

            $storedConfiguration->is_active = (bool) $validated['is_active'];
            $storedConfiguration->last_connection_test_at = now();
            $storedConfiguration->last_connection_test_status = 'connected';
            $storedConfiguration->save();
        });

        $this->loadCredentialState($validated['environment']);
        $this->form->fill([
            'environment' => $validated['environment'],
            'server_key' => '',
            'client_key' => '',
            'signature_secret_key' => '',
            'is_active' => (bool) $validated['is_active'],
        ]);

        Notification::make()
            ->title('Konfigurasi Midtrans berhasil disimpan')
            ->success()
            ->send();
    }

    public function testConnection(): void
    {
        $user = static::actor();

        abort_unless($user !== null && $user->role === 'tenant_owner' && $user->is_active, 403);

        $validated = $this->form->getState();
        $configuration = $this->configurationForTesting($validated);

        if (! $configuration->isConfigured()) {
            $this->invalidateConnectionTest();

            Notification::make()
                ->title('Credential belum lengkap')
                ->body('Isi ketiga credential Midtrans. Credential yang sudah tersimpan dapat tetap digunakan dengan membiarkan inputnya kosong.')
                ->warning()
                ->send();

            return;
        }

        try {
            $connected = app(MidtransTenantGatewayClient::class)->testConnection($configuration);
        } catch (ConnectionException|RuntimeException|Throwable) {
            $connected = false;
        }

        if (! $connected) {
            $this->invalidateConnectionTest();
            $this->lastTestStatus = 'failed';

            Notification::make()
                ->title('Koneksi Midtrans gagal')
                ->body('Periksa Server Key dan pastikan environment yang dipilih sesuai dengan credential.')
                ->danger()
                ->send();

            return;
        }

        $this->testedConfigurationFingerprint = $this->configurationFingerprint($validated, $configuration);
        $this->lastTestStatus = 'connected';

        Notification::make()
            ->title('Koneksi Midtrans berhasil')
            ->body('Credential terverifikasi. Konfigurasi sekarang siap disimpan.')
            ->success()
            ->send();
    }

    public function hasCurrentConnectionTest(): bool
    {
        if ($this->lastTestStatus !== 'connected' || ! filled($this->testedConfigurationFingerprint)) {
            return false;
        }

        $data = $this->data ?? [];
        $configuration = $this->configurationForTesting($data);

        return $configuration->isConfigured()
            && hash_equals(
                $this->configurationFingerprint($data, $configuration),
                $this->testedConfigurationFingerprint,
            );
    }

    private function fillFormForEnvironment(string $environment): void
    {
        $configuration = $this->configurationForEnvironment($environment);

        $this->loadCredentialState($environment);
        $this->form->fill([
            'environment' => $environment,
            'server_key' => '',
            'client_key' => '',
            'signature_secret_key' => '',
            'is_active' => (bool) $configuration?->is_active,
        ]);
    }

    private function loadCredentialState(?string $environment): void
    {
        $configuration = $this->configurationForEnvironment($environment);

        $this->credentialState = $configuration?->maskedCredentialState() ?? [
            'server_key' => false,
            'client_key' => false,
            'signature_secret_key' => false,
        ];
    }

    private function configurationForEnvironment(?string $environment): ?TenantPaymentGatewayConfiguration
    {
        $user = static::actor();

        if ($user === null || ! in_array($environment, [
            TenantPaymentGatewayConfiguration::ENVIRONMENT_SANDBOX,
            TenantPaymentGatewayConfiguration::ENVIRONMENT_PRODUCTION,
        ], true)) {
            return null;
        }

        return TenantPaymentGatewayConfiguration::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
            ->where('environment', $environment)
            ->first();
    }

    /**
     * Build an in-memory configuration so unsaved credentials can be tested
     * without writing secrets or test state to the database.
     *
     * @param array<string, mixed> $data
     */
    private function configurationForTesting(array $data): TenantPaymentGatewayConfiguration
    {
        $stored = $this->configurationForEnvironment($data['environment'] ?? null);

        return new TenantPaymentGatewayConfiguration([
            'tenant_id' => static::actor()?->tenant_id,
            'provider' => TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS,
            'environment' => $data['environment'] ?? TenantPaymentGatewayConfiguration::ENVIRONMENT_SANDBOX,
            'server_key' => filled($data['server_key'] ?? null) ? $data['server_key'] : $stored?->server_key,
            'client_key' => filled($data['client_key'] ?? null) ? $data['client_key'] : $stored?->client_key,
            'signature_secret_key' => filled($data['signature_secret_key'] ?? null)
                ? $data['signature_secret_key']
                : $stored?->signature_secret_key,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function hasSuccessfulConnectionTest(
        array $data,
        TenantPaymentGatewayConfiguration $configuration,
    ): bool {
        return $this->lastTestStatus === 'connected'
            && filled($this->testedConfigurationFingerprint)
            && hash_equals(
                $this->configurationFingerprint($data, $configuration),
                $this->testedConfigurationFingerprint,
            );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function configurationFingerprint(
        array $data,
        TenantPaymentGatewayConfiguration $configuration,
    ): string {
        return hash_hmac('sha256', json_encode([
            'tenant_id' => $configuration->tenant_id,
            'environment' => $configuration->environment,
            'server_key' => $configuration->server_key,
            'client_key' => $configuration->client_key,
            'signature_secret_key' => $configuration->signature_secret_key,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function invalidateConnectionTest(): void
    {
        $this->testedConfigurationFingerprint = null;
        $this->lastTestStatus = null;
    }
}
