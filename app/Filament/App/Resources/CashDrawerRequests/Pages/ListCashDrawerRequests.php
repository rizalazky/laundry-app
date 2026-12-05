<?php

namespace App\Filament\App\Resources\CashDrawerRequests\Pages;

use App\Filament\App\Resources\CashDrawerRequests\CashDrawerRequestResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCashDrawerRequests extends ListRecords
{
    protected static string $resource = CashDrawerRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->visible(fn (): bool => CashDrawerRequestResource::canCreate())];
    }
}
