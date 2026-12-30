<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BankAccount extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'tenant_id', 'coa_id', 'bank_name', 'account_number', 'holder_name', 'is_active',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * Recorded ledger balance of this account's COA (debit minus credit).
     * May be negative when bookkeeping lags the real bank movement; callers
     * must show that explicitly instead of hiding it.
     */
    public function ledgerBalance(): string
    {
        $totals = JournalEntry::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $this->tenant_id)
            ->where('coa_id', $this->coa_id)
            ->selectRaw('COALESCE(SUM(debit), 0) as total_debit, COALESCE(SUM(credit), 0) as total_credit')
            ->first();

        $debit = BigDecimal::of(number_format((float) ($totals->total_debit ?? 0), 2, '.', ''));
        $credit = BigDecimal::of(number_format((float) ($totals->total_credit ?? 0), 2, '.', ''));

        return (string) $debit->minus($credit)->toScale(2);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'coa_id');
    }

    public function edcMachines(): HasMany
    {
        return $this->hasMany(EdcMachine::class);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(CashSettlement::class, 'target_bank_id');
    }
}
