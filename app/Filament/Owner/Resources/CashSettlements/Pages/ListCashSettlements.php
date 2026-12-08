<?php

namespace App\Filament\Owner\Resources\CashSettlements\Pages;

class ListCashSettlements extends \App\Filament\App\Resources\CashSettlements\Pages\ListCashSettlements
{
    protected static string $resource = \App\Filament\Owner\Resources\CashSettlements\CashSettlementResource::class;

    protected function getHeaderWidgets(): array
    {
        return [\App\Filament\Owner\Widgets\PendingCashDepositRequests::class];
    }
}
