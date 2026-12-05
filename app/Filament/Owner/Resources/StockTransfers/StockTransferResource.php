<?php

namespace App\Filament\Owner\Resources\StockTransfers;

use App\Models\StockTransfer;
use App\Filament\Owner\Resources\StockTransfers\Pages\ListStockTransfers;
use App\Filament\Owner\Resources\StockTransfers\Pages\CreateStockTransfer;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class StockTransferResource extends Resource
{
    protected static ?string $model = StockTransfer::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-truck';
    protected static string|UnitEnum|null $navigationGroup = 'Inventori & Distribusi';
    protected static ?int $navigationSort = 50;
    protected static ?string $navigationLabel = 'Distribusi & Retur Stok';
    protected static ?string $modelLabel = 'Distribusi & Retur Stok';
    protected static ?string $pluralModelLabel = 'Distribusi & Retur Stok';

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
            ->with(['sourceBranch', 'destinationBranch', 'requestedBy']);
    }

    public static function form(Schema $schema): Schema
    {
        return \App\Filament\App\Resources\StockTransfers\Schemas\StockTransferForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return \App\Filament\App\Resources\StockTransfers\Tables\StockTransfersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockTransfers::route('/'),
            'create' => CreateStockTransfer::route('/create'),
        ];
    }
}
