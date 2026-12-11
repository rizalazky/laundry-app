<?php

namespace App\Filament\App\Pages;

use App\Filament\Forms\Components\IdrInput;
use App\Actions\Accounting\CreateJournal;
use App\Models\Branch;
use App\Models\ChartOfAccount;
use App\Models\User;
use App\Filament\Concerns\HasSubscriptionReadOnlyState;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use DomainException;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use UnitEnum;
use BackedEnum;

class ManualJournal extends Page implements HasSchemas
{
    use HasSubscriptionReadOnlyState;
    use InteractsWithSchemas;

    protected string $view = 'filament.app.pages.manual-journal';

    protected static ?string $slug = 'jurnal-manual';

    protected static ?string $title = 'Entry Jurnal Manual';

    protected static ?string $navigationLabel = 'Jurnal Manual';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-plus';

    protected static string|UnitEnum|null $navigationGroup = 'Keuangan & Laporan';

    protected static ?int $navigationSort = 14;

    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = static::authenticatedActor();

        return $user !== null
            && $user->is_active
            && $user->tenant_id !== null
            && $user->hasPermissionTo('finance.manage');
    }

    private static function authenticatedActor(): ?User
    {
        $authenticatedUserId = Auth::id();

        return $authenticatedUserId === null
            ? null
            : User::query()->find($authenticatedUserId);
    }

    /**
     * Re-check page access for every subsequent Livewire request.
     */
    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->form->fill([
            'journalDate' => now()->format('Y-m-d H:i'),
            'branchId' => (string) (Filament::getTenant()?->getKey() ?? ''),
            'description' => '',
            'referenceType' => '',
            'referenceId' => null,
            'entries' => [
                ['account_code' => '', 'debit' => '0.00', 'credit' => '0.00'],
                ['account_code' => '', 'debit' => '0.00', 'credit' => '0.00'],
            ],
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Jurnal')
                    ->description('Tentukan tanggal, lokasi, dan keterangan transaksi yang akan dicatat.')
                    ->columns(2)
                    ->schema([
                        DateTimePicker::make('journalDate')
                            ->label('Tanggal Jurnal')
                            ->seconds(false)
                            ->native(false)
                            ->required(),

                        Select::make('branchId')
                            ->label('Cabang')
                            ->options(fn (): array => $this->getBranchOptions())
                            ->searchable()
                            ->native(false)
                            ->required(fn (): bool => static::authenticatedActor()?->role !== 'tenant_owner')
                            ->nullable()
                            ->helperText('Pilih Perusahaan untuk jurnal tingkat perusahaan.'),

                        TextInput::make('description')
                            ->label('Deskripsi Jurnal')
                            ->placeholder('Contoh: Penyesuaian saldo kas awal')
                            ->maxLength(2000)
                            ->required()
                            ->columnSpanFull(),

                        Grid::make(2)
                            ->schema([
                                TextInput::make('referenceType')
                                    ->label('Tipe Referensi (opsional)')
                                    ->placeholder('Contoh: opening_balance')
                                    ->maxLength(100)
                                    ->rules([
                                        fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                                            if (in_array(strtolower(trim((string) $value)), CreateJournal::SYSTEM_REFERENCE_TYPES, true)) {
                                                $fail('Tipe referensi ini dikhususkan untuk jurnal otomatis.');
                                            }
                                        },
                                    ]),

                                TextInput::make('referenceId')
                                    ->label('ID Referensi (opsional)')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(1),
                            ])
                            ->columnSpanFull(),
                    ]),

                Section::make('Rincian Debit & Kredit')
                    ->description('Gunakan akun detail. Total debit harus sama dengan total kredit.')
                    ->schema([
                        Repeater::make('entries')
                            ->label('Baris Jurnal')
                            ->schema([
                                Select::make('account_code')
                                    ->label('Akun')
                                    ->options(fn (): array => $this->getAccountOptions())
                                    ->searchable()
                                    ->native(false)
                                    ->placeholder('Pilih akun detail')
                                    ->required()
                                    ->columnSpan(6),

                                IdrInput::make('debit')
                                    ->label('Debit')
                                    ->rule('numeric')
                                    ->minValue(0)
                                    ->step('0.01')
                                    ->rules(['decimal:0,2'])
                                    ->default('0.00')
                                    ->required()
                                    ->live(onBlur: true)
                                    ->columnSpan(3),

                                IdrInput::make('credit')
                                    ->label('Kredit')
                                    ->rule('numeric')
                                    ->minValue(0)
                                    ->step('0.01')
                                    ->rules(['decimal:0,2'])
                                    ->default('0.00')
                                    ->required()
                                    ->live(onBlur: true)
                                    ->columnSpan(3),
                            ])
                            ->columns(12)
                            ->defaultItems(2)
                            ->minItems(2)
                            ->addActionLabel('Tambah Baris Jurnal')
                            ->reorderable(false)
                            ->live(),

                        Grid::make(2)
                            ->schema([
                                Placeholder::make('totalDebit')
                                    ->label('Total Debit')
                                    ->content(fn (Get $get): string => self::formatMoney(
                                        self::sumEntries($get('entries') ?? [], 'debit'),
                                    )),

                                Placeholder::make('totalCredit')
                                    ->label('Total Kredit')
                                    ->content(fn (Get $get): string => self::formatMoney(
                                        self::sumEntries($get('entries') ?? [], 'credit'),
                                    )),
                            ]),
                    ]),
            ])
            ->statePath('data');
    }

    /**
     * @return array<string, string>
     */
    public function getAccountOptions(): array
    {
        abort_unless(static::canAccess(), 403);

        return ChartOfAccount::query()
            ->where('is_active', true)
            ->where('is_group', false)
            ->orderBy('code')
            ->get()
            ->mapWithKeys(fn (ChartOfAccount $account): array => [
                $account->code => $account->code.' — '.$account->name,
            ])
            ->all();
    }

    /**
     * @return array<int|string, string>
     */
    public function getBranchOptions(): array
    {
        abort_unless(static::canAccess(), 403);

        $user = static::authenticatedActor();

        abort_unless($user !== null, 403);

        $query = Branch::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('is_active', true)
            ->orderBy('name');

        if ($user->role !== 'tenant_owner') {
            $query->whereKey(Filament::getTenant()?->getKey());
        }

        $branches = $query->pluck('name', 'id')->all();

        return $user->role === 'tenant_owner'
            ? ['' => 'Perusahaan (tanpa cabang)'] + $branches
            : $branches;
    }

    public function createJournal(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->assertTenantCanWrite();

        $data = $this->form->getState();

        $user = static::authenticatedActor();

        abort_unless(
            $user !== null
                && $user->is_active
                && $user->tenant_id !== null
                && $user->hasPermissionTo('finance.manage'),
            403,
        );

        $branchId = blank($data['branchId'] ?? null) ? null : (int) $data['branchId'];

        if ($branchId !== null) {
            $branch = Branch::query()
                ->where('tenant_id', $user->tenant_id)
                ->find($branchId);

            if ($branch === null) {
                throw ValidationException::withMessages(['data.branchId' => 'Cabang tidak valid untuk tenant ini.']);
            }

            if ($user->role !== 'tenant_owner' && $branchId !== (int) Filament::getTenant()?->getKey()) {
                throw ValidationException::withMessages(['data.branchId' => 'Anda tidak dapat mencatat jurnal untuk cabang lain.']);
            }
        } elseif ($user->role !== 'tenant_owner') {
            throw ValidationException::withMessages(['data.branchId' => 'Hanya owner yang dapat membuat jurnal tingkat perusahaan.']);
        }

        try {
            app(CreateJournal::class)->handle(
                tenantId: (int) $user->tenant_id,
                branchId: $branchId,
                journalDate: CarbonImmutable::parse($data['journalDate']),
                referenceType: filled($data['referenceType'] ?? null) ? $data['referenceType'] : null,
                referenceId: filled($data['referenceId'] ?? null) ? (int) $data['referenceId'] : null,
                description: $data['description'],
                entries: $data['entries'],
                createdBy: (int) $user->getKey(),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['data.entries' => $exception->getMessage()]);
        }

        Notification::make()
            ->title('Jurnal manual berhasil disimpan')
            ->success()
            ->send();

        $this->form->fill([
            'journalDate' => now()->format('Y-m-d H:i'),
            'branchId' => (string) (Filament::getTenant()?->getKey() ?? ''),
            'description' => '',
            'referenceType' => '',
            'referenceId' => null,
            'entries' => [
                ['account_code' => '', 'debit' => '0.00', 'credit' => '0.00'],
                ['account_code' => '', 'debit' => '0.00', 'credit' => '0.00'],
            ],
        ]);
    }

    private static function sumEntries(array $entries, string $side): string
    {
        return (string) collect($entries)->reduce(
            fn (BigDecimal $sum, array $entry): BigDecimal => $sum->plus(
                is_numeric($entry[$side] ?? null) ? (string) $entry[$side] : '0',
            ),
            BigDecimal::zero(),
        )->toScale(2);
    }

    private static function formatMoney(string $amount): string
    {
        return 'Rp '.number_format((float) $amount, 2, ',', '.');
    }
}
