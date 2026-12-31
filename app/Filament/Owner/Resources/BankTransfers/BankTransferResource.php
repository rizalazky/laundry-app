<?php

namespace App\Filament\Owner\Resources\BankTransfers;

use App\Filament\Forms\Components\IdrInput;
use App\Models\BankAccount;
use App\Models\BankTransfer;
use App\Models\Branch;
use BackedEnum;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use App\Support\MoneyFormatter;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class BankTransferResource extends Resource
{
    protected static ?string $model = BankTransfer::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';
    protected static string|UnitEnum|null $navigationGroup = 'Keuangan & Laporan';
    protected static ?int $navigationSort = 12;
    protected static ?string $navigationLabel = 'Transfer Antar Bank';
    protected static ?string $modelLabel = 'Transfer Bank';
    protected static ?string $pluralModelLabel = 'Transfer Antar Bank';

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

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id)
            ->with(['branch', 'sourceBank', 'destinationBank', 'creator'])
            ->latest('transferred_at');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Detail Transfer')
                ->description('Pindahkan saldo antar rekening milik perusahaan. Jurnal debit-kredit akan dibuat otomatis.')
                ->columns(2)
                ->schema([
                    Select::make('source_bank_id')
                        ->label('Rekening Sumber')
                        ->options(fn (): array => BankAccount::query()
                            ->where('is_active', true)
                            ->with('account')
                            ->orderBy('bank_name')
                            ->get()
                            ->mapWithKeys(fn (BankAccount $bank): array => [
                                $bank->getKey() => $bank->bank_name.' — '.$bank->account_number.' (Saldo tercatat Rp '.MoneyFormatter::format($bank->ledgerBalance()).')',
                            ])->all())
                        ->searchable()
                        ->required()
                        ->live(),
                    Select::make('destination_bank_id')
                        ->label('Rekening Tujuan')
                        ->options(fn (): array => BankAccount::query()
                            ->where('is_active', true)
                            ->with('account')
                            ->orderBy('bank_name')
                            ->get()
                            ->mapWithKeys(fn (BankAccount $bank): array => [
                                $bank->getKey() => $bank->bank_name.' — '.$bank->account_number.' (Saldo tercatat Rp '.MoneyFormatter::format($bank->ledgerBalance()).')',
                            ])->all())
                        ->searchable()
                        ->different('source_bank_id')
                        ->required(),
                    Select::make('branch_id')
                        ->label('Cabang (Opsional)')
                        ->helperText('Kosongkan jika transfer merupakan aktivitas keuangan tingkat perusahaan.')
                        ->options(fn (): array => Branch::query()
                            ->where('tenant_id', Auth::user()?->tenant_id)
                            ->where('is_active', true)
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->searchable()
                        ->nullable(),
                    IdrInput::make('amount')
                        ->label('Nominal Transfer')
                        ->rule('numeric')
                        ->minValue(0.01)
                        ->step('0.01')
                        ->prefix('Rp')
                        ->live(onBlur: true)
                        ->required(),
                    Placeholder::make('negative_balance_warning')
                        ->label('Peringatan Saldo')
                        ->content(function (Get $get): ?string {
                            $sourceId = $get('source_bank_id');
                            $amount = self::parseAmount($get('amount'));

                            if (! $sourceId || $amount === null || $amount <= 0) {
                                return null;
                            }

                            $source = BankAccount::query()->find($sourceId);

                            if ($source === null) {
                                return null;
                            }

                            $balance = (float) $source->ledgerBalance();
                            $resulting = $balance - $amount;

                            if ($resulting >= 0) {
                                return 'Saldo tercatat rekening sumber: Rp '.MoneyFormatter::format($balance)
                                    .'. Setelah transfer: Rp '.MoneyFormatter::format($resulting).'.';
                            }

                            return 'Peringatan: nominal melebihi saldo tercatat rekening sumber (Rp '
                                .MoneyFormatter::format($balance).'), saldo tercatat akan menjadi negatif: -Rp '
                                .MoneyFormatter::format(abs($resulting))
                                .'. Transfer tetap dapat disimpan bila pencatatan memang belum lengkap (mis. saldo awal belum dimasukkan).';
                        })
                        ->visible(fn (Get $get): bool => filled($get('source_bank_id')) && (self::parseAmount($get('amount')) ?? 0) > 0)
                        ->columnSpanFull(),
                    TextInput::make('reference_number')
                        ->label('Nomor Referensi / Bukti Transfer')
                        ->helperText('Wajib diisi untuk mencegah pencatatan transfer ganda.')
                        ->maxLength(100)
                        ->required(),
                    DateTimePicker::make('transferred_at')
                        ->label('Tanggal Transfer')
                        ->default(now())
                        ->required(),
                ]),
        ]);
    }

    private static function parseAmount(mixed $amount): ?float
    {
        if (is_int($amount) || is_float($amount)) {
            return (float) $amount;
        }

        if (! is_string($amount) || trim($amount) === '') {
            return null;
        }

        // The masked IdrInput state uses Indonesian formatting ("2.000"),
        // which is_numeric() would misread as the decimal 2. Normalize the
        // thousand/decimal separators before the numeric check, mirroring
        // IdrInput::normalizeLocalizedValue().
        $value = trim($amount);

        if (str_contains($value, ',')) {
            $value = str_replace(',', '.', str_replace('.', '', $value));
        } elseif (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $value) === 1) {
            $value = str_replace('.', '', $value);
        }

        return is_numeric($value) ? (float) $value : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('transferred_at')->label('Tanggal')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('branch.name')->label('Cabang')->placeholder('Perusahaan')->sortable(),
                TextColumn::make('sourceBank.bank_name')->label('Dari Bank'),
                TextColumn::make('sourceBank.account_number')->label('Rekening Sumber'),
                TextColumn::make('destinationBank.bank_name')->label('Ke Bank'),
                TextColumn::make('destinationBank.account_number')->label('Rekening Tujuan'),
                TextColumn::make('amount')->label('Nominal')->money('IDR', locale: 'id', decimalPlaces: 2)->sortable(),
                TextColumn::make('reference_number')->label('Referensi')->searchable(),
                TextColumn::make('creator.name')->label('Dicatat Oleh')->placeholder('System'),
            ])
            ->filters([
                SelectFilter::make('branch_id')
                    ->label('Cabang')
                    ->options(fn (): array => Branch::query()
                        ->where('tenant_id', Auth::user()?->tenant_id)
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->placeholder('Semua cabang / perusahaan'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBankTransfers::route('/'),
            'create' => Pages\CreateBankTransfer::route('/create'),
        ];
    }
}
