<?php

namespace App\Filament\Owner\Resources\Branches\Pages;

use App\Filament\Owner\Resources\Branches\BranchResource;
use Filament\Resources\Pages\EditRecord;

class EditBranch extends EditRecord
{
    protected static string $resource = BranchResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['workshop_ids'] = $this->record->workshops()
            ->where('branches.is_active', true)
            ->pluck('branches.id')
            ->all();
        $data['default_workshop_id'] = $this->record->defaultWorkshop()->value('branches.id');

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // The location type is immutable after creation. Preserve the persisted
        // value instead of relying on a disabled form field being dehydrated.
        $data['is_workshop'] = (bool) $this->record->is_workshop;

        unset($data['workshop_ids']);

        return $data;
    }

    protected function afterSave(): void
    {
        if (! $this->record->is_workshop) {
            $this->record->syncWorkshops($this->data['workshop_ids'] ?? []);
        }
    }

}
