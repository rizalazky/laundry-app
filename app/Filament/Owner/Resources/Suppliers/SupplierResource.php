<?php

namespace App\Filament\Owner\Resources\Suppliers;

use App\Models\Supplier;
use App\Filament\Owner\Resources\Suppliers\Pages\ListSuppliers;
use App\Filament\Owner\Resources\Suppliers\Pages\CreateSupplier;
use App\Filament\Owner\Resources\Suppliers\Pages\EditSupplier;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class SupplierResource extends Resource
{
    protected static ?string $model = Supplier::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-truck';
    protected static string|UnitEnum|null $navigationGroup = 'Inventori & Distribusi';
    protected static ?int $navigationSort = 10;
    protected static ?string $navigationLabel = 'Supplier';
    protected static ?string $modelLabel = 'Supplier';
    protected static ?string $pluralModelLabel = 'Supplier';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->role === 'tenant_owner'
            && $user->is_active && $user->tenant_id !== null
            && $user->hasPermissionTo('suppliers.view');
    }

    public static function canCreate(): bool
    {
        return static::canAccess() && (Auth::user()?->hasPermissionTo('suppliers.manage') ?? false);
    }

    public static function canEdit($record): bool
    {
        return static::canCreate() && (int) $record->tenant_id === (int) Auth::user()?->tenant_id;
    }

    public static function canDelete($record): bool
    {
        return static::canEdit($record)
            && ! $record->stockMovements()->exists();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id);
    }

    public static function form(Schema $schema): Schema
    {
        return \App\Filament\App\Resources\Suppliers\Schemas\SupplierForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return \App\Filament\App\Resources\Suppliers\Tables\SuppliersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSuppliers::route('/'),
            'create' => CreateSupplier::route('/create'),
            'edit' => EditSupplier::route('/{record}/edit'),
        ];
    }
}
