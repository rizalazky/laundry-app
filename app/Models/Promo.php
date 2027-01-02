<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Promo extends Model
{
    use BelongsToTenant;

    public const CATEGORY_BASIC = 'basic';
    public const CATEGORY_GENERAL = 'general';

    /**
     * Snapshot promo created per point redemption; hidden from the
     * promo management UI so its value cannot be edited after the
     * customer already paid with points.
     */
    public const CATEGORY_POINT_REWARD = 'point_reward';
    public const REWARD_PERCENT = 'percent';
    public const REWARD_FIXED = 'fixed_amount';

    protected $fillable = [
        'tenant_id', 'name', 'category', 'reward_type', 'reward_value', 'minimum_order_amount',
        'start_at', 'end_at', 'is_active', 'auto_apply', 'rules',
    ];

    protected function casts(): array
    {
        return [
            'reward_value' => 'decimal:2',
            'minimum_order_amount' => 'decimal:2',
            'start_at' => 'datetime',
            'end_at' => 'datetime',
            'is_active' => 'boolean',
            'auto_apply' => 'boolean',
            'rules' => 'array',
        ];
    }

    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }
}
