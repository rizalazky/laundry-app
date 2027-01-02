<?php

namespace App\Models;

use App\Enums\CourierTaskStatus;
use App\Enums\CourierTaskType;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Concerns\BelongsToTenant;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Order extends Model
{
    use BelongsToTenant, HasFactory;

    protected $hidden = [
        'tracking_token',
        'tracking_token_hash',
    ];

    protected static function booted(): void
    {
        static::creating(function (Order $order): void {
            if (filled($order->tracking_token)) {
                return;
            }

            $token = Str::random(64);
            $order->tracking_token = $token;
            $order->tracking_token_hash = hash('sha256', $token);
        });
    }

    /**
     * Status and payment aggregates are intentionally not mass assignable:
     * they are changed only through the order actions.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'branch_id',
        'package_grouping_mode_snapshot',
        'workshop_id',
        'customer_id',
        'created_by',
        'invoice_no',
        'order_source',
        'order_date',
        'due_at',
        'subtotal',
        'discount',
        'manual_discount',
        'customer_membership_id',
        'member_tier_id',
        'member_tier_name_snapshot',
        'membership_discount_percent_snapshot',
        'membership_discount',
        'promo_id',
        'voucher_id',
        'promo_name_snapshot',
        'voucher_code_snapshot',
        'promo_discount',
        'point_reward_id',
        'point_reward_name_snapshot',
        'points_redeemed',
        'point_discount',
        'total',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'order_source' => OrderSource::class,
            'payment_status' => PaymentStatus::class,
            'order_date' => 'datetime',
            'due_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'tracking_token' => 'encrypted',
            'tracking_expires_at' => 'datetime',
            'tracking_revoked_at' => 'datetime',
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'manual_discount' => 'decimal:2',
            'membership_discount_percent_snapshot' => 'decimal:2',
            'membership_discount' => 'decimal:2',
            'promo_discount' => 'decimal:2',
            'points_redeemed' => 'integer',
            'point_discount' => 'decimal:2',
            'total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function workshop(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'workshop_id');
    }

    public function customer(): BelongsTo
    {
        // History must stay readable after a customer is soft-deleted
        // (UAT-073); new-order/POS lookups query Customer directly and
        // therefore still exclude deleted customers.
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function promo(): BelongsTo
    {
        return $this->belongsTo(Promo::class);
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * The approved cancellation request behind this order's cancellation,
     * when it was cancelled through the request flow instead of directly.
     */
    public function approvedCancellationRequest(): ?OrderCancellationRequest
    {
        return $this->cancellationRequests()
            ->with(['requester', 'reviewer'])
            ->where('status', OrderCancellationRequest::STATUS_APPROVED)
            ->latest('id')
            ->first();
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function packages(): HasMany
    {
        return $this->hasMany(OrderPackage::class)->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function transferPaymentSubmissions(): HasMany
    {
        return $this->hasMany(TransferPaymentSubmission::class);
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(OrderAdjustment::class);
    }

    public function cancellationRequests(): HasMany
    {
        return $this->hasMany(OrderCancellationRequest::class);
    }

    public function statusLogs(): HasMany
    {
        return $this->hasMany(OrderStatusLog::class);
    }

    public function productionLogs(): HasMany
    {
        return $this->hasMany(ProductionLog::class);
    }

    public function commissionLogs(): HasMany
    {
        return $this->hasMany(CommissionLog::class);
    }

    public function courierTasks(): HasMany
    {
        return $this->hasMany(CourierTask::class);
    }

    /**
     * Latest completed delivery task, when the parcel is with the customer
     * but the cashier has not closed the order via handover yet. Derived
     * state only: the order itself stays Ready until handover.
     */
    public function completedDeliveryTask(): ?CourierTask
    {
        if ($this->status !== OrderStatus::Ready) {
            return null;
        }

        if ($this->relationLoaded('courierTasks')) {
            return $this->courierTasks
                ->filter(fn (CourierTask $task): bool => $task->task_type === CourierTaskType::Delivery
                    && $task->status === CourierTaskStatus::Completed)
                ->sortByDesc('completed_at')
                ->first();
        }

        return $this->courierTasks()
            ->where('task_type', CourierTaskType::Delivery->value)
            ->where('status', CourierTaskStatus::Completed->value)
            ->latest('completed_at')
            ->first();
    }

    public function isDeliveredAwaitingConfirmation(): bool
    {
        return $this->completedDeliveryTask() !== null;
    }

    public function revokeTracking(): void
    {
        $this->forceFill(['tracking_revoked_at' => now()])->save();
    }

    public function balanceDue(): string
    {
        return (string) BigDecimal::of($this->total)
            ->minus($this->paid_amount)
            ->toScale(2);
    }

    /**
     * Total refunds already paid out against this order. Refunds are sales
     * returns (contra revenue), so they never reduce the paid amount or
     * reopen a balance due; they only cap further refunds and decide whether
     * any customer money is still held.
     */
    public function refundedAmount(): string
    {
        $refunded = $this->payments()
            ->where('type', PaymentType::Refund->value)
            ->sum('amount');

        // SQLite returns SUM() as float and BigDecimal::of() drops the fraction of floats.
        return (string) BigDecimal::of(number_format((float) $refunded, 2, '.', ''))->toScale(2);
    }

    /**
     * Customer money still held for this order: gross payments minus refunds
     * already paid out. Zero means the order can be cancelled safely.
     */
    public function netPaidAmount(): string
    {
        return (string) BigDecimal::of($this->paid_amount)
            ->minus($this->refundedAmount())
            ->toScale(2);
    }

    /**
     * Rebuild the cached paid amount and payment status from the payment
     * ledger. The ledger stays the source of truth; call inside a transaction
     * that holds a lock on the order row. Refund entries are excluded: a
     * refund is a sales return and must not move the payment status backward.
     */
    public function recalculatePayment(): void
    {
        $grossPaid = $this->payments()
            ->where('type', '!=', PaymentType::Refund->value)
            ->sum('amount');

        // SQLite returns SUM() as float and BigDecimal::of() drops the fraction of floats.
        $grossPaid = BigDecimal::of(number_format((float) $grossPaid, 2, '.', ''));

        $this->forceFill([
            'paid_amount' => (string) $grossPaid,
            'payment_status' => PaymentStatus::fromAmounts($this->total, $grossPaid),
        ])->save();
    }
}
