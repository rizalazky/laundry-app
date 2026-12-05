<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CapitalMovement extends Model
{
    use BelongsToTenant;

    public const TYPE_MODAL_IN = 'modal_in';

    public const TYPE_PRIVE_OUT = 'prive_out';

    protected $fillable = [
        'tenant_id',
        'coa_id',
        'type',
        'amount',
        'notes',
        'transacted_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'transacted_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'coa_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
