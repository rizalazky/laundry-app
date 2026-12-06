<?php

namespace App\Filament\App\Resources\Investors\Pages;

use App\Filament\App\Resources\Investors\InvestorResource;
use App\Models\Branch;
use Illuminate\Validation\ValidationException;
use Filament\Resources\Pages\CreateRecord;

class CreateInvestor extends CreateRecord
{
    protected static string $resource = InvestorResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $tenantId = (int) auth()->user()->tenant_id;
        $branch = Branch::query()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->find($data['branch_id'] ?? null);

        if ($branch === null) {
            throw ValidationException::withMessages([
                'branch_id' => 'Pilih cabang aktif yang dimiliki perusahaan Anda.',
            ]);
        }

        $data['tenant_id'] = $tenantId;
        $data['branch_id'] = $branch->getKey();

        return $data;
    }
}
