<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;
use Illuminate\\Database\\Eloquent\\Relations\\HasMany;

class ScheduledSubscriptionPlanChange extends Model
{
    protected $fillable = [
        'tenant_id',
        'subscription_id',
        'from_plan_id',
        'to_plan_id',
        'requested_by',
        'invoice_id',
        'billing_interval',
        'effective_at',
        'status',
        'cancelled_at',
        'applied_at',
    ];

    protected function casts(): array
    {
        return [
            'effective_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function fromPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'from_plan_id');
    }

    public function toPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'to_plan_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SubscriptionInvoice::class, 'invoice_id');
    }

    public function checkoutSessions(): HasMany
    {
        return $this->hasMany(SubscriptionCheckoutSession::class, 'scheduled_plan_change_id');
    }
}
