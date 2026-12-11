<?php

namespace App\Filament\Owner\Resources\Payrolls;

use App\Models\Payroll;
use App\Filament\Owner\Resources\Payrolls\Pages\ListPayrolls;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class PayrollResource extends Resource
{
    protected static ?string $model = Payroll::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';
    protected static string|UnitEnum|null $navigationGroup = 'Karyawan & SDM';
    protected static ?int $navigationSort = 40;
    protected static ?string $navigationLabel = 'Penggajian';
    protected static ?string $modelLabel = 'Payroll';
    protected static ?string $pluralModelLabel = 'Payroll';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null
            && $user->role === 'tenant_owner'
            && $user->is_active
            && $user->tenant_id !== null
            && $user->hasPermissionTo('payroll.view');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id)
            ->with(['employee', 'creator', 'paymentAccount', 'loanRepayments']);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return \App\Filament\App\Resources\Payrolls\PayrollResource::table($table);
    }

    public static function getPages(): array
    {
        return ['index' => ListPayrolls::route('/')];
    }
}
