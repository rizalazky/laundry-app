<?php

namespace App\Actions\Inventory;

use App\Actions\Accounting\AccountingAccountResolver;
use App\Actions\Accounting\CreateJournal;
use App\Enums\StockMovementType;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Math\Exception\RoundingNecessaryException;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordStockPurchase
{
    public const PAYMENT_CASH = 'cash';

    public const PAYMENT_BANK = 'bank';

    public const PAYMENT_PAYABLE = 'payable';

    /**
     * Record a stock purchase and its balanced GL journal atomically.
     *
     * @throws ValidationException
     */
    public function handle(
        Branch $branch,
        User $user,
        int $inventoryItemId,
        int $supplierId,
        string|int|float $purchaseQuantity,
        string|int|float $purchaseUnitCost,
        string $paymentSourceType,
        ?int $bankAccountId = null,
        ?string $notes = null,
    ): StockMovement {
        $quantityString = trim((string) $purchaseQuantity);
        $unitCostString = trim((string) $purchaseUnitCost);

        if (! preg_match('/^\d+(?:\.\d+)?$/D', $quantityString) || BigDecimal::of($quantityString)->isLessThanOrEqualTo(0)) {
            throw ValidationException::withMessages([
                'quantity' => 'Jumlah pembelian harus berupa angka positif.',
            ]);
        }

        if (! preg_match('/^\d+(?:\.\d{1,2})?$/D', $unitCostString) || BigDecimal::of($unitCostString)->isLessThanOrEqualTo(0)) {
            throw ValidationException::withMessages([
                'unit_cost' => 'Harga pembelian per satuan harus lebih besar dari nol dan maksimal dua desimal.',
            ]);
        }

        if (! in_array($paymentSourceType, [self::PAYMENT_CASH, self::PAYMENT_BANK, self::PAYMENT_PAYABLE], true)) {
            throw ValidationException::withMessages([
                'payment_source_type' => 'Metode pembayaran pembelian stok tidak valid.',
            ]);
        }

        if (($paymentSourceType === self::PAYMENT_BANK) !== ($bankAccountId !== null)) {
            throw ValidationException::withMessages([
                'bank_account_id' => 'Pilih rekening bank hanya jika pembayaran menggunakan bank.',
            ]);
        }

        $branch = app(InventoryActionAuthorization::class)->authorizeBranch($user, $branch, 'stock.manage');

        $item = InventoryItem::withoutGlobalScope('tenant')
            ->where('tenant_id', $branch->tenant_id)
            ->whereNull('deleted_at')
            ->with(['baseUnit', 'purchaseUnit'])
            ->find($inventoryItemId);

        if ($item === null || $item->baseUnit === null || $item->purchaseUnit === null) {
            throw ValidationException::withMessages([
                'inventory_item_id' => 'Barang inventori tidak ditemukan atau belum memiliki satuan pembelian dan satuan dasar.',
            ]);
        }

        $factor = BigDecimal::of((string) $item->purchase_unit_conversion_factor);

        if ($factor->isLessThanOrEqualTo(0)) {
            throw ValidationException::withMessages([
                'inventory_item_id' => 'Faktor konversi satuan pembelian harus lebih besar dari nol.',
            ]);
        }

        try {
            $baseQuantity = BigDecimal::of($quantityString)
                ->multipliedBy($factor)
                ->toScale(4);
        } catch (RoundingNecessaryException) {
            throw ValidationException::withMessages([
                'quantity' => 'Hasil konversi melebihi presisi stok (maksimal 4 angka desimal). Sesuaikan jumlah pembelian atau faktor konversi.',
            ]);
        }

        $baseUnitCost = BigDecimal::of($unitCostString)
            ->dividedBy($factor, 2, RoundingMode::HalfUp);
        $purchaseTotalCost = BigDecimal::of($quantityString)
            ->multipliedBy(BigDecimal::of($unitCostString))
            ->toScale(2, RoundingMode::HalfUp);

        if ($purchaseTotalCost->isLessThanOrEqualTo(0)) {
            throw ValidationException::withMessages([
                'unit_cost' => 'Total nilai pembelian harus minimal Rp 0,01.',
            ]);
        }

        try {
            return DB::transaction(function () use (
                $branch,
                $user,
                $item,
                $supplierId,
                $quantityString,
                $factor,
                $baseQuantity,
                $baseUnitCost,
                $purchaseTotalCost,
                $paymentSourceType,
                $bankAccountId,
                $notes,
            ): StockMovement {
                $accountResolver = app(AccountingAccountResolver::class);
                $inventoryAccount = $accountResolver->system((int) $branch->tenant_id, 'inventory');

                $creditAccount = match ($paymentSourceType) {
                    self::PAYMENT_CASH => $accountResolver->cash((int) $branch->tenant_id, (int) $branch->getKey()),
                    self::PAYMENT_BANK => $this->resolveBankAccount(
                        $accountResolver,
                        (int) $branch->tenant_id,
                        (int) $bankAccountId,
                    ),
                    self::PAYMENT_PAYABLE => $accountResolver->system((int) $branch->tenant_id, 'trade_payable'),
                };

                $movement = app(RecordStockMovement::class)->handle(
                    branch: $branch,
                    user: $user,
                    inventoryItemId: (int) $item->getKey(),
                    movementType: StockMovementType::Purchase,
                    quantity: (string) $baseQuantity,
                    notes: $notes,
                    unitCost: (string) $baseUnitCost,
                    supplierId: $supplierId,
                    purchaseQuantity: $quantityString,
                    purchaseUnitId: (int) $item->purchase_unit_id,
                    purchaseUnitNameSnapshot: $item->purchaseUnit->name,
                    purchaseConversionFactor: (string) $factor,
                );

                StockMovement::withoutGlobalScope('tenant')
                    ->whereKey($movement->getKey())
                    ->update([
                        'payment_source_type' => $paymentSourceType,
                        'bank_account_id' => $bankAccountId,
                        'purchase_total_cost' => (string) $purchaseTotalCost,
                    ]);

                app(CreateJournal::class)->handle(
                    tenantId: (int) $branch->tenant_id,
                    branchId: (int) $branch->getKey(),
                    journalDate: $movement->created_at,
                    referenceType: 'stock_purchase',
                    referenceId: (int) $movement->getKey(),
                    description: 'Pembelian stok '.$item->name.' dari '.($movement->supplier_name_snapshot ?? 'supplier'),
                    entries: [
                        [
                            'account_code' => $inventoryAccount->code,
                            'debit' => (string) $purchaseTotalCost,
                            'credit' => '0.00',
                        ],
                        [
                            'account_code' => $creditAccount->code,
                            'debit' => '0.00',
                            'credit' => (string) $purchaseTotalCost,
                        ],
                    ],
                    createdBy: (int) $user->getKey(),
                );

                return $movement->refresh();
            });
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                $paymentSourceType === self::PAYMENT_BANK ? 'bank_account_id' : 'payment_source_type' => $exception->getMessage(),
            ]);
        }
    }

    private function resolveBankAccount(
        AccountingAccountResolver $accountResolver,
        int $tenantId,
        int $bankAccountId,
    ): \App\Models\ChartOfAccount {
        $bankAccount = BankAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->find($bankAccountId);

        if ($bankAccount === null) {
            throw new DomainException('Rekening bank tidak ditemukan, nonaktif, atau bukan milik tenant ini.');
        }

        return $accountResolver->bankAccount($tenantId, (int) $bankAccount->coa_id);
    }
}
