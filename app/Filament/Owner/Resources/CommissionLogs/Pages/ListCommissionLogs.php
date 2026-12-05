<?php

namespace App\Filament\Owner\Resources\CommissionLogs\Pages;

use App\Filament\Owner\Resources\CommissionLogs\CommissionLogResource;
use Filament\Resources\Pages\ListRecords;

class ListCommissionLogs extends ListRecords
{
    protected static string $resource = CommissionLogResource::class;
}
