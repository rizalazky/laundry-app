<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderPackageHandover extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'order_id', 'order_package_id', 'handed_over_by', 'handed_over_at', 'items_snapshot',
    ];

    protected function casts(): array
    {
        return ['handed_over_at' => 'datetime', 'items_snapshot' => 'array'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(OrderPackage::class, 'order_package_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handed_over_by');
    }
}
