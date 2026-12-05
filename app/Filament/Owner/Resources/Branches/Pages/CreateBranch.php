<?php

namespace App\Filament\Owner\Resources\Branches\Pages;

use App\Filament\Owner\Resources\Branches\BranchResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateBranch extends CreateRecord
{
    protected static string $resource = BranchResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['tenant_id'] = Auth::user()->tenant_id;
        $data['is_workshop'] = (bool) $data['is_workshop'];

        unset($data['workshop_ids']);

        return $data;
    }

    protected function afterCreate(): void
    {
        $workshopIds = $this->data['workshop_ids'] ?? [];

        if (! $this->record->is_workshop) {
            $this->record->syncWorkshops($workshopIds);
        }
    }
}
