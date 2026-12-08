<?php

namespace App\Filament\App\Resources\CashDepositRequests\Pages;

use App\Actions\Accounting\SubmitCashDepositRequest;
use App\Filament\App\Resources\CashDepositRequests\CashDepositRequestResource;
use App\Models\User;
use DomainException;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreateCashDepositRequest extends CreateRecord
{
    protected static string $resource = CashDepositRequestResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $user = Auth::user();

        if (! $user instanceof User || $user->role === 'tenant_owner' || Filament::getTenant() === null) {
            throw ValidationException::withMessages([
                'amount' => 'Pengajuan setoran kas harus dibuat dari panel operasional cabang.',
            ]);
        }

        try {
            $request = app(SubmitCashDepositRequest::class)->handle(
                tenantId: (int) $user->tenant_id,
                branchId: (int) Filament::getTenant()->getKey(),
                targetCoaId: (int) $data['target_coa_id'],
                amount: (string) $data['amount'],
                referenceNumber: isset($data['reference_number']) ? (string) $data['reference_number'] : null,
                referenceNumber: isset($data['reference_number']) ? (string) $data['reference_number'] : null,
                notes: isset($data['notes']) ? (string) $data['notes'] : null,
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['amount' => $exception->getMessage()]);
        }

        Notification::make()
            ->title('Pengajuan setoran kas berhasil dikirim')
            ->body('Setoran belum dijurnal. Owner akan memverifikasi nominal dan akun tujuan terlebih dahulu.')
            ->success()
            ->send();

        return $request;
    }
}
