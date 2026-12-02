<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderGatewayWebhookEvent extends Model
{
    protected $fillable = [
        'tenant_id',
        'provider',
        'provider_event_id',
        'provider_reference',
        'event_type',
        'payload',
        'status',
        'processing_attempts',
        'processed_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }
}
