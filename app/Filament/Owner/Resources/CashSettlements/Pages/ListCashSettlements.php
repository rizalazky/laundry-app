<?php

namespace App\\Filament\\Owner\\Resources\\CashSettlements\\Pages;

class ListCashSettlements extends \\App\\Filament\\App\\Resources\\CashSettlements\\Pages\\ListCashSettlements
{
    protected static string $resource = \\App\\Filament\\Owner\\Resources\\CashSettlements\\CashSettlementResource::class;

    protected string $view = 'filament.owner.pages.cash-settlements';
}
