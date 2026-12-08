<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CashDepositRequest extends Model
{
    use BelongsToTenant;

    public const STATUS_PENDING = 'pending';
    public const STATUS_POSTED = 'posted';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'tenant_id', 'branch_id', 'requested_by', 'reviewed_by', 'target_bank_id', 'target_coa_id', 'target_coa_id',
        'settlement_id', 'amount', 'verified_amount', 'notes', 'status',
        'review_note', 'reference_number', 'requested_at', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'verified_amount' => 'decimal:2',
            'requested_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function targetBank(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'target_bank_id');
    }

    public function targetAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'target_coa_id');
    }

    public function targetAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'target_coa_id');
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(CashSettlement::class, 'settlement_id');
    }
}
