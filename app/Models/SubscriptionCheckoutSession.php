<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;
use Illuminate\\Database\\Eloquent\\Relations\\HasMany;

class SubscriptionCheckoutSession extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'subscription_id',
        'user_id',
        'plan_id',
        'invoice_id',
        'scheduled_plan_change_id',
        'billing_interval',
        'change_type',
        'status',
        'quote_snapshot',
        'expires_at',
        'reviewed_at',
        'confirmed_at',
        'cancelled_at',
        'completed_at',
        'last_activity_at',
    ];

    protected function casts(): array
    {
        return [
            'quote_snapshot' => 'array',
            'expires_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'completed_at' => 'datetime',
            'last_activity_at' => 'datetime',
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SubscriptionInvoice::class, 'invoice_id');
    }

    public function scheduledPlanChange(): BelongsTo
    {
        return $this->belongsTo(ScheduledSubscriptionPlanChange::class, 'scheduled_plan_change_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SubscriptionCheckoutEvent::class, 'checkout_session_id')->orderBy('occurred_at');
    }
}
