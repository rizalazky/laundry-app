<?php

namespace App\Filament\Owner\Resources\PointRewards;

use App\Filament\App\Resources\PointRewards\Schemas\PointRewardForm;
use App\Filament\Owner\Resources\PointRewards\Pages\CreatePointReward;
use App\Filament\Owner\Resources\PointRewards\Pages\EditPointReward;
use App\Filament\Owner\Resources\PointRewards\Pages\ListPointRewards;
use App\Models\PointReward;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class PointRewardResource extends Resource
{
    protected static ?string $model = PointReward::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-gift';
    protected static string|UnitEnum|null $navigationGroup = 'Pelanggan & CRM';
    protected static ?int $navigationSort = 33;
    protected static ?string $recordTitleAttribute = 'reward_name';
    protected static ?string $navigationLabel = 'Hadiah Poin';
    protected static ?string $modelLabel = 'Hadiah Poin';
    protected static ?string $pluralModelLabel = 'Hadiah Poin';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->role === 'tenant_owner' && $user->is_active
            && $user->tenant_id !== null && $user->hasPermissionTo('loyalty.view');
    }

    public static function canCreate(): bool
    {
        return static::canAccess() && (Auth::user()?->hasPermissionTo('loyalty.manage') ?? false);
    }

    public static function canEdit($record): bool
    {
        return static::canCreate() && (int) $record->tenant_id === (int) Auth::user()?->tenant_id;
    }

    public static function canDelete($record): bool
    {
        return static::canEdit($record);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('tenant_id', Auth::user()?->tenant_id);
    }

    public static function form(Schema $schema): Schema
    {
        return PointRewardForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('reward_name')->label('Nama Hadiah')->searchable()->sortable(),
            TextColumn::make('points_required')->label('Poin Dibutuhkan')->numeric()->sortable(),
            TextColumn::make('discount_amount')->label('Voucher Tukar Poin')
                ->formatStateUsing(fn ($state): string => (float) $state > 0 ? 'Rp '.number_format((float) $state, 0, ',', '.') : 'Hadiah barang'),
            TextColumn::make('stock')->label('Stok')->placeholder('Tanpa batas'),
            IconColumn::make('is_active')->label('Aktif')->boolean(),
        ])->recordActions([
            EditAction::make()->visible(fn (PointReward $record): bool => static::canEdit($record)),
            DeleteAction::make()->visible(fn (PointReward $record): bool => static::canDelete($record)),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPointRewards::route('/'),
            'create' => CreatePointReward::route('/create'),
            'edit' => EditPointReward::route('/{record}/edit'),
        ];
    }
}
