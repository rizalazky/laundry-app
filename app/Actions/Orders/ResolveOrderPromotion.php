<?php

namespace App\Actions\Orders;

use App\Models\Promo;
use App\Models\Voucher;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use DomainException;

class ResolveOrderPromotion
{
    /**
     * @return array{promo: Promo, voucher: Voucher, discount: BigDecimal}
     *
     * @throws DomainException
     */
    public function handle(int $tenantId, string $voucherCode, BigDecimal $subtotal): array
    {
        $code = strtoupper(trim($voucherCode));

        if ($code === '') {
            throw new DomainException('Kode voucher wajib diisi.');
        }

        $voucher = Voucher::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereRaw('UPPER(code) = ?', [$code])
            ->lockForUpdate()
            ->first();

        if ($voucher === null || ! $voucher->is_active) {
            throw new DomainException('Voucher tidak ditemukan atau tidak aktif.');
        }

        if (
            ($voucher->starts_at !== null && $voucher->starts_at->isFuture())
            || ($voucher->expires_at !== null && $voucher->expires_at->isPast())
        ) {
            throw new DomainException('Voucher belum berlaku atau sudah kedaluwarsa.');
        }

        if ($voucher->voucher_type !== Voucher::TYPE_GENERAL) {
            throw new DomainException('Voucher referral belum dapat digunakan pada checkout umum.');
        }

        if ($voucher->quota !== null && $voucher->used_count >= $voucher->quota) {
            throw new DomainException('Kuota voucher sudah habis.');
        }

        if ($voucher->promo_id === null) {
            throw new DomainException('Voucher ini belum terhubung dengan promo.');
        }

        $promo = Promo::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereKey($voucher->promo_id)
            ->lockForUpdate()
            ->first();

        if ($promo === null) {
            throw new DomainException('Promo untuk voucher ini tidak aktif.');
        }

        return [
            'promo' => $promo,
            'voucher' => $voucher,
            'discount' => $this->promoDiscount($promo, $subtotal),
        ];
    }

    /**
     * Resolve the automatic promo for a checkout without a voucher code
     * (UAT-026). Only promos the owner marked auto_apply participate; the
     * single largest eligible discount wins (lowest id on a tie) and
     * ineligible or invalid promos are skipped silently so they can never
     * block checkout. With $lock every candidate row is locked before the
     * winner is picked, for use inside the CreateOrder transaction, so the
     * winner cannot change between selection and checkout and an ineligible
     * candidate simply falls back to the next eligible one; without it this
     * is a read-only preview for POS.
     *
     * @return array{promo: Promo, voucher: null, discount: BigDecimal}|null
     */
    public function resolveAuto(int $tenantId, BigDecimal $subtotal, bool $lock = false): ?array
    {
        if ($subtotal->isLessThanOrEqualTo(0)) {
            return null;
        }

        $candidates = Promo::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('auto_apply', true)
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('start_at')->orWhere('start_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('end_at')->orWhere('end_at', '>=', now()))
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();

        $best = null;

        foreach ($candidates as $promo) {
            try {
                $discount = $this->promoDiscount($promo, $subtotal);
            } catch (DomainException) {
                continue;
            }

            if ($discount->isLessThanOrEqualTo(0)) {
                continue;
            }

            if ($best === null || $discount->isGreaterThan($best['discount'])) {
                $best = ['promo' => $promo, 'voucher' => null, 'discount' => $discount];
            }
        }

        return $best;
    }

    /**
     * Eligibility and discount for one promo, shared by the voucher and
     * automatic paths so both enforce identical rules.
     *
     * @throws DomainException
     */
    private function promoDiscount(Promo $promo, BigDecimal $subtotal): BigDecimal
    {
        if (! $promo->is_active) {
            throw new DomainException('Promo untuk voucher ini tidak aktif.');
        }

        if (
            ($promo->start_at !== null && $promo->start_at->isFuture())
            || ($promo->end_at !== null && $promo->end_at->isPast())
        ) {
            throw new DomainException('Promo belum berlaku atau sudah berakhir.');
        }

        $rules = $promo->rules ?? [];

        if (! is_array($rules)) {
            throw new DomainException('Promo memiliki ketentuan yang belum didukung pada checkout.');
        }

        $unsupportedRules = array_diff(array_keys($rules), ['minimum_order']);

        if ($unsupportedRules !== []) {
            throw new DomainException('Promo memiliki ketentuan yang belum didukung pada checkout.');
        }

        $minimumOrder = $rules['minimum_order'] ?? null;

        if (is_string($minimumOrder)) {
            $minimumOrder = trim($minimumOrder);
        }

        if ($minimumOrder !== null && (! is_numeric($minimumOrder) || (float) $minimumOrder < 0)) {
            throw new DomainException('Minimum transaksi promo tidak valid.');
        }

        if ($minimumOrder !== null) {
            try {
                $minimum = BigDecimal::of((string) $minimumOrder);
            } catch (MathException) {
                throw new DomainException('Minimum transaksi promo tidak valid.');
            }

            if ($subtotal->isLessThan($minimum)) {
                throw new DomainException('Subtotal belum memenuhi minimum transaksi promo.');
            }
        }

        $rewardValue = BigDecimal::of((string) $promo->reward_value)->toScale(2, RoundingMode::HalfUp);

        if ($promo->reward_type === Promo::REWARD_PERCENT) {
            if ($rewardValue->isLessThanOrEqualTo(0) || $rewardValue->isGreaterThan(100)) {
                throw new DomainException('Persentase promo harus lebih dari 0 dan maksimal 100%.');
            }

            $discount = $subtotal
                ->multipliedBy($rewardValue)
                ->dividedBy(100, 2, RoundingMode::HalfUp);
        } elseif ($promo->reward_type === Promo::REWARD_FIXED) {
            if ($rewardValue->isLessThanOrEqualTo(0)) {
                throw new DomainException('Nominal promo harus lebih dari 0.');
            }

            $discount = $rewardValue->isGreaterThan($subtotal) ? $subtotal : $rewardValue;
        } else {
            throw new DomainException('Jenis benefit promo tidak didukung.');
        }

        return $discount->toScale(2, RoundingMode::HalfUp);
    }
}
