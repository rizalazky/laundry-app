<?php

namespace App\Filament\Owner\Resources\CapitalMovements\Pages;

use App\Filament\Owner\Resources\CapitalMovements\CapitalMovementResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCapitalMovements extends ListRecords
{
    protected static string $resource = CapitalMovementResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->visible(fn (): bool => CapitalMovementResource::canCreate())];
    }
}
