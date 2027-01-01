<?php

namespace App\Filament\App\Resources\CourierTasks;

use App\Actions\CourierTasks\ConfirmCourierCodDeposit;
use App\Actions\CourierTasks\UpdateCourierTaskStatus;
use App\Enums\CodDepositStatus;
use App\Enums\CourierTaskStatus;
use App\Enums\CourierTaskType;
use App\Enums\PaymentStatus;
use App\Filament\App\Resources\CourierTasks\Pages\ListCourierTasks;
use App\Models\CourierTask;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class CourierTaskResource extends Resource
{
    protected static ?string $model = CourierTask::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    protected static string|UnitEnum|null $navigationGroup = 'Operasional';

    protected static ?int $navigationSort = 30;

    protected static ?string $navigationLabel = 'Tugas Kurir';

    protected static ?string $modelLabel = 'Tugas Kurir';

    protected static ?string $pluralModelLabel = 'Tugas Kurir';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null
            && $user->is_active
            && $user->tenant_id !== null
            && in_array($user->role, ['tenant_owner', 'branch_manager', 'cashier', 'courier'], true)
            && $user->hasPermissionTo('courier_tasks.view');
    }

    public static function getEloquentQuery(): Builder
    {
        $user = Auth::user();
        $query = parent::getEloquentQuery()
            ->where('tenant_id', $user?->tenant_id)
            ->with(['order.customer', 'order.branch', 'courier']);

        if ($user?->role === 'tenant_owner') {
            return $query;
        }

        if (in_array($user?->role, ['branch_manager', 'cashier'], true)) {
            $branchIds = $user->branches()
                ->where('branches.tenant_id', $user->tenant_id)
                ->where('branches.is_active', true)
                ->pluck('branches.id');

            return $query->whereHas('order', fn (Builder $orders) => $orders->whereIn('branch_id', $branchIds));
        }

        $branchIds = $user?->branches()
            ->where('branches.tenant_id', $user->tenant_id)
            ->where('branches.is_active', true)
            ->pluck('branches.id') ?? collect();

        return $query
            ->where('courier_id', $user?->getKey())
            ->whereHas('order', fn (Builder $orders) => $orders->whereIn('branch_id', $branchIds));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('order.invoice_no')
                    ->label('No. Nota')
                    ->searchable()
                    ->copyable(),

                TextColumn::make('task_type')
                    ->label('Jenis Tugas')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state?->label() ?? '—'),

                TextColumn::make('order.customer.name')
                    ->label('Pelanggan')
                    ->searchable(),

                TextColumn::make('order.customer.phone')
                    ->label('No. HP Pelanggan')
                    ->searchable()
                    ->copyable()
                    ->placeholder('—'),

                TextColumn::make('courier.name')
                    ->label('Kurir')
                    ->placeholder('—'),

                TextColumn::make('address')
                    ->label('Alamat')
                    ->limit(45)
                    ->copyable()
                    ->tooltip(fn (CourierTask $record): string => $record->address),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (CourierTaskStatus $state): string => $state->color())
                    ->formatStateUsing(fn (CourierTaskStatus $state): string => $state->label()),

                TextColumn::make('order.payment_status')
                    ->label('Status Pembayaran')
                    ->badge()
                    ->color(fn (?PaymentStatus $state): string => $state?->color() ?? 'gray')
                    ->formatStateUsing(fn (?PaymentStatus $state): string => $state?->label() ?? '—'),

                TextColumn::make('balance_due')
                    ->label('Sisa Tagihan')
                    ->state(fn (CourierTask $record): ?string => $record->task_type === CourierTaskType::Delivery
                        ? $record->order?->balanceDue()
                        : null)
                    ->money('IDR', locale: 'id', decimalPlaces: 2)
                    ->placeholder('—'),

                TextColumn::make('cod_amount')
                    ->label('COD Diterima')
                    ->money('IDR', locale: 'id', decimalPlaces: 2)
                    ->placeholder('—'),

                TextColumn::make('cod_difference')
                    ->label('Selisih COD')
                    ->state(fn (CourierTask $record): ?string => $record->codDifferenceLabel())
                    ->color(fn (CourierTask $record): string => match (true) {
                        $record->codDifference() === null => 'gray',
                        str_starts_with((string) $record->codDifference(), '-') => 'danger',
                        $record->codDifference() === '0.00' => 'success',
                        default => 'warning',
                    })
                    ->placeholder('—'),

                TextColumn::make('cod_deposit_status')
                    ->label('Status Setoran COD')
                    ->badge()
                    ->color(fn (?CodDepositStatus $state): string => $state?->color() ?? 'gray')
                    ->formatStateUsing(fn (?CodDepositStatus $state): string => $state?->label() ?? '—'),

                TextColumn::make('cod_deposited_amount')
                    ->label('Setoran COD')
                    ->money('IDR', locale: 'id', decimalPlaces: 2)
                    ->placeholder('—'),

                TextColumn::make('notes')
                    ->label('Catatan')
                    ->limit(45)
                    ->tooltip(fn (CourierTask $record): ?string => $record->notes)
                    ->placeholder('—'),

                TextColumn::make('recipient_name')
                    ->label('Penerima/Pemberi')
                    ->placeholder('—'),

                TextColumn::make('proof_photo_path')
                    ->label('Foto Bukti')
                    ->state(fn (CourierTask $record): ?string => $record->proof_photo_path !== null ? 'Lihat foto' : null)
                    ->url(fn (CourierTask $record): ?string => $record->proof_photo_path !== null
                        ? route('courier-tasks.proof.show', $record)
                        : null)
                    ->openUrlInNewTab()
                    ->placeholder('—'),

                TextColumn::make('scheduled_at')
                    ->label('Jadwal')
                    ->dateTime('d M Y H:i')
                    ->sortable()
                    ->placeholder('—'),

                TextColumn::make('created_at')
                    ->label('Dibuat')
                    ->dateTime('d M Y H:i')
                    ->sortable(),

                TextColumn::make('completed_at')
                    ->label('Selesai')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('task_type')
                    ->label('Jenis Tugas')
                    ->options([
                        'pickup' => 'Pickup',
                        'delivery' => 'Delivery',
                    ]),
                SelectFilter::make('cod_deposit_status')
                    ->label('Status Setoran COD')
                    ->options(collect(CodDepositStatus::cases())
                        ->mapWithKeys(fn (CodDepositStatus $status): array => [$status->value => $status->label()])
                        ->all()),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(collect(CourierTaskStatus::cases())
                        ->mapWithKeys(fn (CourierTaskStatus $status): array => [$status->value => $status->label()])
                        ->all()),
            ])
            ->recordActions([
                Action::make('start')
                    ->label('Mulai')
                    ->icon('heroicon-o-play')
                    ->color('info')
                    ->visible(fn (CourierTask $record): bool => $record->status === CourierTaskStatus::Assigned
                        && (int) $record->courier_id === (int) Auth::id()
                        && Auth::user()?->hasPermissionTo('courier_tasks.update') === true)
                    ->action(fn (CourierTask $record) => self::updateStatus($record, CourierTaskStatus::InProgress)),

                Action::make('complete')
                    ->label('Selesaikan')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->modalHeading('Selesaikan Tugas Kurir')
                    ->modalDescription(fn (CourierTask $record): string => self::completeDescription($record))
                    ->schema(fn (CourierTask $record): array => [
                        TextInput::make('recipient_name')
                            ->label($record->task_type->value === 'delivery' ? 'Nama Penerima' : 'Nama Pemberi')
                            ->required()
                            ->maxLength(100),
                        ...self::codCollectionFields($record),
                        FileUpload::make('proof_photo')
                            ->label('Foto Bukti Serah Terima')
                            ->helperText('Opsional, sangat dianjurkan. JPEG, PNG, atau WebP; maksimal 5 MB.')
                            ->image()
                            ->maxSize(5120)
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                            ->storeFiles(false),
                    ])
                    ->visible(fn (CourierTask $record): bool => $record->status === CourierTaskStatus::InProgress
                        && (int) $record->courier_id === (int) Auth::id()
                        && Auth::user()?->hasPermissionTo('courier_tasks.update') === true)
                    ->action(fn (CourierTask $record, array $data) => self::updateStatus(
                        $record,
                        CourierTaskStatus::Completed,
                        $data['recipient_name'] ?? null,
                        $data['proof_photo'] ?? null,
                        $data['cod_amount'] ?? null,
                    )),

                Action::make('confirmCodDeposit')
                    ->label('Konfirmasi Setoran COD')
                    ->icon('heroicon-o-banknotes')
                    ->color('warning')
                    ->modalHeading('Konfirmasi Setoran COD')
                    ->modalDescription(fn (CourierTask $record): string => self::depositDescription($record))
                    ->schema(fn (CourierTask $record): array => [
                        TextInput::make('cod_deposited_amount')
                            ->label('Nominal Setoran Diterima Kasir')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue((float) $record->cod_amount)
                            ->step('0.01')
                            ->prefix('Rp')
                            ->required()
                            ->default((float) $record->codExpectedDeposit())
                            ->live()
                            ->helperText(fn (Get $get): string => self::depositHelper($record, $get('cod_deposited_amount'))),
                    ])
                    ->visible(fn (CourierTask $record): bool => $record->cod_deposit_status === CodDepositStatus::Pending
                        && in_array(Auth::user()?->role, ['tenant_owner', 'branch_manager', 'cashier'], true)
                        && Auth::user()?->hasPermissionTo('courier_tasks.manage') === true
                        && Auth::user()?->hasPermissionTo('orders.payment') === true)
                    ->action(fn (CourierTask $record, array $data) => self::confirmDeposit($record, $data['cod_deposited_amount'] ?? null)),

                Action::make('cancel')
                    ->label('Batalkan')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (CourierTask $record): bool => in_array(Auth::user()?->role, ['tenant_owner', 'branch_manager', 'cashier'], true)
                        && Auth::user()?->hasPermissionTo('courier_tasks.manage') === true
                        && ! in_array($record->status, [CourierTaskStatus::Completed, CourierTaskStatus::Cancelled], true))
                    ->action(fn (CourierTask $record) => self::updateStatus($record, CourierTaskStatus::Cancelled)),
            ]);
    }

    private static function completeDescription(CourierTask $record): string
    {
        $description = 'Isi nama penerima/pemberi sebagai bukti serah terima. Foto bukti opsional, tapi sangat dianjurkan.';

        if ($record->task_type === CourierTaskType::Delivery && $record->order !== null) {
            $description .= ' Sisa tagihan order: '.self::formatRupiah($record->order->balanceDue())
                .' ('.($record->order->payment_status?->label() ?? '—').').';
        }

        return $description;
    }

    /** @return list<TextInput> */
    private static function codCollectionFields(CourierTask $record): array
    {
        if ($record->task_type !== CourierTaskType::Delivery || $record->order === null) {
            return [];
        }

        $balanceDue = $record->order->balanceDue();

        if ((float) $balanceDue <= 0) {
            return [];
        }

        return [
            TextInput::make('cod_amount')
                ->label('Nominal COD Diterima')
                ->numeric()
                ->minValue(0)
                ->step('0.01')
                ->prefix('Rp')
                ->required()
                ->default((float) $balanceDue)
                ->live()
                ->helperText(fn (Get $get): string => self::collectionHelper($balanceDue, $get('cod_amount'))),
        ];
    }

    private static function collectionHelper(string $balanceDue, mixed $codAmount): string
    {
        $helper = 'Sisa tagihan: '.self::formatRupiah($balanceDue).'. Isi 0 bila pelanggan belum membayar.';

        if (is_numeric($codAmount)) {
            $difference = (float) $codAmount - (float) $balanceDue;
            $helper .= match (true) {
                $difference < 0 => ' Selisih kurang '.self::formatRupiah((string) abs($difference)).' dari sisa tagihan.',
                $difference > 0 => ' Selisih lebih '.self::formatRupiah((string) $difference).' (kembalian untuk pelanggan).',
                default => ' Sesuai sisa tagihan.',
            };
        }

        return $helper;
    }

    private static function depositDescription(CourierTask $record): string
    {
        return 'Kurir '.($record->courier?->name ?? '—').' menerima COD '.self::formatRupiah($record->cod_amount ?? '0')
            .' dari pelanggan untuk nota '.($record->order?->invoice_no ?? '—')
            .' (sisa tagihan saat pengantaran '.self::formatRupiah($record->cod_balance_due ?? '0')
            .', selisih '.strtolower($record->codDifferenceLabel() ?? '—').').'
            .' Setoran yang dikonfirmasi dicatat sebagai pembayaran tunai order.';
    }

    private static function depositHelper(CourierTask $record, mixed $depositedAmount): string
    {
        $expected = $record->codExpectedDeposit() ?? '0.00';
        $helper = 'Setoran seharusnya '.self::formatRupiah($expected).'.';

        if ((float) ($record->cod_amount ?? 0) > (float) $expected) {
            $helper .= ' Kelebihan '.self::formatRupiah((string) ((float) $record->cod_amount - (float) $expected))
                .' adalah kembalian pelanggan, bukan setoran.';
        }

        if (is_numeric($depositedAmount) && (float) $depositedAmount < (float) $expected) {
            $helper .= ' Kurang '.self::formatRupiah((string) ((float) $expected - (float) $depositedAmount))
                .' dari setoran seharusnya; sisa tagihan order tetap tercatat.';
        }

        return $helper;
    }

    private static function formatRupiah(string $amount): string
    {
        return 'Rp'.number_format((float) $amount, 2, ',', '.');
    }

    private static function confirmDeposit(CourierTask $record, mixed $depositedAmount): void
    {
        try {
            app(ConfirmCourierCodDeposit::class)->handle(
                $record,
                Auth::user(),
                is_numeric($depositedAmount) ? (string) $depositedAmount : null,
            );
            Notification::make()->title('Setoran COD dikonfirmasi.')->success()->send();
        } catch (\DomainException $exception) {
            Notification::make()->title('Gagal mengonfirmasi setoran COD.')->body($exception->getMessage())->danger()->send();
        }
    }

    private static function updateStatus(CourierTask $record, CourierTaskStatus $status, ?string $recipientName = null, mixed $proofPhoto = null, mixed $codAmount = null): void
    {
        try {
            app(UpdateCourierTaskStatus::class)
                ->handle($record, $status, Auth::user(), $recipientName, $proofPhoto instanceof UploadedFile ? $proofPhoto : null, is_numeric($codAmount) ? (string) $codAmount : null);
            Notification::make()->title('Status tugas kurir diperbarui.')->success()->send();
        } catch (\DomainException $exception) {
            Notification::make()->title('Gagal memperbarui tugas.')->body($exception->getMessage())->danger()->send();
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCourierTasks::route('/'),
        ];
    }
}
