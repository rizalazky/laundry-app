<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Models\Concerns\BelongsToTenant;
use Brick\Math\BigDecimal;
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

    /**
     * Piutang: remaining balance of this customer's non-cancelled orders,
     * using the same per-order definition as Order::balanceDue() floored
     * at zero, so paid, cancelled, and overpaid orders never contribute
     * (and an overpayment never offsets another order's balance).
     */
    public function outstandingBalance(): string
    {
        if ($this->tenant_id === null) {
            return '0.00';
        }

        $balance = $this->orders()
            ->withoutGlobalScopes()
            ->where('orders.tenant_id', $this->tenant_id)
            ->where('orders.status', '!=', OrderStatus::Cancelled->value)
            ->whereColumn('orders.total', '>', 'orders.paid_amount')
            ->selectRaw('COALESCE(SUM(orders.total - orders.paid_amount), 0) as balance')
            ->value('balance');

        return (string) BigDecimal::of((string) $balance)->toScale(2);
    }

    /**
     * Total belanja: sum of this customer's non-cancelled order totals.
     */
    public function totalSpent(): string
    {
        if ($this->tenant_id === null) {
            return '0.00';
        }

        $total = $this->orders()
            ->withoutGlobalScopes()
            ->where('orders.tenant_id', $this->tenant_id)
            ->where('orders.status', '!=', OrderStatus::Cancelled->value)
            ->sum('orders.total');

        return (string) BigDecimal::of((string) $total)->toScale(2);
    }

    /**
     * The membership currently in effect, matching the window order
     * creation uses for member benefits (started, not yet expired).
     */
    public function activeMembership(): ?CustomerMembership
    {
        if ($this->tenant_id === null) {
            return null;
        }

        return $this->memberships()
            ->withoutGlobalScopes()
            ->where('customer_memberships.tenant_id', $this->tenant_id)
            ->where('status', CustomerMembership::STATUS_ACTIVE)
            ->where('started_at', '<=', now())
            ->where('expired_at', '>', now())
            ->with(['memberTier' => fn ($query) => $query->withoutGlobalScopes()->where('member_tiers.tenant_id', $this->tenant_id)])
            ->orderByDesc('started_at')
            ->first();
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
