<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class OrderPackage extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'order_id',
        'created_by',
        'code',
        'name',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): BelongsToMany
    {
        return $this->belongsToMany(OrderItem::class, 'order_package_items', 'order_package_id', 'order_item_id')
            ->withPivot(['tenant_id', 'order_id'])
            ->withTimestamps()
            ->orderBy('order_items.id');
    }
}
