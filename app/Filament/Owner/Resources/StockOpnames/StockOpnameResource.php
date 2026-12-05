<?php

namespace App\Filament\Owner\Resources\StockOpnames;

use App\Models\StockOpname;
use App\Filament\Owner\Resources\StockOpnames\Pages\ListStockOpnames;
use App\Filament\Owner\Resources\StockOpnames\Pages\CreateStockOpname;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class StockOpnameResource extends Resource
{
    protected static ?string $model = StockOpname::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';
    protected static string|UnitEnum|null $navigationGroup = 'Inventori & Distribusi';
    protected static ?int $navigationSort = 60;
    protected static ?string $navigationLabel = 'Stok Opname';
    protected static ?string $modelLabel = 'Stok Opname';
    protected static ?string $pluralModelLabel = 'Stok Opname';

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
            ->with(['branch', 'createdBy', 'finalizedBy']);
    }

    public static function form(Schema $schema): Schema
    {
        return \App\Filament\App\Resources\StockOpnames\Schemas\StockOpnameForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return \App\Filament\App\Resources\StockOpnames\Tables\StockOpnamesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockOpnames::route('/'),
            'create' => CreateStockOpname::route('/create'),
        ];
    }
}
