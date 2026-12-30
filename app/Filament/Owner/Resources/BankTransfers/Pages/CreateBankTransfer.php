<?php

namespace App\Filament\Owner\Resources\BankTransfers\Pages;

use App\Actions\Accounting\RecordBankTransfer;
use App\Filament\Owner\Resources\BankTransfers\BankTransferResource;
use App\Models\BankAccount;
use App\Models\BankTransfer;
use App\Support\MoneyFormatter;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreateBankTransfer extends CreateRecord
{
    protected static string $resource = BankTransferResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $user = Auth::user();

        if (! $user instanceof User || ! $user->is_active || $user->role !== 'tenant_owner' || $user->tenant_id === null) {
            throw ValidationException::withMessages([
                'source_bank_id' => 'Hanya pemilik perusahaan aktif yang dapat mencatat transfer antar bank.',
            ]);
        }

        try {
            $transfer = app(RecordBankTransfer::class)->handle(
                tenantId: (int) $user->tenant_id,
                sourceBankId: (int) $data['source_bank_id'],
                destinationBankId: (int) $data['destination_bank_id'],
                amount: (string) $data['amount'],
                transferredAt: Carbon::parse($data['transferred_at']),
                branchId: filled($data['branch_id'] ?? null) ? (int) $data['branch_id'] : null,
                referenceNumber: (string) $data['reference_number'],
                createdBy: (int) $user->getKey(),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'amount' => $exception->getMessage(),
            ]);
        }

        $sourceBalance = (float) (BankAccount::query()->find($data['source_bank_id'])?->ledgerBalance() ?? '0');

        if ($sourceBalance < 0) {
            Notification::make()
                ->title('Transfer dicatat, saldo sumber negatif')
                ->body('Saldo tercatat rekening sumber kini -Rp '.MoneyFormatter::format(abs($sourceBalance))
                    .'. Periksa apakah ada pencatatan yang belum lengkap, misalnya saldo awal.')
                ->warning()
                ->send();
        } else {
            Notification::make()
                ->title('Transfer antar bank berhasil dicatat')
                ->body('Jurnal debit-kredit telah dibuat secara otomatis. Saldo tercatat rekening sumber: Rp '
                    .MoneyFormatter::format($sourceBalance).'.')
                ->success()
                ->send();
        }

        return $transfer;
    }
}
