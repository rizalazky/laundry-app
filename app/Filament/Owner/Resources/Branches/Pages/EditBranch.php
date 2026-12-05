<?php

namespace App\Filament\Owner\Resources\Branches\Pages;

use App\Filament\Owner\Resources\Branches\BranchResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditBranch extends EditRecord
{
    protected static string $resource = BranchResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['workshop_ids'] = $this->record->workshops()->pluck('branches.id')->all();

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['workshop_ids']);

        return $data;
    }

    protected function afterSave(): void
    {
        if (! $this->record->is_workshop) {
            $this->record->syncWorkshops($this->data['workshop_ids'] ?? []);
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->visible(fn (): bool => ! $this->record->orders()->exists()),
        ];
    }
}
