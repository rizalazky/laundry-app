<?php

namespace App\Filament\Owner\Pages;

use App\Actions\Accounting\EnsureDefaultChartOfAccounts;
use App\Actions\TenantDataReset\ResetTenantData;
use App\Models\TenantResetLog;
use App\Filament\Concerns\HasSubscriptionReadOnlyState;
use App\Models\User;
use DomainException;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use BackedEnum;
use UnitEnum;

class TenantDataReset extends Page implements HasSchemas
{
    use HasSubscriptionReadOnlyState;
    use InteractsWithSchemas;

    protected string $view = 'filament.owner.pages.tenant-data-reset';

    protected static ?string $slug = 'reset-transaksi-keuangan';

    protected static ?string $title = 'Reset Transaksi & Keuangan';

    protected static ?string $navigationLabel = 'Reset Transaksi & Keuangan';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-trash';

    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan';

    protected static ?int $navigationSort = 99;

    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = static::authenticatedActor();

        return $user !== null
            && $user->is_active
            && $user->role === 'tenant_owner'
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

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $actor = static::authenticatedActor();
        abort_unless($actor !== null && $actor->tenant_id !== null, 403);

        if (! $this->isReadOnly()) {
            app(EnsureDefaultChartOfAccounts::class)->handle((int) $actor->tenant_id);
        }

        $this->form->fill([
            'scope' => TenantResetLog::SCOPE_TRANSACTIONS_ONLY,
            'confirmation' => '',
            'openingBalances' => $this->openingBalanceRows(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Pilih ruang lingkup reset')
                    ->description('Reset hanya berlaku untuk tenant yang sedang dipilih. Master data perusahaan tetap dipertahankan.')
                    ->schema([
                        Select::make('scope')
                            ->label('Jenis reset')
                            ->options([
                                TenantResetLog::SCOPE_TRANSACTIONS_ONLY => 'Reset transaksi saja',
                                TenantResetLog::SCOPE_FULL_FINANCIALS => 'Reset seluruh transaksi & keuangan',
                            ])
                            ->native(false)
                            ->live()
                            ->required(),

                        TextInput::make('confirmation')
                            ->label('Konfirmasi')
                            ->placeholder(fn (Get $get): string => $get('scope') === TenantResetLog::SCOPE_FULL_FINANCIALS
                                ? 'Ketik RESET KEUANGAN'
                                : 'Ketik RESET TRANSAKSI')
                            ->helperText(fn (Get $get): string => 'Ketik persis: '.(
                                $get('scope') === TenantResetLog::SCOPE_FULL_FINANCIALS
                                    ? 'RESET KEUANGAN'
                                    : 'RESET TRANSAKSI'
                            ))
                            ->required()
                            ->maxLength(40),
                    ])
                    ->columns(2),

                Section::make('Saldo awal kas, bank & clearing')
                    ->description('Isi saldo aktual kas, bank, QRIS, dan akun clearing yang benar-benar masih tersedia setelah transaksi dan jurnal direset. Saldo dicatat sebagai jurnal pembukaan yang seimbang.')
                    ->schema([
                        Repeater::make('openingBalances')
                            ->label('Saldo aktual per akun kas/bank/clearing')
                            ->schema([
                                Select::make('coa_id')
                                    ->label('Akun kas/bank/clearing')
                                    ->options(fn (): array => $this->openingBalanceAccountOptions())
                                    ->searchable()
                                    ->native(false)
                                    ->disabled()
                                    ->dehydrated()
                                    ->required(),

                                TextInput::make('amount')
                                    ->label('Saldo aktual (Rp)')
                                    ->numeric()
                                    ->step('0.01')
                                    ->required(),
                            ])
                            ->columns(2)
                            ->addable(false)
                            ->deletable(false)
                            ->reorderable(false)
                            ->minItems(count($this->openingBalanceRows()))
                            ->required()
                            ->visible(fn (Get $get): bool => $get('scope') === TenantResetLog::SCOPE_FULL_FINANCIALS),
                    ])
                    ->visible(fn (Get $get): bool => $get('scope') === TenantResetLog::SCOPE_FULL_FINANCIALS),
            ])
            ->statePath('data');
    }

    public function resetData(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->assertTenantCanWrite();

        $data = $this->form->getState();
        $scope = (string) ($data['scope'] ?? '');
        $expectedConfirmation = $scope === TenantResetLog::SCOPE_FULL_FINANCIALS
            ? 'RESET KEUANGAN'
            : 'RESET TRANSAKSI';
        $providedConfirmation = strtoupper(trim((string) ($data['confirmation'] ?? '')));

        if (! hash_equals($expectedConfirmation, $providedConfirmation)) {
            throw ValidationException::withMessages([
                'data.confirmation' => 'Teks konfirmasi tidak sesuai.',
            ]);
        }

        $actor = static::authenticatedActor();

        abort_unless($actor !== null, 403);

        try {
            $log = app(ResetTenantData::class)->handle(
                actor: $actor,
                scope: $scope,
                openingBalances: $data['openingBalances'] ?? [],
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'data.scope' => $exception->getMessage(),
            ]);
        }

        Notification::make()
            ->title('Reset berhasil dijalankan')
            ->body(number_format($log->records_purged_count).' record dihapus. Audit reset tersimpan.')
            ->success()
            ->send();

        $this->form->fill([
            'scope' => TenantResetLog::SCOPE_TRANSACTIONS_ONLY,
            'confirmation' => '',
            'openingBalances' => $this->openingBalanceRows(),
        ]);
    }

    private function openingBalanceRows(): array
    {
        $actor = static::authenticatedActor();

        if ($actor === null || $actor->tenant_id === null) {
            return [];
        }

        return array_map(
            fn ($account): array => [
                'coa_id' => (string) $account->getKey(),
                'amount' => '',
            ],
            app(ResetTenantData::class)->availableOpeningBalanceAccounts((int) $actor->tenant_id),
        );
    }

    private function openingBalanceAccountOptions(): array
    {
        $actor = static::authenticatedActor();

        if ($actor === null || $actor->tenant_id === null) {
            return [];
        }

        $options = [];

        foreach (app(ResetTenantData::class)->availableOpeningBalanceAccounts((int) $actor->tenant_id) as $account) {
            $label = $account->code.' — '.$account->name;

            if ($account->branch_id !== null) {
                $label .= ' (Cabang '.$account->branch_id.')';
            }

            $options[(string) $account->getKey()] = $label;
        }

        return $options;
    }
}
