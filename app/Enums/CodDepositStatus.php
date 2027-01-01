<?php

namespace App\Enums;

enum CodDepositStatus: string
{
    case NotRequired = 'not_required';
    case Pending = 'pending';
    case Confirmed = 'confirmed';

    public function label(): string
    {
        return match ($this) {
            self::NotRequired => 'Tidak Perlu Setoran',
            self::Pending => 'Menunggu Setoran',
            self::Confirmed => 'Setoran Terkonfirmasi',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::NotRequired => 'gray',
            self::Pending => 'warning',
            self::Confirmed => 'success',
        };
    }
}
