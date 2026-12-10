<?php

namespace App\Filament\Pages;

use App\Models\User;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class PaymentGatewayConfiguration extends Page implements HasSchemas
{
    use InteractsWithSchemas;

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

    public function configurationInfolist(Schema $schema): Schema
    {
        abort_unless(static::canAccess(), 403);

        $driver = (string) config('services.payment_gateway.driver');
        $serverKeyConfigured = filled(config('services.midtrans.server_key'));
        $clientKeyConfigured = filled(config('services.midtrans.client_key'));
        $signatureKeyConfigured = filled(config('services.midtrans.signature_secret_key'));
        $snapHost = $this->host((string) config('services.midtrans.snap_base_url'));
        $apiHost = $this->host((string) config('services.midtrans.api_base_url'));
        $isSupportedDriver = $driver === 'midtrans';
        $isReady = $isSupportedDriver
            && $serverKeyConfigured
            && $signatureKeyConfigured
            && $snapHost !== null
            && $apiHost !== null;

        return $schema
            ->constantState([
                'driver' => $driver !== '' ? strtoupper($driver) : 'Tidak dikonfigurasi',
                'isSupportedDriver' => $isSupportedDriver,
                'isReady' => $isReady,
                'environment' => str_contains(strtolower(($snapHost ?? '').' '.($apiHost ?? '')), 'sandbox')
                    ? 'Sandbox'
                    : 'Production / Custom',
                'serverKeyConfigured' => $serverKeyConfigured,
                'clientKeyConfigured' => $clientKeyConfigured,
                'signatureKeyConfigured' => $signatureKeyConfigured,
                'snapHost' => $snapHost ?? 'Tidak tersedia',
                'apiHost' => $apiHost ?? 'Tidak tersedia',
                'invoiceValidityHours' => (int) config('services.subscription.invoice_validity_hours', 24),
                'paymentExpiryHours' => (int) config('services.midtrans.expiry_hours', 24),
                'connectTimeout' => (int) config('services.midtrans.connect_timeout', 3),
                'requestTimeout' => (int) config('services.midtrans.timeout', 10),
            ])
            ->components([
                Section::make('Status Payment Gateway')
                    ->description('Informasi konfigurasi runtime untuk pembayaran subscription platform.')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('driver')->label('Provider aktif'),
                        TextEntry::make('environment')->label('Environment endpoint'),
                        TextEntry::make('isReady')
                            ->label('Status')
                            ->badge()
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Siap digunakan' : 'Belum siap')
                            ->color(fn (bool $state): string => $state ? 'success' : 'danger'),
                        TextEntry::make('isSupportedDriver')
                            ->label('Driver didukung')
                            ->badge()
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Ya' : 'Tidak')
                            ->color(fn (bool $state): string => $state ? 'success' : 'danger'),
                    ]),

                Section::make('Credential readiness')
                    ->description('Hanya status keberadaan credential yang ditampilkan. Nilai secret tidak pernah ditampilkan.')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('serverKeyConfigured')
                            ->label('Server key')
                            ->badge()
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Terkonfigurasi' : 'Belum diatur')
                            ->color(fn (bool $state): string => $state ? 'success' : 'warning'),

                        TextEntry::make('signatureKeyConfigured')
                            ->label('Signature secret key (webhook)')
                            ->badge()
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Terkonfigurasi' : 'Belum diatur')
                            ->color(fn (bool $state): string => $state ? 'success' : 'warning'),

                        TextEntry::make('clientKeyConfigured')
                            ->label('Client key')
                            ->badge()
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Terkonfigurasi' : 'Belum diatur')
                            ->color(fn (bool $state): string => $state ? 'success' : 'warning'),
                    ]),

                Section::make('Endpoint & masa berlaku')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('snapHost')->label('Snap endpoint'),
                        TextEntry::make('apiHost')->label('Core API endpoint'),
                        TextEntry::make('invoiceValidityHours')->label('Masa berlaku invoice')->suffix(' jam'),
                        TextEntry::make('paymentExpiryHours')->label('Expiry payment gateway')->suffix(' jam'),
                        TextEntry::make('connectTimeout')->label('Connection timeout')->suffix(' detik'),
                        TextEntry::make('requestTimeout')->label('Request timeout')->suffix(' detik'),
                    ]),

                Section::make('Pengelolaan credential')
                    ->icon('heroicon-o-shield-check')
                    ->description('Credential gateway dikelola melalui environment server, bukan dari database atau panel admin. Perubahan memerlukan pembaruan environment dan refresh konfigurasi aplikasi. Jangan menempelkan secret key ke tiket, chat, atau catatan.')
                    ->schema([
                        TextEntry::make('environmentVariables')
                            ->label('Environment variables')
                            ->state('PAYMENT_GATEWAY_DRIVER · MIDTRANS_SERVER_KEY · MIDTRANS_SIGNATURE_SECRET_KEY · MIDTRANS_CLIENT_KEY')
                            ->fontFamily(FontFamily::Mono)
                            ->copyable(),
                    ]),
            ]);
    }

    private function host(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : null;
    }
}
