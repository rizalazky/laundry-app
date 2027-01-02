<?php

namespace App\Models;

use App\Enums\CodDepositStatus;
use App\Enums\CourierTaskStatus;
use App\Enums\CourierTaskType;
use App\Models\Concerns\BelongsToTenant;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CourierTask extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'tenant_id',
        'order_id',
        'courier_id',
        'created_by',
        'task_type',
        'address',
        'scheduled_at',
        'notes',
        'recipient_name',
        'proof_photo_path',
        'proof_thumbnail_path',
        'status',
        'cod_amount',
        'cod_balance_due',
        'cod_deposit_status',
        'cod_deposited_amount',
        'cod_deposited_at',
        'cod_deposited_by',
        'cod_payment_id',
        'started_at',
        'completed_at',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
    ];

    protected function casts(): array
    {
        return [
            'task_type' => CourierTaskType::class,
            'status' => CourierTaskStatus::class,
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cod_amount' => 'decimal:2',
            'cod_balance_due' => 'decimal:2',
            'cod_deposit_status' => CodDepositStatus::class,
            'cod_deposited_amount' => 'decimal:2',
            'cod_deposited_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'courier_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function codDepositedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cod_deposited_by');
    }

    public function codPayment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'cod_payment_id');
    }

    /**
     * Collected COD minus the balance-due snapshot: negative when the
     * customer paid short, positive when they overpaid (change due back).
     */
    public function codDifference(): ?string
    {
        if ($this->cod_amount === null || $this->cod_balance_due === null) {
            return null;
        }

        return (string) BigDecimal::of($this->cod_amount)
            ->minus($this->cod_balance_due)
            ->toScale(2);
    }

    public function codDifferenceLabel(): ?string
    {
        $difference = $this->codDifference();

        if ($difference === null) {
            return null;
        }

        $amount = BigDecimal::of($difference);

        if ($amount->isZero()) {
            return 'Sesuai';
        }

        $formatted = 'Rp'.number_format(abs((float) $difference), 2, ',', '.');

        return $amount->isLessThan(0) ? "Kurang {$formatted}" : "Lebih {$formatted}";
    }

    /**
     * Cash the courier is expected to deposit: what was collected, capped at
     * the balance due because any excess is change returned to the customer.
     */
    public function codExpectedDeposit(): ?string
    {
        if ($this->cod_amount === null || $this->cod_balance_due === null) {
            return null;
        }

        return (string) BigDecimal::min($this->cod_amount, $this->cod_balance_due)->toScale(2);
    }
}
