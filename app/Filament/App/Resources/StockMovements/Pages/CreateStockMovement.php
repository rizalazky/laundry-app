<?php

namespace App\Filament\App\Resources\StockMovements\Pages;

use App\Actions\Inventory\RecordStockMovement;
use App\Actions\Inventory\RecordStockPurchase;
use App\Enums\StockMovementType;
use App\Filament\App\Resources\StockMovements\StockMovementResource;
use App\Models\Branch;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreateStockMovement extends CreateRecord
{
    protected static string $resource = StockMovementResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $branch = Filament::getTenant();
        $user = Auth::user();

        if (! $branch instanceof Branch || ! $user instanceof User) {
            throw ValidationException::withMessages([
                'inventory_item_id' => 'Cabang atau pengguna aktif tidak valid.',
            ]);
        }

        $type = StockMovementType::tryFrom((string) ($data['movement_type'] ?? ''));

        if ($type === null) {
            throw ValidationException::withMessages([
                'movement_type' => 'Jenis mutasi stok tidak valid.',
            ]);
        }

        if ($type === StockMovementType::Purchase) {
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

        return app(RecordStockMovement::class)->handle(
            branch: $branch,
            user: $user,
            inventoryItemId: (int) $data['inventory_item_id'],
            movementType: $type,
            quantity: (string) $data['quantity'],
            notes: $data['notes'] ?? null,
            unitCost: (string) ($data['unit_cost'] ?? '0'),
        );
    }
}
