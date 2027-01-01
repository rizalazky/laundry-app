<?php

namespace App\Actions\Commissions;

use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductionLog;
use App\Models\Tenant;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;

class AwardOrderCommissions
{
    public function handle(Order $order, CarbonInterface $earnedAt): void
    {
        // A fully refunded order earns no commission, even when production
        // finishes after the refund was realized (UAT-093). Unpaid orders
        // still earn: paid_amount is zero until the customer pays. Tenants
        // that disabled commission reversal keep awarding commission.
        if (BigDecimal::of($order->paid_amount)->isGreaterThan(0)
            && BigDecimal::of($order->netPaidAmount())->isLessThanOrEqualTo(0)) {
            $tenant = Tenant::query()->find($order->tenant_id);
            if ($tenant === null || $tenant->reversesCommissionOnRefund()) {
                return;
            }
        }

        // withoutGlobalScopes(): commissions are awarded inside the
        // workshop request, where Filament's panel tenancy scope filters
        // Order by branch_id = current branch. OrderItem's tenant scope
        // nests an Order query, so outlet orders handled by a workshop
        // (branch_id = outlet, workshop_id = workshop) returned no items
        // and no commission was ever recorded (UAT-050). The tenant
        // boundary is enforced explicitly from the locked order instead.
        $productionLogs = ProductionLog::query()->withoutGlobalScopes()
            ->where('tenant_id', $order->tenant_id)
            ->where('order_id', $order->getKey())
            ->whereNotNull('worker_id')
            ->whereNotNull('finished_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($productionLogs->isEmpty()) {
            return;
        }

        $items = OrderItem::query()->withoutGlobalScopes()
            ->where('order_id', $order->getKey())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($items as $item) {
            $totalCommission = BigDecimal::of($item->commission_snapshot ?? '0');

            if ($totalCommission->isLessThanOrEqualTo(0)) {
                continue;
            }

            $stageShare = $totalCommission->dividedBy($productionLogs->count(), 2, RoundingMode::Down);
            $allocated = BigDecimal::zero();

            foreach ($productionLogs->values() as $index => $productionLog) {
                $amount = $index === $productionLogs->count() - 1
                    ? $totalCommission->minus($allocated)
                    : $stageShare;

                $allocated = $allocated->plus($amount);

                CommissionLog::query()->withoutGlobalScopes()->firstOrCreate(
                    [
                        'order_item_id' => $item->getKey(),
                        'production_log_id' => $productionLog->getKey(),
                    ],
                    [
                        'tenant_id' => $order->tenant_id,
                        'user_id' => $productionLog->worker_id,
                        'order_id' => $order->getKey(),
                        'service_id' => $item->service_id,
                        'amount' => (string) $amount->toScale(2),
                        'earned_at' => $earnedAt,
                    ],
                );
            }
        }
    }
}
