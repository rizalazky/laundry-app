<?php

namespace App\Filament\Owner\Resources\EmployeeLoans;

use App\Models\EmployeeLoan;
use App\Filament\Owner\Resources\EmployeeLoans\Pages\ListEmployeeLoans;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class EmployeeLoanResource extends Resource
{
    protected static ?string $model = EmployeeLoan::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';
    protected static string|UnitEnum|null $navigationGroup = 'Karyawan & SDM';
    protected static ?int $navigationSort = 30;
    protected static ?string $navigationLabel = 'Kasbon Karyawan';
    protected static ?string $modelLabel = 'Kasbon Karyawan';
    protected static ?string $pluralModelLabel = 'Kasbon Karyawan';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null
            && $user->role === 'tenant_owner'
            && $user->is_active
            && $user->tenant_id !== null
            && $user->hasPermissionTo('staff.view');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id)
            ->with(['user', 'creator', 'fundingAccount', 'repayments.recorder', 'repayments.receivingAccount'])
            ->withCount('repayments');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return \App\Filament\App\Resources\EmployeeLoans\EmployeeLoanResource::table($table);
    }

    public static function getPages(): array
    {
        return ['index' => ListEmployeeLoans::route('/')];
    }
}
