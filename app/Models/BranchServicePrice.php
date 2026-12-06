<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class BranchServicePrice extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'branch_id',
        'service_id',
        'price',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (BranchServicePrice $branchServicePrice): void {
            $service = Service::query()
                ->withoutGlobalScope('tenant')
                ->whereKey($branchServicePrice->service_id)
                ->first();

            $branch = Branch::query()
                ->withoutGlobalScope('tenant')
                ->whereKey($branchServicePrice->branch_id)
                ->first();

            if (
                $service === null
                || $branch === null
                || ($branchServicePrice->tenant_id !== null && (int) $service->tenant_id !== (int) $branchServicePrice->tenant_id)
                || (int) $branch->tenant_id !== (int) $service->tenant_id
            ) {
                throw ValidationException::withMessages([
                    'branch_id' => 'Cabang harga khusus harus berasal dari tenant layanan yang sama.',
                ]);
            }

            // Existing overrides may remain attached to an outlet that has since
            // been deactivated. New assignments or reassignment must use an active outlet.
            if ((! $branchServicePrice->exists || $branchServicePrice->isDirty('branch_id')) && ! $branch->is_active) {
                throw ValidationException::withMessages([
                    'branch_id' => 'Harga khusus hanya dapat dibuat untuk cabang aktif.',
                ]);
            }

            $branchServicePrice->tenant_id = (int) $service->tenant_id;
        });
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
