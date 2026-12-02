<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TenantPaymentGatewayConfiguration extends Model
{
    use BelongsToTenant, HasFactory;

    public const PROVIDER_MIDTRANS = 'midtrans';

    public const ENVIRONMENT_SANDBOX = 'sandbox';

    public const ENVIRONMENT_PRODUCTION = 'production';

    protected $fillable = [
        'tenant_id',
        'provider',
        'environment',
        'server_key',
        'client_key',
        'signature_secret_key',
        'is_active',
        'last_connection_test_at',
        'last_connection_test_status',
    ];

    protected $hidden = [
        'server_key',
        'client_key',
        'signature_secret_key',
    ];

    protected function casts(): array
    {
        return [
            'server_key' => 'encrypted',
            'client_key' => 'encrypted',
            'signature_secret_key' => 'encrypted',
            'is_active' => 'boolean',
            'last_connection_test_at' => 'datetime',
        ];
    }

    public function isConfigured(): bool
    {
        return filled($this->server_key)
            && filled($this->client_key)
            && filled($this->signature_secret_key);
    }

    public function maskedCredentialState(): array
    {
        return [
            'server_key' => filled($this->server_key),
            'client_key' => filled($this->client_key),
            'signature_secret_key' => filled($this->signature_secret_key),
        ];
    }

    public function snapBaseUrl(): string
    {
        return $this->environment === self::ENVIRONMENT_PRODUCTION
            ? 'https://app.midtrans.com'
            : 'https://app.sandbox.midtrans.com';
    }

    public function apiBaseUrl(): string
    {
        return $this->environment === self::ENVIRONMENT_PRODUCTION
            ? 'https://api.midtrans.com'
            : 'https://api.sandbox.midtrans.com';
    }
}
