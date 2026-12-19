<?php

namespace App\Filament\Owner\Resources\StockMovements\Pages;

use App\Actions\Inventory\RecordStockPurchase;
use App\Filament\Owner\Resources\StockMovements\StockMovementResource;
use App\Models\Branch;
use App\Models\StockMovement;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreateStockPurchase extends CreateRecord
{
    protected static string $resource = StockMovementResource::class;

    protected static ?string $title = 'Catat Pembelian Stok';

    protected function handleRecordCreation(array $data): Model
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            throw ValidationException::withMessages([
                'branch_id' => 'Pengguna aktif tidak valid.',
            ]);
        }

        $branch = Branch::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('is_active', true)
            ->find($data['branch_id'] ?? null);

        if (! $branch instanceof Branch) {
            throw ValidationException::withMessages([
                'branch_id' => 'Lokasi penerimaan tidak valid untuk perusahaan ini.',
            ]);
        }

        try {
            return app(RecordStockPurchase::class)->handle(
                branch: $branch,
                user: $user,
                inventoryItemId: (int) ($data['inventory_item_id'] ?? 0),
                supplierId: (int) ($data['supplier_id'] ?? 0),
                purchaseQuantity: (string) ($data['quantity'] ?? ''),
                purchaseUnitCost: (string) ($data['unit_cost'] ?? ''),
                paymentSourceType: (string) ($data['payment_source_type'] ?? ''),
                bankAccountId: filled($data['bank_account_id'] ?? null) ? (int) $data['bank_account_id'] : null,
                notes: $data['notes'] ?? null,
            );
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            if (isset($errors['purchase_quantity'])) {
                $errors['quantity'] = array_merge(
                    $errors['quantity'] ?? [],
                    $errors['purchase_quantity'],
                );

                unset($errors['purchase_quantity']);
            }

            throw ValidationException::withMessages($errors);
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Pembelian stok dan jurnal berhasil dicatat';
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
