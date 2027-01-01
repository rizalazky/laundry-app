<?php

namespace App\Actions\Loyalty;

use App\Models\Customer;
use App\Models\PointLog;
use App\Models\PointReward;
use App\Models\Promo;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Voucher;
use App\Services\EntitlementService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Exchange a customer's points for a reward from the "Tukar Poin" menu
 * (Serasi decision 2027-01-02, replacing direct POS redemption):
 *
 * - A reward with discount_amount > 0 issues a single-use voucher bound
 *   to the redeeming customer. Points and stock are debited here, at
 *   redemption time; the voucher is later entered in POS like a normal
 *   voucher. Its value is snapshotted into a dedicated fixed-amount
 *   promo so editing the reward afterwards cannot change a voucher the
 *   customer already paid for with points.
 * - A reward with discount_amount = 0 is a physical item handed over
 *   at the counter.
 *
 * An unused voucher that expires, or an order paid with it that is
 * refunded, does not restore points or voucher quota automatically
 * (existing voucher-risk handling).
 */
class RedeemCustomerReward
{
    /** Days a point-redemption voucher stays valid after issuance. */
    public const VOUCHER_VALID_DAYS = 30;

    /**
     * @return array{point_log: PointLog, voucher: Voucher|null}
     */
    public function handle(User $actor, int $customerId, int $rewardId): array
    {
        if (Auth::hasUser() && (int) Auth::id() !== (int) $actor->getKey()) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk menukarkan poin pelanggan.');
        }

        $actor = User::query()->find($actor->getKey());

        if (
            $actor === null || ! $actor->is_active || $actor->tenant_id === null
            || ! in_array($actor->role, ['tenant_owner', 'branch_manager', 'cashier'], true)
            || ! $actor->hasPermissionTo('loyalty.redeem')
        ) {
            throw new AuthorizationException('Anda tidak memiliki izin untuk menukarkan poin pelanggan.');
        }

        $tenant = Tenant::query()->find($actor->tenant_id);

        if ($tenant === null) {
            throw new AuthorizationException('Tenant loyalty tidak ditemukan.');
        }

        app(EntitlementService::class)->assertCanWrite($tenant);

        return DB::transaction(function () use ($actor, $customerId, $rewardId): array {
            $customer = Customer::query()->where('tenant_id', $actor->tenant_id)
                ->lockForUpdate()->find($customerId);

            if (! $customer) {
                throw ValidationException::withMessages(['customer_id' => 'Pelanggan tidak ditemukan pada tenant ini.']);
            }

            $reward = PointReward::query()->where('tenant_id', $actor->tenant_id)
                ->where('is_active', true)->lockForUpdate()->find($rewardId);

            if (! $reward) {
                throw ValidationException::withMessages(['point_reward_id' => 'Hadiah tidak tersedia atau tidak aktif.']);
            }

            $requiredPoints = (int) $reward->points_required;

            if ((int) $customer->loyalty_points < $requiredPoints) {
                throw ValidationException::withMessages(['customer_id' => 'Poin pelanggan tidak mencukupi untuk menukarkan hadiah ini.']);
            }

            if ($reward->stock !== null && (float) $reward->stock < 1) {
                throw ValidationException::withMessages(['point_reward_id' => 'Stok hadiah sudah habis.']);
            }

            // Consume expiring earned points first. Manual legacy points remain available after these lots.
            $remainingToConsume = $requiredPoints;
            $lots = DB::table('loyalty_point_lots')
                ->where('tenant_id', $actor->tenant_id)
                ->where('customer_id', $customer->id)
                ->where('points_remaining', '>', 0)
                ->where('expires_at', '>', now())
                ->orderBy('expires_at')->orderBy('id')
                ->lockForUpdate()->get();

            foreach ($lots as $lot) {
                if ($remainingToConsume < 1) {
                    break;
                }

                $consumed = min($remainingToConsume, (int) $lot->points_remaining);
                DB::table('loyalty_point_lots')->where('id', $lot->id)->update([
                    'points_remaining' => (int) $lot->points_remaining - $consumed,
                    'updated_at' => now(),
                ]);
                $remainingToConsume -= $consumed;
            }

            $customer->forceFill([
                'loyalty_points' => (int) $customer->loyalty_points - $requiredPoints,
            ])->save();

            if ($reward->stock !== null) {
                $reward->stock = (float) $reward->stock - 1;
                $reward->save();
            }

            $voucher = $this->issueVoucher($actor, $customer, $reward);

            $pointLog = PointLog::query()->create([
                'tenant_id' => $actor->tenant_id,
                'customer_id' => $customer->id,
                'type' => PointLog::TYPE_REDEEM,
                'points' => $requiredPoints,
                'description' => $voucher === null
                    ? 'Penukaran hadiah: '.$reward->reward_name
                    : 'Penukaran hadiah: '.$reward->reward_name.' · Voucher '.$voucher->code,
            ]);

            return ['point_log' => $pointLog, 'voucher' => $voucher];
        });
    }

    private function issueVoucher(User $actor, Customer $customer, PointReward $reward): ?Voucher
    {
        $discountAmount = BigDecimal::of((string) $reward->discount_amount)
            ->toScale(2, RoundingMode::HalfUp);

        if ($discountAmount->isLessThanOrEqualTo(0)) {
            return null;
        }

        $expiresAt = now()->addDays(self::VOUCHER_VALID_DAYS);

        $promo = Promo::query()->create([
            'tenant_id' => $actor->tenant_id,
            'name' => Str::limit('Tukar Poin: '.$reward->reward_name, 255, ''),
            'category' => Promo::CATEGORY_POINT_REWARD,
            'reward_type' => Promo::REWARD_FIXED,
            'reward_value' => (string) $discountAmount,
            'start_at' => now(),
            'end_at' => $expiresAt,
            'is_active' => true,
            'rules' => null,
        ]);

        return Voucher::query()->create([
            'tenant_id' => $actor->tenant_id,
            'promo_id' => $promo->id,
            'customer_id' => $customer->id,
            'code' => $this->generateUniqueCode((int) $actor->tenant_id),
            'voucher_type' => Voucher::TYPE_GENERAL,
            'quota' => 1,
            'used_count' => 0,
            'starts_at' => now(),
            'expires_at' => $expiresAt,
            'is_active' => true,
        ]);
    }

    private function generateUniqueCode(int $tenantId): string
    {
        // Random, unguessable, unique per tenant (the vouchers table also
        // enforces unique(tenant_id, code)). Ambiguous characters such
        // as 0/O and 1/I are excluded so the code survives being read
        // aloud or copied from a receipt.
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        do {
            $code = 'POIN-'
                .collect(range(1, 4))->map(fn (): string => $alphabet[random_int(0, strlen($alphabet) - 1)])->implode('')
                .'-'
                .collect(range(1, 4))->map(fn (): string => $alphabet[random_int(0, strlen($alphabet) - 1)])->implode('');

            $exists = Voucher::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->where('code', $code)
                ->exists();
        } while ($exists);

        return Str::upper($code);
    }
}
