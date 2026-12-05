<?php

namespace App\Filament\Owner\Resources\InventoryItems;

use App\Models\InventoryItem;
use App\Filament\Owner\Resources\InventoryItems\Pages\ListInventoryItems;
use App\Filament\Owner\Resources\InventoryItems\Pages\CreateInventoryItem;
use App\Filament\Owner\Resources\InventoryItems\Pages\EditInventoryItem;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class InventoryItemResource extends Resource
{
    protected static ?string $model = InventoryItem::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-archive-box';
    protected static string|UnitEnum|null $navigationGroup = 'Inventori & Distribusi';
    protected static ?int $navigationSort = 30;
    protected static ?string $navigationLabel = 'Barang Inventori';
    protected static ?string $modelLabel = 'Barang Inventori';
    protected static ?string $pluralModelLabel = 'Barang Inventori';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->role === 'tenant_owner'
            && $user->is_active && $user->tenant_id !== null
            && $user->hasPermissionTo('inventory.view');
    }

    public static function canCreate(): bool
    {
        return static::canAccess() && (Auth::user()?->hasPermissionTo('inventory.manage') ?? false);
    }

    public static function canEdit($record): bool
    {
        return static::canCreate() && (int) $record->tenant_id === (int) Auth::user()?->tenant_id;
    }

    public static function canDelete($record): bool
    {
        return static::canEdit($record)
            && ! $record->locationStocks()->where('quantity', '!=', 0)->exists()
            && ! $record->stockMovements()->exists()
            && ! $record->stockTransferItems()->exists()
            && ! $record->stockOpnameItems()->exists();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id)
            ->with(['baseUnit', 'purchaseUnit'])
            ->withSum('locationStocks as current_stock', 'quantity');
    }

    public static function form(Schema $schema): Schema
    {
        return \App\Filament\App\Resources\InventoryItems\Schemas\InventoryItemForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return \App\Filament\App\Resources\InventoryItems\Tables\InventoryItemsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInventoryItems::route('/'),
            'create' => CreateInventoryItem::route('/create'),
            'edit' => EditInventoryItem::route('/{record}/edit'),
        ];
    }
}
