<?php

namespace App\\Support;

use Brick\\Math\\BigDecimal;

class MoneyFormatter
{
    /**
     * Format a monetary amount with up to two meaningful decimal places.
     */
    public static function format(mixed $amount): string
    {
        if (! is_numeric($amount)) {
            return '0';
        }

        $value = BigDecimal::of((string) $amount)->toScale(2);
        $decimalPart = explode('.', (string) $value, 2)[1] ?? '';
        $decimals = rtrim($decimalPart, '0') === '' ? 0 : 2;

        return number_format((float) (string) $value, $decimals, ',', '.');
    }
}
