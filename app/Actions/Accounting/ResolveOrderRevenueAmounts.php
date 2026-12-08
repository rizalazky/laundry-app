<?php

namespace App\\Actions\\Accounting;

use App\\Models\\Order;
use Brick\\Math\\BigDecimal;
use DomainException;

class ResolveOrderRevenueAmounts
{
    /**
     * Resolve immutable order snapshot amounts for revenue posting and reversal.
     *
     * @return array{gross: BigDecimal, discount: BigDecimal, net: BigDecimal}
     *
     * @throws DomainException
     */
    public function handle(Order $order): array
    {
        $gross = BigDecimal::of((string) $order->subtotal)->toScale(2);
        $discount = BigDecimal::of((string) $order->discount)->toScale(2);
        $net = BigDecimal::of((string) $order->total)->toScale(2);

        if (
            $gross->isLessThan(0)
            || $discount->isLessThan(0)
            || $net->isLessThan(0)
            || $discount->isGreaterThan($gross)
            || ! $gross->minus($discount)->isEqualTo($net)
        ) {
            throw new DomainException('Snapshot subtotal, diskon, dan total order tidak konsisten; jurnal pendapatan tidak dapat diposting.');
        }

        return [
            'gross' => $gross,
            'discount' => $discount,
            'net' => $net,
        ];
    }
}
