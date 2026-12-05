<?php

namespace App\Filament\Owner\Resources\Customers;

use App\Filament\App\Resources\Customers\Schemas\CustomerForm;
use App\Filament\App\Resources\Customers\Tables\CustomersTable;
use App\Filament\Owner\Resources\Customers\Pages\CreateCustomer;
use App\Filament\Owner\Resources\Customers\Pages\EditCustomer;
use App\Filament\Owner\Resources\Customers\Pages\ListCustomers;
use App\Filament\Owner\Resources\Customers\RelationManagers\OrdersRelationManager;
use App\Models\Customer;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected static string|UnitEnum|null $navigationGroup = 'Pelanggan & CRM';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $navigationLabel = 'Daftar Pelanggan';

    protected static ?string $modelLabel = 'Pelanggan';

    protected static ?string $pluralModelLabel = 'Pelanggan';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null
            && $user->role === 'tenant_owner'
            && $user->is_active
            && $user->tenant_id !== null
            && $user->hasPermissionTo('customers.view');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id);
    }

    public static function form(Schema $schema): Schema
    {
        return CustomerForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CustomersTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            OrdersRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomers::route('/'),
            'create' => CreateCustomer::route('/create'),
            'edit' => EditCustomer::route('/{record}/edit'),
        ];
    }
}
