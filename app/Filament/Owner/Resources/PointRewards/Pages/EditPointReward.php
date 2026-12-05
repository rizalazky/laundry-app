<?php

namespace App\Filament\Owner\Resources\PointRewards\Pages;

use App\Filament\Owner\Resources\PointRewards\PointRewardResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditPointReward extends EditRecord
{
    protected static string $resource = PointRewardResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()->visible(fn (): bool => PointRewardResource::canDelete($this->getRecord()))];
    }
}
