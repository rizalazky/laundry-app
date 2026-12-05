<?php

namespace App\Filament\Owner\Resources\PointRewards\Pages;

use App\Filament\Owner\Resources\PointRewards\PointRewardResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPointRewards extends ListRecords
{
    protected static string $resource = PointRewardResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
