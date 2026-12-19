<?php

namespace App\Filament\Owner\Resources\StockMovements\Pages;

use Filament\Actions\CreateAction;

class ListStockMovements extends \App\Filament\App\Resources\StockMovements\Pages\ListStockMovements
{
    protected static string $resource = \App\Filament\Owner\Resources\StockMovements\StockMovementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Catat Pembelian Stok'),
        ];
    }
}
