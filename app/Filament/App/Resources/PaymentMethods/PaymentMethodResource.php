<?php

namespace App\Filament\App\Resources\PaymentMethods;

use App\Enums\PaymentMethod as PaymentMethodCategory;
use App\Filament\App\Resources\PaymentMethods\Pages\CreatePaymentMethod;
use App\Filament\App\Resources\PaymentMethods\Pages\EditPaymentMethod;
use App\Filament\App\Resources\PaymentMethods\Pages\ListPaymentMethods;
use App\Models\Branch;
use App\Models\TenantPaymentMethod;
use App\Models\User;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class PaymentMethodResource extends Resource
{
    protected static ?string $model = TenantPaymentMethod::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';
    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan';
    protected static ?int $navigationSort = 30;
    protected static ?string $navigationLabel = 'Metode Pembayaran';
    protected static ?string $modelLabel = 'Metode Pembayaran';
    protected static ?string $pluralModelLabel = 'Metode Pembayaran';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && $user->is_active
            && $user->role === 'tenant_owner'
            && $user->tenant_id !== null;
    }

    public static function canCreate(): bool
    {
        return static::canAccess();
    }

    public static function canEdit($record): bool
    {
        return static::canAccess()
            && (int) $record->tenant_id === (int) Auth::user()?->tenant_id;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', Auth::user()?->tenant_id)
            ->orderBy('is_builtin', 'desc')
            ->orderBy('name');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Informasi Metode')
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->label('Nama Metode')
                        ->required()
                        ->maxLength(100),

                    Select::make('category')
                        ->label('Kategori')
                        ->options(collect(PaymentMethodCategory::cases())
                            ->mapWithKeys(fn (PaymentMethodCategory $category): array => [
                                $category->value => $category->label(),
                            ])->all())
                        ->required()
                        ->native(false)
                        ->disabled(fn (?TenantPaymentMethod $record): bool => $record?->is_builtin ?? false),

                    Select::make('processing_type')\n                        ->label('Jenis Pemrosesan')\n                        ->options(['manual' => 'Manual', 'gateway' => 'Payment Gateway (Midtrans Snap)'])\n                        ->default('manual')\n                        ->required()\n                        ->native(false)\n                        ->helperText('Gunakan Payment Gateway untuk metode Pembayaran Online (Midtrans).'),

                    Textarea::make('instructions')
                        ->label('Instruksi Pembayaran')
                        ->rows(3)
                        ->maxLength(2000)
                        ->columnSpanFull(),

                    TextInput::make('bank_name')
                        ->label('Nama Bank')
                        ->maxLength(100)
                        ->required(fn (Get $get): bool => $get('category') === PaymentMethodCategory::Transfer->value)
                        ->visible(fn (Get $get): bool => $get('category') === PaymentMethodCategory::Transfer->value),

                    TextInput::make('account_number')
                        ->label('Nomor Rekening')
                        ->maxLength(100)
                        ->required(fn (Get $get): bool => $get('category') === PaymentMethodCategory::Transfer->value)
                        ->visible(fn (Get $get): bool => $get('category') === PaymentMethodCategory::Transfer->value),

                    TextInput::make('account_holder')
                        ->label('Atas Nama')
                        ->maxLength(100)
                        ->required(fn (Get $get): bool => $get('category') === PaymentMethodCategory::Transfer->value)
                        ->visible(fn (Get $get): bool => $get('category') === PaymentMethodCategory::Transfer->value),
                ]),

            Section::make('Ketersediaan Outlet')
                ->columns(2)
                ->schema([
                    Toggle::make('available_to_all_branches')
                        ->label('Tersedia di semua outlet')
                        ->default(true)
                        ->live()
                        ->required(),

                    Select::make('branch_ids')
                        ->label('Outlet yang diizinkan')
                        ->multiple()
                        ->searchable()
                        ->preload()
                        ->options(fn (): array => Branch::query()
                            ->withoutGlobalScope('tenant')
                            ->where('tenant_id', Auth::user()?->tenant_id)
                            ->where('is_workshop', false)
                            ->where('is_active', true)
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->visible(fn (Get $get): bool => ! $get('available_to_all_branches'))
                        ->required(fn (Get $get): bool => ! $get('available_to_all_branches'))
                        ->dehydrated(),

                    Toggle::make('is_active')
                        ->label('Metode Aktif')
                        ->default(true)
                        ->required(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Metode')->searchable()->sortable(),
                TextColumn::make('category')->label('Kategori')
                    ->formatStateUsing(fn (PaymentMethodCategory $state): string => $state->label()),
                TextColumn::make('processing_type')->label('Pemrosesan')
                    ->formatStateUsing(fn (string $state): string => $state === 'gateway' ? 'Payment Gateway' : 'Manual'),
                TextColumn::make('available_to_all_branches')->label('Outlet')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Semua outlet' : 'Outlet tertentu')
                    ->color(fn (bool $state): string => $state ? 'success' : 'info'),
                TextColumn::make('is_builtin')->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Bawaan' : 'Custom')
                    ->color(fn (bool $state): string => $state ? 'gray' : 'info'),
                TextColumn::make('is_active')->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Aktif' : 'Nonaktif')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPaymentMethods::route('/'),
            'create' => CreatePaymentMethod::route('/create'),
            'edit' => EditPaymentMethod::route('/{record}/edit'),
        ];
    }
}
