<?php

namespace App\Filament\Owner\Resources\MemberTiers\Pages;

use App\Filament\Owner\Resources\MemberTiers\MemberTierResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditMemberTier extends EditRecord
{
    protected static string $resource = MemberTierResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->visible(fn (): bool => MemberTierResource::canDelete($this->getRecord())),
        ];
    }
}
