<?php

namespace App\Models;

use App\Enums\ServiceUnit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Auth;

class OrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'service_id',
        'service_name',
        'unit',
        'quantity',
        'unit_price',
        'subtotal',
        'commission_snapshot',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'unit' => ServiceUnit::class,
            'quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'commission_snapshot' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder): void {
            $user = Auth::user();

            if ($user === null || $user->role === 'super_admin') {
                return;
            }

            if ($user->tenant_id === null) {
                $builder->whereRaw('1 = 0');

                return;
            }

            $builder->whereHas('order', fn (Builder $orders) => $orders->where('tenant_id', $user->tenant_id));
        });

        static::creating(function (OrderItem $orderItem): void {
            $user = Auth::user();

            // withoutGlobalScopes(): see OrderStatusLog — Filament's panel
            // tenancy scope must not hide outlet orders in workshop context;
            // the tenant boundary is re-checked explicitly.
            if (
                $user !== null
                && $user->role !== 'super_admin'
                && ($user->tenant_id === null || ! Order::query()->withoutGlobalScopes()
                    ->whereKey($orderItem->order_id)
                    ->where('tenant_id', $user->tenant_id)
                    ->exists())
            ) {
                throw (new ModelNotFoundException)->setModel(Order::class, [$orderItem->order_id]);
            }
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class)->withTrashed();
    }

    public function photos(): HasMany
    {
        return $this->hasMany(OrderItemPhoto::class)->orderBy('id');
    }

    public function progress(): HasOne
    {
        return $this->hasOne(OrderItemProgress::class);
    }

    public function statusLogs(): HasMany
    {
        return $this->hasMany(OrderItemStatusLog::class);
    }

    public function stageAssignments(): HasMany
    {
        return $this->hasMany(OrderItemStageAssignment::class);
    }
}
