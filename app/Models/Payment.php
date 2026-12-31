<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only ledger entry. A correction is recorded as a new Refund entry,
 * never by editing or deleting an existing row.
 */
class Payment extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'order_id',
        'received_by',
        'type',
        'method',
        'payment_method_id',
        'bank_account_id',
        'bank_coa_id',
        'edc_machine_id',
        'method_name_snapshot',
        'method_details_snapshot',
        'bank_details_snapshot',
        'edc_machine_snapshot',
        'amount',
        'change_amount',
        'paid_at',
        'reference',
        'notes',
        'idempotency_key',
    ];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Payment ledger entries cannot be modified.');
        });

        static::deleting(function (): never {
            throw new LogicException('Payment ledger entries cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return [
            'type' => PaymentType::class,
            'method' => PaymentMethod::class,
            'method_details_snapshot' => 'array',
            'bank_details_snapshot' => 'array',
            'edc_machine_snapshot' => 'array',
            'amount' => 'decimal:2',
            'change_amount' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(TenantPaymentMethod::class, 'payment_method_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function edcMachine(): BelongsTo
    {
        return $this->belongsTo(EdcMachine::class);
    }

    public function methodDisplayName(): string
    {
        return $this->method_name_snapshot
            ?: ($this->method?->label() ?? 'Metode tidak diketahui');
    }
}
