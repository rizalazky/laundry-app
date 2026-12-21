<?php

namespace App\Filament\Owner\Resources\CapitalMovements;

use App\Filament\Forms\Components\IdrInput;
use App\Models\CapitalMovement;
use App\Actions\Accounting\AccountingAccountResolver;
use App\Models\ChartOfAccount;
use BackedEnum;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class CapitalMovementResource extends Resource
{
    protected static ?string $model = CapitalMovement::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';
    protected static string|UnitEnum|null $navigationGroup = 'Keuangan & Laporan';
    protected static ?int $navigationSort = 22;
    protected static ?string $navigationLabel = 'Setoran Modal & Prive';
    protected static ?string $modelLabel = 'Pergerakan Modal';
    protected static ?string $pluralModelLabel = 'Setoran Modal & Prive';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->role === 'tenant_owner' && $user->is_active
            && $user->tenant_id !== null && $user->hasPermissionTo('finance.view');
    }

    public static function canCreate(): bool
    {
        return static::canAccess() && (Auth::user()?->hasPermissionTo('finance.manage') ?? false);
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id)
            ->with(['account', 'creator'])
            ->orderByDesc('transacted_at');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Pergerakan Modal')->columns(2)->schema([
                Select::make('type')
                    ->label('Jenis Transaksi')
                    ->options([
                        CapitalMovement::TYPE_MODAL_IN => 'Setoran Modal',
                        CapitalMovement::TYPE_PRIVE_OUT => 'Pengambilan Prive',
                    ])
                    ->required(),
                Select::make('coa_id')
                    ->label('Sumber / Tujuan Dana')
                    ->options(fn (): array => ChartOfAccount::query()
                        ->where('tenant_id', Auth::user()?->tenant_id)
                        ->where('is_active', true)
                        ->where('is_group', false)
                        ->where('account_type', 'asset')
                        ->whereNull('branch_id')
                        ->where(function (Builder $query): void {
                            $query->where('code', '1000')
                                ->orWhereHas('bankAccounts', fn (Builder $bankQuery) => $bankQuery
                                    ->where('is_active', true));
                        })
                        ->orderBy('code')
                        ->get()
                        ->mapWithKeys(fn (ChartOfAccount $account): array => [
                            $account->id => $account->code.' — '.$account->name,
                        ])->all())
                    ->searchable()
                    ->required(),
                IdrInput::make('amount')->label('Nominal')->rule('numeric')->minValue(0.01)->step('0.01')->prefix('Rp')->required(),
                DateTimePicker::make('transacted_at')->label('Tanggal Transaksi')->default(now())->required(),
                Textarea::make('notes')->label('Catatan')->rows(3)->columnSpanFull()->maxLength(2000),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('transacted_at')->label('Tanggal')->dateTime('d M Y H:i')->sortable(),
            TextColumn::make('type')->label('Jenis')->badge()
                ->formatStateUsing(fn (string $state): string => $state === CapitalMovement::TYPE_MODAL_IN ? 'Setoran Modal' : 'Pengambilan Prive')
                ->color(fn (string $state): string => $state === CapitalMovement::TYPE_MODAL_IN ? 'success' : 'warning'),
            TextColumn::make('account.code')->label('Akun')->formatStateUsing(fn ($state, CapitalMovement $record): string => $state.' — '.$record->account?->name),
            TextColumn::make('amount')->label('Nominal')->money('IDR', locale: 'id', decimalPlaces: 2)->sortable(),
            TextColumn::make('notes')->label('Catatan')->placeholder('—')->limit(60),
            TextColumn::make('creator.name')->label('Dicatat Oleh')->placeholder('—'),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCapitalMovements::route('/'),
            'create' => Pages\CreateCapitalMovement::route('/create'),
        ];
    }
}
