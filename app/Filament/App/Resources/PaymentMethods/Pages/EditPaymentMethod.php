<?php

namespace App\Filament\App\Resources\PaymentMethods\Pages;

use App\Filament\App\Resources\PaymentMethods\PaymentMethodResource;
use App\Models\TenantPaymentMethod;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EditPaymentMethod extends EditRecord
{
    protected static string $resource = PaymentMethodResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var TenantPaymentMethod $record */
        $record = $this->getRecord();

        $data['branch_ids'] = $record->branches()
            ->pluck('branches.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless(PaymentMethodResource::canEdit($record), 403);

        return DB::transaction(function () use ($record, $data): Model {
            $branchIds = $data['branch_ids'] ?? [];
            unset($data['branch_ids']);

            $data['tenant_id'] = Auth::user()->tenant_id;
            $data['code'] = $record->code;
            $data['is_builtin'] = $record->is_builtin;
            $data['processing_type'] = $data['processing_type'] ?? $record->processing_type;
            $category = $record->is_builtin
                ? $record->category->value
                : ($data['category'] ?? $record->category->value);

            if ($data['processing_type'] === 'gateway' && $category !== 'gateway') {
                throw ValidationException::withMessages(['data.category' => 'Metode gateway harus menggunakan kategori Payment Gateway.']);
            }

            // Built-in categories are intentionally disabled in the form, so
            // Filament omits them from dehydrated form state.
            $data['category'] = $category;

            $record->fill($data)->save();
            $record->syncAvailableBranches($branchIds);

            return $record;
        });
    }
}
