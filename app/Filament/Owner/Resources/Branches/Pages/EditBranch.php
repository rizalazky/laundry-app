<?php

namespace App\Filament\Owner\Resources\Branches\Pages;

use App\Filament\Owner\Resources\Branches\BranchResource;
use App\Models\Tenant;
use App\Services\EntitlementService;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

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

        // Reactivating an outlet consumes quota again; block it at full
        // quota instead of letting the limit be bypassed via edit.
        if (! $this->record->is_workshop
            && ! $this->record->is_active
            && (bool) ($data['is_active'] ?? false)) {
            $tenant = Tenant::query()->whereKey($this->record->tenant_id)->lockForUpdate()->firstOrFail();
            $service = app(EntitlementService::class);

            if (! $service->canCreateBranch($tenant)) {
                $limit = $service->outletLimit($tenant);

                throw ValidationException::withMessages([
                    'data.is_active' => 'Kuota outlet paket Anda sudah penuh ('
                        .$service->activeOutletCount($tenant).' dari '.$limit.' outlet aktif). '
                        .'Nonaktifkan outlet lain atau upgrade paket sebelum mengaktifkan outlet ini.',
                ]);
            }
        }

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
