<?php

namespace App\\Models;

use App\\Models\\Concerns\\BelongsToTenant;
use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;

class CashDrawerRequest extends Model
{
    use BelongsToTenant;

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_FULFILLED = 'fulfilled';

    protected $fillable = [
        'tenant_id', 'branch_id', 'requested_by', 'approved_by', 'fulfilled_by',
        'source_bank_id', 'source_coa_id', 'amount', 'purpose', 'status', 'review_note',
        'reference_number', 'requested_at', 'approved_at', 'fulfilled_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'requested_at' => 'datetime',
            'approved_at' => 'datetime',
            'fulfilled_at' => 'datetime',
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

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function fulfiller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'fulfilled_by');
    }

    public function sourceBank(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'source_bank_id');
    }

    public function sourceAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'source_coa_id');
    }
}
