<?php

namespace App\Filament\Owner\Resources\StockMovements;

use App\Filament\Owner\Resources\StockMovements\Pages\CreateStockPurchase;
use App\Filament\Owner\Resources\StockMovements\Pages\ListStockMovements;
use App\Filament\Owner\Resources\StockMovements\Schemas\OwnerStockPurchaseForm;
use App\Models\StockMovement;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class StockMovementResource extends Resource
{
    protected static ?string $model = StockMovement::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';
    protected static string|UnitEnum|null $navigationGroup = 'Inventori & Distribusi';
    protected static ?int $navigationSort = 40;
    protected static ?string $navigationLabel = 'Riwayat Mutasi Stok';
    protected static ?string $modelLabel = 'Riwayat Mutasi Stok';
    protected static ?string $pluralModelLabel = 'Riwayat Mutasi Stok';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->role === 'tenant_owner'
            && $user->is_active && $user->tenant_id !== null
            && $user->hasPermissionTo('stock.view');
    }

    public static function canCreate(): bool
    {
        return static::canAccess() && (Auth::user()?->hasPermissionTo('stock.manage') ?? false);
    }

    public static function canEdit($record): bool
    {
        return static::canCreate() && (int) $record->tenant_id === (int) Auth::user()?->tenant_id;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id)
            ->with(['branch', 'inventoryItem.baseUnit', 'supplier', 'bankAccount', 'createdBy']);
    }

    public static function form(Schema $schema): Schema
    {
        return OwnerStockPurchaseForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return \App\Filament\App\Resources\StockMovements\Tables\StockMovementsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockMovements::route('/'),
            'create' => CreateStockPurchase::route('/create'),
        ];
    }
}
