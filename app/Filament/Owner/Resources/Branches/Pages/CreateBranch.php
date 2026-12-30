<?php

namespace App\Filament\Owner\Resources\Branches\Pages;

use App\Filament\Owner\Resources\Branches\BranchResource;
use App\Models\Branch;
use App\Models\Tenant;
use App\Services\EntitlementService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CreateBranch extends CreateRecord
{
    protected static string $resource = BranchResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['tenant_id'] = Auth::user()->tenant_id;
        $data['is_workshop'] = (bool) $data['is_workshop'];

        return $data;
    }

    protected function handleRecordCreation(array $data): Model
    {
        Gate::authorize('create', Branch::class);

        $user = Auth::user();
        $workshopIds = $data['workshop_ids'] ?? [];
        unset($data['workshop_ids']);

        return DB::transaction(function () use ($user, $data, $workshopIds): Branch {
            $tenant = Tenant::query()
                ->whereKey($user->tenant_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((bool) ($data['is_active'] ?? true)) {
                app(EntitlementService::class)->assertCanCreateBranch($tenant, (bool) $data['is_workshop']);
            }

            $branch = $tenant->branches()->create($data);

            if (! $branch->is_workshop) {
                $branch->syncWorkshops($workshopIds);
            }

            return $branch;
        });
    }
}
