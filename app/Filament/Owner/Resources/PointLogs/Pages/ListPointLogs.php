<?php

namespace App\Filament\Owner\Resources\PointLogs\Pages;

use App\Filament\Owner\Resources\PointLogs\PointLogResource;
use Filament\Resources\Pages\ListRecords;

class ListPointLogs extends ListRecords
{
    protected static string $resource = PointLogResource::class;
}
