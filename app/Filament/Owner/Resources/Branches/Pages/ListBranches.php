<?php

namespace App\Filament\Owner\Resources\Branches\Pages;

use App\Filament\Owner\Resources\Branches\BranchResource;
use App\Services\EntitlementService;
use Filament\Actions\CreateAction;
use Illuminate\Support\Facades\Auth;
use Filament\Resources\Pages\ListRecords;

class ListBranches extends ListRecords
{
    protected static string $resource = BranchResource::class;

    public function getSubheading(): ?string
    {
        $tenant = Auth::user()?->tenant;

        if ($tenant === null) {
            return null;
        }

        $service = app(EntitlementService::class);
        $limit = $service->outletLimit($tenant);

        if ($limit === null) {
            return 'Outlet aktif: '.$service->activeOutletCount($tenant).' (tanpa batas paket). Workshop tidak dihitung dalam kuota outlet.';
        }

        return 'Outlet aktif: '.$service->activeOutletCount($tenant).' dari maks. '.$limit
            .' outlet paket Anda. Workshop tidak dihitung dalam kuota outlet.';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
