<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'description',
        'monthly_price',
        'yearly_price',
        'currency',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'monthly_price' => 'decimal:2',
            'yearly_price' => 'decimal:2',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Percentage saved by paying yearly instead of twelve monthly payments,
     * or null when the yearly price is not actually cheaper (UAT-034).
     */
    public function yearlySavingsPercentage(): ?float
    {
        if ($this->monthly_price === null || $this->yearly_price === null) {
            return null;
        }

        // Compare in cents so a yearly price that is exactly 12x the monthly
        // price is never mistaken for a saving through float rounding.
        $monthlyCents = (int) round((float) $this->monthly_price * 100);
        $yearlyCents = (int) round((float) $this->yearly_price * 100);
        $twelveMonthlyCents = $monthlyCents * 12;

        if ($monthlyCents <= 0 || $yearlyCents < 0 || $yearlyCents >= $twelveMonthlyCents) {
            return null;
        }

        return (1 - $yearlyCents / $twelveMonthlyCents) * 100;
    }

    /**
     * Label for the yearly billing toggle, or null when yearly billing is
     * not cheaper for every plan that offers it. A single percentage is
     * only shown when all yearly plans save the same rounded percentage,
     * so the label never overstates the saving for any plan (UAT-034).
     *
     * @param  iterable<self>  $plans
     */
    public static function yearlySavingsLabel(iterable $plans): ?string
    {
        $percentages = collect($plans)
            ->filter(fn (self $plan): bool => $plan->yearly_price !== null)
            ->map(fn (self $plan): ?float => $plan->yearlySavingsPercentage());

        if ($percentages->isEmpty() || $percentages->contains(fn (?float $percentage): bool => $percentage === null)) {
            return null;
        }

        $roundedPercentages = $percentages
            ->map(fn (float $percentage): int => (int) round($percentage))
            ->unique();

        if ($roundedPercentages->count() === 1 && $roundedPercentages->first() >= 1) {
            return 'Lebih hemat '.$roundedPercentages->first().'%';
        }

        return 'Lebih hemat';
    }

    public function features(): HasMany
    {
        return $this->hasMany(PlanFeature::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }
}
