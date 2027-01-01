<?php

namespace App\Filament\Owner\Resources\CommissionLogs;

use App\Filament\Owner\Resources\CommissionLogs\Pages\ListCommissionLogs;
use App\Models\CommissionLog;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class CommissionLogResource extends Resource
{
    protected static ?string $model = CommissionLog::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-receipt-percent';

    protected static string|UnitEnum|null $navigationGroup = 'Karyawan & SDM';

    protected static ?int $navigationSort = 35;

    protected static ?string $navigationLabel = 'Riwayat Komisi';

    protected static ?string $modelLabel = 'Riwayat Komisi';

    protected static ?string $pluralModelLabel = 'Riwayat Komisi';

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
            ->with(['employee', 'order.branch', 'service']);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('earned_at', 'desc')
            ->columns([
                TextColumn::make('employee.name')->label('Karyawan')->searchable()->sortable(),
                TextColumn::make('order.invoice_no')->label('No. Nota')->searchable(),
                TextColumn::make('order.branch.name')->label('Outlet')->sortable(),
                TextColumn::make('service.name')->label('Layanan')->placeholder('—'),
                TextColumn::make('amount')->label('Komisi')->money('IDR', locale: 'id', decimalPlaces: 2)->sortable(),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === CommissionLog::STATUS_CANCELLED
                        ? 'Dibatalkan (refund)'
                        : 'Diperoleh')
                    ->color(fn (?string $state): string => $state === CommissionLog::STATUS_CANCELLED ? 'danger' : 'success'),
                TextColumn::make('earned_at')->label('Diperoleh')->dateTime('d M Y H:i')->sortable(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListCommissionLogs::route('/')];
    }
}
