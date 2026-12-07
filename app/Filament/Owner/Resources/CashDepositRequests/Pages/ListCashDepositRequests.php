<?php

namespace App\Filament\Owner\Resources\CashDepositRequests\Pages;

use App\Filament\Owner\Resources\CashDepositRequests\CashDepositRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListCashDepositRequests extends ListRecords
{
    protected static string $resource = CashDepositRequestResource::class;
}
