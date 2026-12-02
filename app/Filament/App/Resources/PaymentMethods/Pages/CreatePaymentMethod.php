<?php

namespace App\Filament\App\Resources\PaymentMethods\Pages;

use App\Filament\App\Resources\PaymentMethods\PaymentMethodResource;
use App\Models\TenantPaymentMethod;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreatePaymentMethod extends CreateRecord
{
    protected static string $resource = PaymentMethodResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        abort_unless(PaymentMethodResource::canCreate(), 403);

        return DB::transaction(function () use ($data): Model {
            $branchIds = $data['branch_ids'] ?? [];
            unset($data['branch_ids']);

            $data['tenant_id'] = Auth::user()->tenant_id;
            $data['code'] = 'custom_'.Str::lower(Str::random(16));
            $data['processing_type'] = 'manual';
            $data['is_builtin'] = false;

            $method = TenantPaymentMethod::query()->create($data);
            $method->syncAvailableBranches($branchIds);

            return $method;
        });
    }
}
