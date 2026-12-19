<?php

namespace App\Filament\Owner\Resources\StockMovements\Schemas;

use App\Filament\Forms\Components\IdrInput;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\Supplier;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;

class OwnerStockPurchaseForm
{
    public static function configure(Schema $schema): Schema
    {
        $tenantId = Auth::user()?->tenant_id;

        return $schema->components([
            Section::make('Informasi Pembelian Stok')
                ->description('Catat pembelian bahan atau produk dan tentukan lokasi stok diterima.')
                ->columns(2)
                ->schema([
                    Select::make('branch_id')
                        ->label('Lokasi Penerimaan')
                        ->options(fn (): array => Branch::query()
                            ->where('tenant_id', $tenantId)
                            ->where('is_active', true)
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->searchable()
                        ->preload()
                        ->required(),

                    Select::make('inventory_item_id')
                        ->label('Barang Inventori')
                        ->options(fn (): array => InventoryItem::query()
                            ->where('tenant_id', $tenantId)
                            ->with(['baseUnit', 'purchaseUnit'])
                            ->orderBy('name')
                            ->get()
                            ->mapWithKeys(fn (InventoryItem $item): array => [
                                $item->getKey() => $item->name.' ('.$item->sku.') — '.$item->purchaseUnit?->name.' (1 '.$item->purchaseUnit?->name.' = '.$item->purchase_unit_conversion_factor.' '.$item->baseUnit?->name.')',
                            ])
                            ->all())
                        ->searchable()
                        ->preload()
                        ->live()
                        ->required()
                        ->helperText(fn (Get $get): string => self::purchaseUnitHelp($get, $tenantId)),

                    Select::make('supplier_id')
                        ->label('Supplier')
                        ->options(fn (): array => Supplier::query()
                            ->where('tenant_id', $tenantId)
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->searchable()
                        ->preload()
                        ->required(),

                    TextInput::make('quantity')
                        ->label('Jumlah Pembelian')
                        ->numeric()
                        ->step(fn (Get $get): string => self::purchaseQuantityStep($get, $tenantId))
                        ->rule(fn (Get $get): string => 'decimal:0,'.self::purchaseQuantityDecimalPlaces($get, $tenantId))
                        ->minValue(0)
                        ->rule('gt:0')
                        ->required()
                        ->helperText('Masukkan jumlah sesuai satuan pembelian yang ditampilkan pada pilihan barang.'),

                    IdrInput::make('unit_cost')
                        ->label('Harga per Satuan Pembelian')
                        ->rule('numeric')
                        ->minValue(0)
                        ->default(0)
                        ->required()
                        ->helperText('Harga pembelian akan dikonversi dan disimpan sebagai biaya per satuan dasar.'),

                    Textarea::make('notes')
                        ->label('Catatan')
                        ->rows(3)
                        ->maxLength(2000)
                        ->columnSpanFull(),
                ]),
        ]);
    }

    private static function purchaseQuantityStep(Get $get, ?int $tenantId): string
    {
        $decimalPlaces = self::purchaseQuantityDecimalPlaces($get, $tenantId);

        return number_format(1 / (10 ** $decimalPlaces), $decimalPlaces, '.', '');
    }

    private static function purchaseQuantityDecimalPlaces(Get $get, ?int $tenantId): int
    {
        $decimalPlaces = InventoryItem::query()
            ->where('tenant_id', $tenantId)
            ->with('purchaseUnit')
            ->find($get('inventory_item_id'))
            ?->purchaseUnit
            ?->decimal_places;

        return $decimalPlaces === null ? 4 : min((int) $decimalPlaces, 4);
    }

    private static function purchaseUnitHelp(Get $get, ?int $tenantId): string
    {
        $item = InventoryItem::query()
            ->where('tenant_id', $tenantId)
            ->with(['baseUnit', 'purchaseUnit'])
            ->find($get('inventory_item_id'));

        if (! $item || ! $item->purchaseUnit || ! $item->baseUnit) {
            return 'Pilih barang untuk melihat satuan pembelian dan faktor konversinya.';
        }

        return 'Jumlah yang dimasukkan menggunakan '.$item->purchaseUnit->name.'. 1 '.$item->purchaseUnit->name.' = '.$item->purchase_unit_conversion_factor.' '.$item->baseUnit->name.'.';
    }
}
