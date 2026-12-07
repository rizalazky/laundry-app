<?php

namespace App\Filament\Owner\Resources\OrderAdjustments\Pages;

use App\Filament\Owner\Resources\OrderAdjustments\OrderAdjustmentResource;
use Filament\Resources\Pages\ListRecords;

class ListOrderAdjustments extends ListRecords
{
    protected static string $resource = OrderAdjustmentResource::class;
}
