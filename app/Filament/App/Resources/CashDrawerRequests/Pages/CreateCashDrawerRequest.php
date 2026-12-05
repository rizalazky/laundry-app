<?php

namespace App\Filament\App\Resources\CashDrawerRequests\Pages;

use App\Actions\Accounting\SubmitCashDrawerRequest;
use App\Filament\App\Resources\CashDrawerRequests\CashDrawerRequestResource;
use App\Models\CashDrawerRequest;
use App\Models\User;
use DomainException;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreateCashDrawerRequest extends CreateRecord
{
    protected static string $resource = CashDrawerRequestResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $user = Auth::user();

        if (! $user instanceof User || $user->role === 'tenant_owner' || Filament::getTenant() === null) {
            throw ValidationException::withMessages([
                'amount' => 'Permintaan kas laci harus diajukan dari panel operasional cabang.',
            ]);
        }

        try {
            $request = app(SubmitCashDrawerRequest::class)->handle(
                tenantId: (int) $user->tenant_id,
                branchId: (int) Filament::getTenant()->getKey(),
                amount: (string) $data['amount'],
                purpose: (string) $data['purpose'],
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['amount' => $exception->getMessage()]);
        }

        Notification::make()
            ->title('Permintaan kas laci berhasil diajukan')
            ->body('Owner akan meninjau permintaan ini.')
            ->success()
            ->send();

        return $request;
    }
}
