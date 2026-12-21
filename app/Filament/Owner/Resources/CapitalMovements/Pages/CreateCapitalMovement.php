<?php

namespace App\Filament\Owner\Resources\CapitalMovements\Pages;

use App\Actions\Accounting\RecordCapitalMovement;
use App\Filament\Owner\Resources\CapitalMovements\CapitalMovementResource;
use App\Models\CapitalMovement;
use Carbon\CarbonImmutable;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateCapitalMovement extends CreateRecord
{
    protected static string $resource = CapitalMovementResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(RecordCapitalMovement::class)->handle(
                tenantId: (int) auth()->user()->tenant_id,
                type: $data['type'],
                accountId: (int) $data['coa_id'],
                amount: (string) $data['amount'],
                transactedAt: CarbonImmutable::parse($data['transacted_at']),
                notes: $data['notes'] ?? null,
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'data.amount' => $exception->getMessage(),
            ]);
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Pergerakan modal berhasil dicatat dan dijurnal';
    }
}
