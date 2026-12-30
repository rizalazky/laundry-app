<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

class Customer extends Model
{
    use BelongsToTenant, HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        static::saving(function (Customer $customer): void {
            if ($customer->tenant_id === null || $customer->phone === null) {
                return;
            }

            $duplicateExists = static::query()
                ->where('tenant_id', $customer->tenant_id)
                ->where('phone', $customer->phone)
                ->when($customer->exists, fn ($query) => $query->whereKeyNot($customer->getKey()))
                ->exists();

            if ($duplicateExists) {
                throw ValidationException::withMessages([
                    'phone' => 'Nomor telepon / WhatsApp sudah digunakan oleh pelanggan lain.',
                ]);
            }
        });

    }

    protected $fillable = [
        'tenant_id',
        'name',
        'phone',
        'email',
        'address',
        'deposit_balance',
        'loyalty_points',
    ];

    protected function casts(): array
    {
        return [
            'deposit_balance' => 'decimal:2',
            'loyalty_points' => 'integer',
        ];
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(CustomerMembership::class);
    }

    public function pointLogs(): HasMany
    {
        return $this->hasMany(PointLog::class);
    }

    public static function normalizePhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        $phone = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($phone, '0062')) {
            $phone = substr($phone, 2);
        } elseif (str_starts_with($phone, '0')) {
            $phone = '62'.substr($phone, 1);
        }

        return $phone === '' ? null : $phone;
    }

    /**
     * A phone number is usable for WhatsApp invoices/notices only when it
     * normalizes to an Indonesian mobile number (628...). Legacy rows may
     * still hold null or invalid values; entry points must reject those.
     */
    public static function isValidPhone(?string $phone): bool
    {
        $normalizedPhone = self::normalizePhone($phone);

        return $normalizedPhone !== null
            && preg_match('/^628\d{7,12}$/', $normalizedPhone) === 1;
    }

    public function hasValidPhone(): bool
    {
        return self::isValidPhone($this->phone);
    }

    public function setPhoneAttribute(?string $phone): void
    {
        $this->attributes['phone'] = self::normalizePhone($phone);
    }
}
