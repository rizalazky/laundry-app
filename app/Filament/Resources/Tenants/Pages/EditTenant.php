<?php

namespace App\Filament\Resources\Tenants\Pages;

use App\Filament\Resources\Tenants\TenantResource;
use Filament\Resources\Pages\EditRecord;

class EditTenant extends EditRecord
{
    protected static string $resource = TenantResource::class;

    /**
     * Tenant deletion is intentionally unavailable from the edit screen.
     * Use the tenant's active status to suspend access.
     */
    protected function getHeaderActions(): array
    {
        return [];
    }
}
