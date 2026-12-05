<?php

namespace App\\Filament\\Owner\\Resources\\BankTransfers\\Pages;

use App\\Filament\\Owner\\Resources\\BankTransfers\\BankTransferResource;
use Filament\\Actions\\CreateAction;
use Filament\\Resources\\Pages\\ListRecords;

class ListBankTransfers extends ListRecords
{
    protected static string $resource = BankTransferResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->visible(fn (): bool => BankTransferResource::canCreate()),
        ];
    }
}
