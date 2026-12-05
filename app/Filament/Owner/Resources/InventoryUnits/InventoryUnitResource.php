<?php

namespace App\Filament\Owner\Resources\InventoryUnits;

use App\Models\InventoryUnit;
use App\Filament\Owner\Resources\InventoryUnits\Pages\ListInventoryUnits;
use App\Filament\Owner\Resources\InventoryUnits\Pages\CreateInventoryUnit;
use App\Filament\Owner\Resources\InventoryUnits\Pages\EditInventoryUnit;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class InventoryUnitResource extends Resource
{
    protected static ?string $model = InventoryUnit::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-scale';
    protected static string|UnitEnum|null $navigationGroup = 'Inventori & Distribusi';
    protected static ?int $navigationSort = 20;
    protected static ?string $navigationLabel = 'Satuan Inventori';
    protected static ?string $modelLabel = 'Satuan Inventori';
    protected static ?string $pluralModelLabel = 'Satuan Inventori';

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

    

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id);
    }

    public static function form(Schema $schema): Schema
    {
        return \App\Filament\App\Resources\InventoryUnits\Schemas\InventoryUnitForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return \App\Filament\App\Resources\InventoryUnits\Tables\InventoryUnitsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInventoryUnits::route('/'),
            'create' => CreateInventoryUnit::route('/create'),
            'edit' => EditInventoryUnit::route('/{record}/edit'),
        ];
    }
}
