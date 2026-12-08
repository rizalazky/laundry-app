<?php

namespace App\Filament\Owner\Resources\CashDepositRequests;

use App\Actions\Accounting\ReviewCashDepositRequest;
use App\Filament\Owner\Resources\CashDepositRequests\Pages\ListCashDepositRequests;
use App\Models\BankAccount;
use App\Models\CashDepositRequest;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use BackedEnum;
use UnitEnum;

class CashDepositRequestResource extends Resource
{
    protected static ?string $model = CashDepositRequest::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-library';
    protected static string|UnitEnum|null $navigationGroup = 'Keuangan & Laporan';
    protected static ?int $navigationSort = 15;
    protected static ?string $navigationLabel = 'Approval Setoran Kas';
    protected static ?string $modelLabel = 'Pengajuan Setoran Kas';
    protected static ?string $pluralModelLabel = 'Approval Setoran Kas';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->is_active && $user->role === 'tenant_owner'
            && $user->tenant_id !== null && $user->hasPermissionTo('finance.view');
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
        return CashDepositRequest::query()
            ->where('tenant_id', Auth::user()?->tenant_id)
            ->with(['branch', 'requester', 'reviewer', 'targetBank', 'settlement'])
            ->latest('requested_at');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('requested_at')->label('Tanggal Pengajuan')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('branch.name')->label('Outlet / Workshop'),
                TextColumn::make('requester.name')->label('Diajukan Oleh'),
                TextColumn::make('amount')->label('Nominal Diajukan')->money('IDR')->sortable(),
                TextColumn::make('verified_amount')->label('Nominal Disetujui')->money('IDR')->placeholder('—'),
                TextColumn::make('notes')->label('Catatan')->limit(45)->placeholder('—'),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        CashDepositRequest::STATUS_PENDING => 'Menunggu Approval',
                        CashDepositRequest::STATUS_POSTED => 'Disetujui & Dijurnal',
                        CashDepositRequest::STATUS_REJECTED => 'Ditolak',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        CashDepositRequest::STATUS_PENDING => 'warning',
                        CashDepositRequest::STATUS_POSTED => 'success',
                        CashDepositRequest::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('targetBank.bank_name')->label('Rekening Tujuan')->placeholder('—'),
                TextColumn::make('reference_number')->label('Referensi')->placeholder('—'),
                TextColumn::make('review_note')->label('Catatan Owner')->limit(40)->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')->label('Status')->options([
                    CashDepositRequest::STATUS_PENDING => 'Menunggu Approval',
                    CashDepositRequest::STATUS_POSTED => 'Disetujui & Dijurnal',
                    CashDepositRequest::STATUS_REJECTED => 'Ditolak',
                ]),
            ])
            ->recordActions([
                Action::make('approveAndPost')
                    ->label('Verifikasi & Setujui')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (CashDepositRequest $record): bool => $record->status === CashDepositRequest::STATUS_PENDING
                        && Auth::user()?->hasPermissionTo('finance.manage') === true)
                    ->schema([
                        TextInput::make('verified_amount')
                            ->label('Nominal Fisik / Terverifikasi')
                            ->numeric()->minValue(0.01)->step('0.01')->prefix('Rp')
                            ->default(fn (CashDepositRequest $record): string => (string) $record->amount)
                            ->required(),
                        Select::make('target_bank_id')
                            ->label('Rekening Bank Tujuan')
                            ->options(fn (): array => BankAccount::query()
                                ->where('tenant_id', Auth::user()?->tenant_id)
                                ->where('is_active', true)->orderBy('bank_name')->get()
                                ->mapWithKeys(fn (BankAccount $bank): array => [
                                    $bank->getKey() => $bank->bank_name.' — '.$bank->account_number,
                                ])->all())
                            ->searchable()->native(false)->required(),
                        TextInput::make('reference_number')
                            ->label('Nomor Bukti Setoran')
                            ->maxLength(100)->required(),
                        Textarea::make('review_note')
                            ->label('Catatan Owner (opsional)')
                            ->rows(2)->maxLength(1000),
                    ])
                    ->requiresConfirmation()
                    ->action(function (CashDepositRequest $record, array $data): void {
                        try {
                            app(ReviewCashDepositRequest::class)->post(
                                requestId: (int) $record->getKey(),
                                verifiedAmount: (string) $data['verified_amount'],
                                targetBankId: (int) $data['target_bank_id'],
                                referenceNumber: (string) $data['reference_number'],
                                note: $data['review_note'] ?? null,
                            );
                            Notification::make()->success()
                                ->title('Setoran kas disetujui dan berhasil dijurnal')->send();
                        } catch (DomainException $exception) {
                            Notification::make()->danger()
                                ->title('Setoran kas gagal diproses')->body($exception->getMessage())->send();
                        }
                    }),
                Action::make('reject')
                    ->label('Tolak')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (CashDepositRequest $record): bool => $record->status === CashDepositRequest::STATUS_PENDING
                        && Auth::user()?->hasPermissionTo('finance.manage') === true)
                    ->schema([
                        Textarea::make('review_note')->label('Alasan Penolakan')->rows(3)->required()->maxLength(1000),
                    ])
                    ->action(function (CashDepositRequest $record, array $data): void {
                        try {
                            app(ReviewCashDepositRequest::class)->reject(
                                (int) $record->getKey(),
                                (string) $data['review_note'],
                            );
                            Notification::make()->success()->title('Pengajuan setoran kas ditolak')->send();
                        } catch (DomainException $exception) {
                            Notification::make()->danger()
                                ->title('Penolakan gagal')->body($exception->getMessage())->send();
                        }
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListCashDepositRequests::route('/')];
    }
}
