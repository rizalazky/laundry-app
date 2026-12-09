<?php

namespace App\Support;

use Brick\Math\BigDecimal;

class MoneyFormatter
{
    /**
     * Format a monetary amount with up to two meaningful decimal places.
     */
    public static function format(mixed $amount): string
    {
        $normalized = $amount instanceof BigDecimal ? (string) $amount : $amount;

        if (! is_numeric($normalized)) {
            return '0';
        }

        $value = BigDecimal::of((string) $normalized)->toScale(2);
        $decimalPart = explode('.', (string) $value, 2)[1] ?? '';
        $decimals = rtrim($decimalPart, '0') === '' ? 0 : 2;

        return number_format((float) (string) $value, $decimals, ',', '.');
    }
}
