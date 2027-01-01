<?php

namespace App\Filament\App\Pages;

use App\Models\User;
use App\Filament\Concerns\HasSubscriptionReadOnlyState;
use App\Services\EntitlementService;
use DateTimeZone;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class GeneralSettings extends Page implements HasSchemas
{
    use HasSubscriptionReadOnlyState;
    use InteractsWithSchemas;

    protected string $view = 'filament.app.pages.general-settings';

    protected static ?string $slug = 'pengaturan-umum';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static string|UnitEnum|null $navigationGroup = 'Pengaturan';

    protected static ?int $navigationSort = 10;

    public ?array $data = [];

    /** @var array<string, string> */
    public array $timezoneOptions = [];

    public static function canAccess(): bool
    {
        $user = static::authenticatedActor();

        return $user !== null
            && $user->is_active
            && $user->role === 'tenant_owner'
            && $user->tenant_id !== null
            && $user->tenant !== null;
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

        $user = static::authenticatedActor();

        abort_unless($user !== null, 403);

        $settings = $user->tenant->generalSettings();

        $this->timezoneOptions = collect(DateTimeZone::listIdentifiers())
            ->mapWithKeys(fn (string $timezone): array => [$timezone => $timezone])
            ->all();

        $this->form->fill([
            'timezone' => $settings['timezone'],
            'dateFormat' => $settings['date_format'],
            'invoicePrefix' => $settings['invoice_prefix'] ?? '',
            'defaultEstimationHours' => (int) $settings['default_estimation_hours'],
            'allowPartialPayment' => (bool) $settings['allow_partial_payment'],
            'requireTransferPaymentVerification' => (bool) ($settings['require_transfer_payment_verification'] ?? false),
            'reverseCommissionOnRefund' => (bool) ($settings['reverse_commission_on_refund'] ?? true),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Regional')
                    ->description('Atur zona waktu dan format tanggal yang digunakan dalam tampilan aplikasi perusahaan.')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Select::make('timezone')
                                    ->label('Zona Waktu')
                                    ->options($this->timezoneOptions)
                                    ->searchable()
                                    ->native(false)
                                    ->required(),
                                Select::make('dateFormat')
                                    ->label('Format Tanggal')
                                    ->options([
                                        'd/m/Y' => 'DD/MM/YYYY (22/11/2026)',
                                        'd-m-Y' => 'DD-MM-YYYY (22-11-2026)',
                                        'm/d/Y' => 'MM/DD/YYYY (11/22/2026)',
                                        'Y-m-d' => 'YYYY-MM-DD (2026-11-22)',
                                    ])
                                    ->native(false)
                                    ->required(),
                            ]),
                    ]),
                Section::make('Transaksi & Operasional')
                    ->description('Konfigurasi default yang digunakan ketika membuat order baru.')
                    ->schema([
                        TextInput::make('invoicePrefix')
                            ->label('Prefix Nomor Invoice')
                            ->placeholder('Kosongkan untuk memakai kode cabang')
                            ->helperText('Jika diisi, prefix ini ditambahkan sebelum kode cabang agar nomor invoice tetap unik antar cabang. Hanya huruf dan angka.')
                            ->maxLength(12)
                            ->regex('/^[A-Za-z0-9]*$/')
                            ->validationMessages([
                                'regex' => 'Prefix hanya boleh berisi huruf dan angka.',
                            ]),
                        TextInput::make('defaultEstimationHours')
                            ->label('Estimasi Default (Jam)')
                            ->helperText('Dipakai sebagai fallback jika layanan dalam order belum memiliki estimasi waktu pengerjaan.')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(720)
                            ->required(),
                    ]),
                Section::make('Pembayaran')
                    ->schema([
                        Toggle::make('allowPartialPayment')
                            ->label('Izinkan pembayaran sebagian (DP / cicilan)')
                            ->helperText('Jika dinonaktifkan, order harus dibayar lunas dalam satu pembayaran.')
                            ->required(),
                        Toggle::make('requireTransferPaymentVerification')
                            ->label('Wajib verifikasi owner untuk pembayaran transfer')
                            ->helperText('Jika diaktifkan, kasir mengajukan bukti transfer dan order belum lunas sebelum owner menyetujui pengajuan. Jika dinonaktifkan, pembayaran transfer kasir langsung tercatat.')
                            ->required(),
                    ]),
                Section::make('Komisi & Refund')
                    ->schema([
                        Toggle::make('reverseCommissionOnRefund')
                            ->label('Balik komisi saat refund penuh')
                            ->helperText('Aktif (default): komisi yang belum dibayar dibatalkan bila order direfund penuh, termasuk yang sudah masuk draft payroll. Nonaktifkan bila komisi tetap ingin dibayarkan meski order direfund. Komisi yang sudah dibayar lewat payroll tidak pernah ditarik kembali.')
                            ->required(),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $user = static::authenticatedActor();

        abort_unless(
            $user !== null
                && $user->is_active
                && $user->role === 'tenant_owner'
                && $user->tenant_id !== null,
            403,
        );

        $validated = $this->form->getState();

        $tenant = $user->tenant()->firstOrFail();
        app(EntitlementService::class)->assertCanWrite($tenant);

        $tenant->updateGeneralSettings([
            'timezone' => $validated['timezone'],
            'date_format' => $validated['dateFormat'],
            'invoice_prefix' => filled($validated['invoicePrefix'] ?? null)
                ? strtoupper($validated['invoicePrefix'])
                : null,
            'default_estimation_hours' => (int) $validated['defaultEstimationHours'],
            'allow_partial_payment' => (bool) $validated['allowPartialPayment'],
            'require_transfer_payment_verification' => (bool) $validated['requireTransferPaymentVerification'],
            'reverse_commission_on_refund' => (bool) $validated['reverseCommissionOnRefund'],
        ]);

        Notification::make()
            ->title('Pengaturan umum berhasil disimpan')
            ->success()
            ->send();
    }
}
