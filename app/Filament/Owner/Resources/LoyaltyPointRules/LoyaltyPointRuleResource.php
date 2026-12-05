<?php

namespace App\Filament\Owner\Resources\LoyaltyPointRules;

use App\Filament\App\Resources\LoyaltyPointRules\Schemas\LoyaltyPointRuleForm;
use App\Filament\Owner\Resources\LoyaltyPointRules\Pages\CreateLoyaltyPointRule;
use App\Filament\Owner\Resources\LoyaltyPointRules\Pages\EditLoyaltyPointRule;
use App\Filament\Owner\Resources\LoyaltyPointRules\Pages\ListLoyaltyPointRules;
use App\Models\LoyaltyPointRule;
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

class LoyaltyPointRuleResource extends Resource
{
    protected static ?string $model = LoyaltyPointRule::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-star';
    protected static string|UnitEnum|null $navigationGroup = 'Pelanggan & CRM';
    protected static ?int $navigationSort = 32;
    protected static ?string $recordTitleAttribute = 'name';
    protected static ?string $navigationLabel = 'Aturan Poin';
    protected static ?string $modelLabel = 'Aturan Poin';
    protected static ?string $pluralModelLabel = 'Aturan Poin';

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
        return static::canEdit($record) && ! $record->pointLogs()->exists();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id)
            ->with(['branch', 'memberTier']);
    }

    public static function form(Schema $schema): Schema
    {
        return LoyaltyPointRuleForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('Program')->searchable()->sortable(),
            TextColumn::make('branch.name')->label('Outlet')->sortable(),
            TextColumn::make('target_type')->label('Target')->formatStateUsing(fn (string $state, LoyaltyPointRule $record): string => match ($state) {
                LoyaltyPointRule::TARGET_ALL_CUSTOMERS => 'Semua Konsumen',
                LoyaltyPointRule::TARGET_ALL_MEMBERS => 'Semua Member',
                LoyaltyPointRule::TARGET_MEMBER_TIER => 'Member '.$record->memberTier?->name,
                default => $state,
            }),
            TextColumn::make('amount_step')->label('Kelipatan')->money('IDR'),
            TextColumn::make('points_per_step')->label('Poin')->suffix(' poin'),
            TextColumn::make('starts_at')->label('Mulai')->dateTime('d/m/Y H:i'),
            TextColumn::make('ends_at')->label('Berakhir')->dateTime('d/m/Y H:i'),
            IconColumn::make('is_active')->label('Aktif')->boolean(),
        ])->recordActions([
            EditAction::make()->visible(fn (LoyaltyPointRule $record): bool => static::canEdit($record)),
            DeleteAction::make()->visible(fn (LoyaltyPointRule $record): bool => static::canDelete($record)),
        ])->defaultSort('starts_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLoyaltyPointRules::route('/'),
            'create' => CreateLoyaltyPointRule::route('/create'),
            'edit' => EditLoyaltyPointRule::route('/{record}/edit'),
        ];
    }
}
