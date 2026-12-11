<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;

class SubscriptionCheckoutEvent extends Model
{
    protected $fillable = [
        'tenant_id',
        'checkout_session_id',
        'actor_id',
        'event_type',
        'from_status',
        'to_status',
        'metadata',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    public function checkoutSession(): BelongsTo
    {
        return $this->belongsTo(SubscriptionCheckoutSession::class, 'checkout_session_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
