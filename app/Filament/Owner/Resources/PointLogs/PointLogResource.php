<?php

namespace App\Filament\Owner\Resources\PointLogs;

use App\Filament\Owner\Resources\PointLogs\Pages\ListPointLogs;
use App\Models\PointLog;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class PointLogResource extends Resource
{
    protected static ?string $model = PointLog::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static string|UnitEnum|null $navigationGroup = 'Pelanggan & CRM';

    protected static ?int $navigationSort = 34;

    protected static ?string $navigationLabel = 'Riwayat Poin';

    protected static ?string $modelLabel = 'Riwayat Poin';

    protected static ?string $pluralModelLabel = 'Riwayat Poin';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->role === 'tenant_owner' && $user->is_active
            && $user->tenant_id !== null && $user->hasPermissionTo('loyalty.view');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('tenant_id', Auth::user()?->tenant_id)->with('customer');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')->columns([
            TextColumn::make('created_at')->label('Tanggal')->dateTime('d M Y H:i')->sortable(),
            TextColumn::make('customer.name')->label('Pelanggan')->searchable()->sortable(),
            TextColumn::make('type')->label('Jenis')->badge()->formatStateUsing(fn (string $state): string => match ($state) {
                PointLog::TYPE_EARN => 'Poin Masuk',
                PointLog::TYPE_REDEEM => 'Penukaran',
                PointLog::TYPE_EXPIRED => 'Kedaluwarsa',
                PointLog::TYPE_REVERSAL => 'Penarikan Refund',
                default => $state,
            }),
            TextColumn::make('points')->label('Poin')->numeric(),
            TextColumn::make('description')->label('Keterangan')->wrap(),
            TextColumn::make('expires_at')->label('Kedaluwarsa')->dateTime('d M Y')->placeholder('—'),
        ])->filters([
            SelectFilter::make('type')->label('Jenis')->options([
                PointLog::TYPE_EARN => 'Poin Masuk',
                PointLog::TYPE_REDEEM => 'Penukaran',
                PointLog::TYPE_EXPIRED => 'Kedaluwarsa',
                PointLog::TYPE_REVERSAL => 'Penarikan Refund',
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListPointLogs::route('/')];
    }
}
