<?php

namespace App\Filament\App\Resources\CashDepositRequests\Pages;

use App\Filament\App\Resources\CashDepositRequests\CashDepositRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListCashDepositRequests extends ListRecords
{
    protected static string $resource = CashDepositRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\CreateAction::make(),
        ];
    }
}
