<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case Transfer = 'transfer';
    case Qris = 'qris';
    case EdcDebit = 'edc_debit';
    case EdcCredit = 'edc_credit';
    case Other = 'other';\n    case Gateway = 'gateway';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Tunai',
            self::Transfer => 'Transfer Bank',
            self::Qris => 'QRIS',
            self::EdcDebit => 'EDC Debit',
            self::EdcCredit => 'EDC Credit',
            self::Other => 'Lainnya',\n            self::Gateway => 'Payment Gateway',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $method) {
            $options[$method->value] = $method->label();
        }

        return $options;
    }
}
