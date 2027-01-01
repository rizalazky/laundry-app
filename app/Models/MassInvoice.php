<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MassInvoice extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'tenant_id',
        'mass_invoice_schedule_id',
        'customer_id',
        'invoice_no',
        'billing_period_start',
        'billing_period_end',
        'total_amount',
        'status',
        'trigger_type',
        'generated_at',
        'triggered_by',
    ];

    protected function casts(): array
    {
        return [
            'billing_period_start' => 'date',
            'billing_period_end' => 'date',
            'total_amount' => 'decimal:2',
            'generated_at' => 'datetime',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(MassInvoiceSchedule::class, 'mass_invoice_schedule_id');
    }

    public function customer(): BelongsTo
    {
        // History must stay readable after a customer is soft-deleted
        // (UAT-073); new-order/POS lookups query Customer directly and
        // therefore still exclude deleted customers.
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(MassInvoiceItem::class);
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }

    /**
     * Payment progress against the snapshotted balances: payments made after
     * issue are the order's paid_amount beyond what was already paid when
     * the balance was snapshotted (total - snapshot), clamped per item.
     *
     * @return 'unpaid'|'partial'|'paid'
     */
    public function paymentStatus(): string
    {
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->with('order')->get();

        $paidTowardInvoice = BigDecimal::zero()->toScale(2);

        foreach ($items as $item) {
            $order = $item->order;

            if ($order === null) {
                continue;
            }

            $snapshot = BigDecimal::of($item->balance_snapshot)->toScale(2);
            $paidBeforeIssue = BigDecimal::of($order->total)->minus($snapshot);
            $paidAfterIssue = BigDecimal::of($order->paid_amount)->minus($paidBeforeIssue);

            if ($paidAfterIssue->isLessThan(0)) {
                $paidAfterIssue = BigDecimal::zero()->toScale(2);
            }

            if ($paidAfterIssue->isGreaterThan($snapshot)) {
                $paidAfterIssue = $snapshot;
            }

            $paidTowardInvoice = $paidTowardInvoice->plus($paidAfterIssue);
        }

        if ($paidTowardInvoice->isLessThanOrEqualTo(0)) {
            return 'unpaid';
        }

        return $paidTowardInvoice->isGreaterThanOrEqualTo(BigDecimal::of($this->total_amount))
            ? 'paid'
            : 'partial';
    }
}
