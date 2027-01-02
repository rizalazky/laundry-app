<?php

namespace App\Filament\Owner\Resources\OrderAdjustments;

use App\Actions\Orders\ManageOrderAdjustment;
use App\Filament\Forms\Components\IdrInput;
use App\Enums\PaymentMethod;
use App\Filament\Owner\Resources\OrderAdjustments\Pages\ListOrderAdjustments;
use App\Filament\Owner\Resources\Orders\OrderResource as OwnerOrderResource;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\OrderAdjustment;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Filament\Notifications\Notification;
use BackedEnum;
use UnitEnum;

class OrderAdjustmentResource extends Resource
{
    protected static ?string $model = OrderAdjustment::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-scale';
    protected static string|UnitEnum|null $navigationGroup = 'Keuangan & Laporan';
    protected static ?int $navigationSort = 14;
    protected static ?string $navigationLabel = 'Approval Refund & Kompensasi';
    protected static ?string $modelLabel = 'Pengajuan Refund / Kompensasi';
    protected static ?string $pluralModelLabel = 'Pengajuan Refund / Kompensasi';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null
            && $user->is_active
            && $user->role === 'tenant_owner'
            && $user->tenant_id !== null
            && $user->hasPermissionTo('finance.view');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return false;
    }

    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tenant_id', Auth::user()?->tenant_id)
            ->with(['order', 'branch', 'requester', 'approver', 'payer'])
            ->latest('requested_at');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('requested_at')->label('Tanggal Pengajuan')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('order.invoice_no')->label('No. Nota')->searchable(),
                TextColumn::make('branch.name')->label('Outlet / Workshop')->sortable(),
                TextColumn::make('type')->label('Jenis')->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        OrderAdjustment::TYPE_REFUND => 'Refund',
                        OrderAdjustment::TYPE_COMPENSATION => 'Kompensasi',
                        default => $state,
                    })
                    ->color(fn (string $state): string => $state === OrderAdjustment::TYPE_REFUND ? 'info' : 'warning'),
                TextColumn::make('requested_amount')->label('Diajukan')->money('IDR', locale: 'id', decimalPlaces: 2)->sortable(),
                TextColumn::make('approved_amount')->label('Disetujui')->money('IDR', locale: 'id', decimalPlaces: 2)->placeholder('—'),
                TextColumn::make('reason')->label('Alasan')->limit(60)->tooltip(fn (OrderAdjustment $record): string => $record->reason),
                TextColumn::make('requester.name')->label('Diajukan Oleh'),
                TextColumn::make('approver.name')->label('Diputuskan Oleh')->placeholder('—')
                    ->description(fn (OrderAdjustment $record): ?string => ($record->approved_at ?? $record->rejected_at)
                        ?->format('d M Y H:i')),
                TextColumn::make('payer.name')->label('Dibayar Oleh')->placeholder('—')
                    ->description(fn (OrderAdjustment $record): ?string => $record->paid_at?->format('d M Y H:i')),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        OrderAdjustment::STATUS_PENDING => 'Menunggu Approval',
                        OrderAdjustment::STATUS_APPROVED => 'Disetujui',
                        OrderAdjustment::STATUS_REJECTED => 'Ditolak',
                        OrderAdjustment::STATUS_PAID => 'Sudah Dibayar',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        OrderAdjustment::STATUS_PENDING => 'warning',
                        OrderAdjustment::STATUS_APPROVED => 'info',
                        OrderAdjustment::STATUS_REJECTED => 'danger',
                        OrderAdjustment::STATUS_PAID => 'success',
                        default => 'gray',
                    }),
            ])
            ->filters([
                SelectFilter::make('status')->label('Status')->options([
                    OrderAdjustment::STATUS_PENDING => 'Menunggu Approval',
                    OrderAdjustment::STATUS_APPROVED => 'Disetujui',
                    OrderAdjustment::STATUS_REJECTED => 'Ditolak',
                    OrderAdjustment::STATUS_PAID => 'Sudah Dibayar',
                ]),
                SelectFilter::make('type')->label('Jenis Pengajuan')->options([
                    OrderAdjustment::TYPE_REFUND => 'Refund',
                    OrderAdjustment::TYPE_COMPENSATION => 'Kompensasi',
                ]),
            ])
            ->recordActions([
                Action::make('viewOrder')
                    ->label('Lihat Detail Order')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->url(fn (OrderAdjustment $record): string => OwnerOrderResource::getUrl('view', [
                        'record' => $record->order_id,
                    ]))
                    ->openUrlInNewTab(),
                Action::make('approve')
                    ->label('Setujui')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (OrderAdjustment $record): bool => $record->status === OrderAdjustment::STATUS_PENDING
                        && Auth::user()?->hasPermissionTo('finance.manage') === true)
                    ->schema(fn (OrderAdjustment $record): array => [
                        IdrInput::make('approved_amount')
                            ->label('Nominal Disetujui')
                            ->rule('numeric')
                            ->minValue(0.01)
                            ->prefix('Rp')
                            ->default((string) $record->requested_amount)
                            ->required(),
                    ])
                    ->action(function (OrderAdjustment $record, array $data): void {
                        try {
                            app(ManageOrderAdjustment::class)->approve($record, (string) $data['approved_amount'], Auth::user());
                            Notification::make()->success()->title('Pengajuan berhasil disetujui')->send();
                        } catch (DomainException $exception) {
                            Notification::make()->danger()->title('Approval gagal')->body($exception->getMessage())->send();
                        }
                    }),
                Action::make('reject')
                    ->label('Tolak')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (OrderAdjustment $record): bool => $record->status === OrderAdjustment::STATUS_PENDING
                        && Auth::user()?->hasPermissionTo('finance.manage') === true)
                    ->schema([
                        Textarea::make('rejection_reason')->label('Alasan Penolakan')->rows(3)->required()->maxLength(2000),
                    ])
                    ->action(function (OrderAdjustment $record, array $data): void {
                        try {
                            app(ManageOrderAdjustment::class)->reject($record, (string) $data['rejection_reason'], Auth::user());
                            Notification::make()->success()->title('Pengajuan ditolak')->send();
                        } catch (DomainException $exception) {
                            Notification::make()->danger()->title('Penolakan gagal')->body($exception->getMessage())->send();
                        }
                    }),
                Action::make('payRefund')
                    ->label('Realisasikan Refund')
                    ->icon('heroicon-o-banknotes')
                    ->color('success')
                    ->visible(fn (OrderAdjustment $record): bool => $record->type === OrderAdjustment::TYPE_REFUND
                        && $record->status === OrderAdjustment::STATUS_APPROVED
                        && Auth::user()?->hasPermissionTo('finance.manage') === true)
                    ->schema([
                        Select::make('method')->label('Metode Pengembalian')
                            ->options(PaymentMethod::options())->default(PaymentMethod::Cash->value)->required()->native(false),
                        TextInput::make('reference')->label('Nomor Referensi')->maxLength(255),
                    ])
                    ->requiresConfirmation()
                    ->action(function (OrderAdjustment $record, array $data): void {
                        try {
                            app(ManageOrderAdjustment::class)->markPaid(
                                adjustment: $record,
                                user: Auth::user(),
                                method: PaymentMethod::from($data['method']),
                                reference: $data['reference'] ?? null,
                            );
                            Notification::make()->success()->title('Refund berhasil direalisasikan')->send();
                        } catch (DomainException $exception) {
                            Notification::make()->danger()->title('Realisasi refund gagal')->body($exception->getMessage())->send();
                        }
                    }),
                Action::make('payCompensation')
                    ->label('Bayar Kompensasi')
                    ->icon('heroicon-o-banknotes')
                    ->color('success')
                    ->visible(fn (OrderAdjustment $record): bool => $record->type === OrderAdjustment::TYPE_COMPENSATION
                        && $record->status === OrderAdjustment::STATUS_APPROVED
                        && Auth::user()?->hasPermissionTo('finance.manage') === true)
                    ->schema([
                        Select::make('expense_account_id')->label('Akun Beban Kompensasi')
                            ->options(fn (): array => ChartOfAccount::query()
                                ->with('parent:id,code,name')
                                ->where('account_type', 'expense')
                                ->where('is_active', true)
                                ->where('is_group', false)
                                ->orderBy('code')
                                ->get()
                                ->mapWithKeys(fn (ChartOfAccount $account): array => [
                                    $account->id => ($account->parent
                                        ? $account->parent->code.' — '.$account->parent->name.' / '
                                        : '').$account->code.' — '.$account->name,
                                ])->all())
                            ->searchable()->native(false)->required(),
                        Select::make('payment_source_type')->label('Sumber Dana')
                            ->options(['cash' => 'Kas', 'bank' => 'Bank'])->default('cash')->native(false)->required(),
                        Select::make('bank_account_id')->label('Rekening Bank')
                            ->options(fn (): array => BankAccount::query()->where('is_active', true)->orderBy('bank_name')->get()
                                ->mapWithKeys(fn (BankAccount $bank): array => [
                                    $bank->id => $bank->bank_name.' — '.$bank->account_number,
                                ])->all())
                            ->searchable()->native(false)
                            ->visible(fn (Get $get): bool => $get('payment_source_type') === 'bank')
                            ->required(fn (Get $get): bool => $get('payment_source_type') === 'bank'),
                    ])
                    ->requiresConfirmation()
                    ->action(function (OrderAdjustment $record, array $data): void {
                        try {
                            app(ManageOrderAdjustment::class)->markPaid(
                                adjustment: $record,
                                user: Auth::user(),
                                expenseAccountId: (int) $data['expense_account_id'],
                                paymentSourceType: (string) $data['payment_source_type'],
                                bankAccountId: isset($data['bank_account_id']) ? (int) $data['bank_account_id'] : null,
                            );
                            Notification::make()->success()->title('Kompensasi berhasil dibayarkan')->send();
                        } catch (DomainException $exception) {
                            Notification::make()->danger()->title('Pembayaran kompensasi gagal')->body($exception->getMessage())->send();
                        }
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrderAdjustments::route('/'),
        ];
    }
}
