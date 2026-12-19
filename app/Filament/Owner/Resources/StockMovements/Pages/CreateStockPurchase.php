<?php

namespace App\Filament\Owner\Resources\StockMovements\Pages;

use App\Actions\Inventory\RecordStockMovement;
use App\Enums\StockMovementType;
use App\Filament\Owner\Resources\StockMovements\StockMovementResource;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Math\Exception\RoundingNecessaryException;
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

        $item = InventoryItem::query()
            ->where('tenant_id', $user->tenant_id)
            ->with(['baseUnit', 'purchaseUnit'])
            ->find($data['inventory_item_id'] ?? null);

        if (! $item || ! $item->baseUnit || ! $item->purchaseUnit) {
            throw ValidationException::withMessages([
                'inventory_item_id' => 'Barang belum memiliki satuan pembelian dan satuan dasar yang valid.',
            ]);
        }

        $quantity = (string) ($data['quantity'] ?? '');
        $unitCost = (string) ($data['unit_cost'] ?? '0');
        $factor = BigDecimal::of((string) $item->purchase_unit_conversion_factor);

        try {
            $baseQuantity = BigDecimal::of($quantity)->multipliedBy($factor)->toScale(4);
        } catch (RoundingNecessaryException) {
            throw ValidationException::withMessages([
                'quantity' => 'Hasil konversi melebihi presisi stok (maksimal 4 angka desimal). Sesuaikan jumlah pembelian atau faktor konversi.',
            ]);
        }

        $baseUnitCost = BigDecimal::of($unitCost)->dividedBy($factor, 2, RoundingMode::HalfUp);

        try {
            return app(RecordStockMovement::class)->handle(
                branch: $branch,
                user: $user,
                inventoryItemId: (int) $item->getKey(),
                movementType: StockMovementType::Purchase,
                quantity: (string) $baseQuantity,
                notes: $data['notes'] ?? null,
                unitCost: (string) $baseUnitCost,
                supplierId: (int) ($data['supplier_id'] ?? 0),
                purchaseQuantity: $quantity,
                purchaseUnitId: (int) $item->purchase_unit_id,
                purchaseUnitNameSnapshot: $item->purchaseUnit->name,
                purchaseConversionFactor: (string) $item->purchase_unit_conversion_factor,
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
        return 'Pembelian stok berhasil dicatat';
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
