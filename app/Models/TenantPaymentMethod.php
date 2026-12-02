<?php

namespace App\Models;

use App\Enums\PaymentMethod as PaymentMethodCategory;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TenantPaymentMethod extends Model
{
    use BelongsToTenant, HasFactory;

    protected $table = 'payment_methods';

    protected $fillable = [
        'tenant_id',
        'code',
        'name',
        'category',
        'processing_type',
        'instructions',
        'bank_name',
        'account_number',
        'account_holder',
        'available_to_all_branches',
        'is_builtin',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'category' => PaymentMethodCategory::class,
            'available_to_all_branches' => 'boolean',
            'is_builtin' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'payment_method_branches', 'payment_method_id', 'branch_id')
            ->withPivot('tenant_id')
            ->withPivot('created_at');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'payment_method_id');
    }

    public function isAvailableAt(Branch $branch): bool
    {
        if ((int) $branch->tenant_id !== (int) $this->tenant_id || ! $branch->is_active || $branch->is_workshop) {
            return false;
        }

        if ($this->available_to_all_branches) {
            return true;
        }

        return DB::table('payment_method_branches')
            ->where('tenant_id', $this->tenant_id)
            ->where('payment_method_id', $this->getKey())
            ->where('branch_id', $branch->getKey())
            ->exists();
    }

    /**
     * Replace outlet availability. Workshops are not cashier payment locations.
     *
     * @param  array<int, int|string>  $branchIds
     */
    public function syncAvailableBranches(array $branchIds): void
    {
        $branchIds = array_values(array_unique(array_map('intval', $branchIds)));

        if ($this->available_to_all_branches) {
            DB::table('payment_method_branches')
                ->where('tenant_id', $this->tenant_id)
                ->where('payment_method_id', $this->getKey())
                ->delete();

            return;
        }

        $validIds = Branch::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $this->tenant_id)
            ->where('is_workshop', false)
            ->where('is_active', true)
            ->whereIn('id', $branchIds)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($validIds === [] || count($validIds) !== count($branchIds)) {
            throw ValidationException::withMessages([
                'data.branch_ids' => 'Pilih minimal satu outlet aktif dari tenant yang sama.',
            ]);
        }

        DB::table('payment_method_branches')
            ->where('tenant_id', $this->tenant_id)
            ->where('payment_method_id', $this->getKey())
            ->delete();

        DB::table('payment_method_branches')->insert(array_map(
            fn (int $branchId): array => [
                'tenant_id' => $this->tenant_id,
                'payment_method_id' => $this->getKey(),
                'branch_id' => $branchId,
                'created_at' => now(),
            ],
            $validIds,
        ));
    }

    /**
     * Stable details copied into the append-only payment ledger.
     *
     * @return array<string, string|null>
     */
    public function snapshotDetails(): array
    {
        return array_filter([
            'category' => $this->category?->value,
            'processing_type' => $this->processing_type,
            'instructions' => $this->instructions,
            'bank_name' => $this->bank_name,
            'account_number' => $this->account_number,
            'account_holder' => $this->account_holder,
        ], fn ($value): bool => $value !== null && $value !== '');
    }
}
