<?php

namespace App\Filament\Owner\Resources\TransferPaymentSubmissions;

use App\Actions\Orders\RejectTransferPayment;
use App\Actions\Orders\VerifyTransferPayment;
use App\Filament\Owner\Resources\TransferPaymentSubmissions\Pages\ListTransferPaymentSubmissions;
use App\Models\TransferPaymentSubmission;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class TransferPaymentSubmissionResource extends Resource
{
    protected static ?string $model = TransferPaymentSubmission::class;
    protected static bool $isScopedToTenant = false;
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';
    protected static string|UnitEnum|null $navigationGroup = 'Keuangan & Laporan';
    protected static ?int $navigationSort = 12;
    protected static ?string $navigationLabel = 'Verifikasi Transfer';
    protected static ?string $modelLabel = 'Pengajuan Transfer';
    protected static ?string $pluralModelLabel = 'Pengajuan Transfer';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null
            && $user->is_active
            && $user->role === 'tenant_owner'
            && $user->tenant_id !== null
            && $user->hasPermissionTo('finance.view');
    }

    public static function canViewAny(): bool
    {
        return static::canAccess();
    }

    public static function canView(Model $record): bool
    {
        return static::canAccess()
            && (int) $record->tenant_id === (int) Auth::user()->tenant_id;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $tenantId = Auth::user()?->tenant_id;

        return parent::getEloquentQuery()
            ->where('transfer_payment_submissions.tenant_id', $tenantId)
            ->with(['order', 'branch', 'bankAccount', 'creator', 'verifier', 'rejecter']);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('submitted_at', 'desc')
            ->columns([
                TextColumn::make('submitted_at')->label('Diajukan')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('order.invoice_no')->label('No. Nota')->searchable()->copyable(),
                TextColumn::make('branch.name')->label('Outlet')->searchable(),
                TextColumn::make('bank_details_snapshot.bank_name')->label('Bank Tujuan'),
                TextColumn::make('bank_details_snapshot.account_number')->label('No. Rekening'),
                TextColumn::make('bank_details_snapshot.holder_name')->label('Pemilik Rekening'),
                TextColumn::make('bank_details_snapshot.coa_code')->label('COA'),
                TextColumn::make('amount')->label('Nominal')->money('IDR', locale: 'id', decimalPlaces: 2)->sortable(),
                TextColumn::make('reference')->label('No. Referensi')->placeholder('—'),
                TextColumn::make('notes')->label('Keterangan')->placeholder('—')->limit(80),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        TransferPaymentSubmission::STATUS_PENDING => 'Menunggu Verifikasi',
                        TransferPaymentSubmission::STATUS_VERIFIED => 'Terverifikasi',
                        TransferPaymentSubmission::STATUS_REJECTED => 'Ditolak',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        TransferPaymentSubmission::STATUS_PENDING => 'warning',
                        TransferPaymentSubmission::STATUS_VERIFIED => 'success',
                        TransferPaymentSubmission::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('creator.name')->label('Dicatat Oleh'),
                TextColumn::make('verified_at')->label('Diverifikasi')->dateTime('d M Y H:i')->placeholder('—'),
                TextColumn::make('verifier.name')->label('Diverifikasi Oleh')->placeholder('—'),
                TextColumn::make('rejected_at')->label('Ditolak')->dateTime('d M Y H:i')->placeholder('—'),
                TextColumn::make('rejecter.name')->label('Ditolak Oleh')->placeholder('—'),
            ])
            ->recordActions([
                Action::make('proof')
                    ->label('Lihat Bukti')
                    ->icon('heroicon-o-photo')
                    ->color('gray')
                    ->url(fn (TransferPaymentSubmission $record): ?string => filled($record->proof_path)
                        ? route('owner.transfer-payment-proofs.show', $record)
                        : null)
                    ->openUrlInNewTab()
                    ->visible(fn (TransferPaymentSubmission $record): bool => filled($record->proof_path)),
                Action::make('verify')
                    ->label('Verifikasi')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Verifikasi pembayaran transfer')
                    ->modalDescription('Pastikan mutasi rekening dan nominal sudah sesuai. Sistem akan membuat entri ledger dan jurnal bank.')
                    ->visible(fn (TransferPaymentSubmission $record): bool => $record->status === TransferPaymentSubmission::STATUS_PENDING)
                    ->action(function (TransferPaymentSubmission $record): void {
                        try {
                            app(VerifyTransferPayment::class)->handle($record, Auth::user());

                            Notification::make()->title('Transfer berhasil diverifikasi dan dicatat')->success()->send();
                        } catch (DomainException $exception) {
                            Notification::make()->title('Transfer belum dapat diverifikasi')->body($exception->getMessage())->danger()->send();
                        }
                    }),
                Action::make('reject')
                    ->label('Tolak')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->schema([
                        Textarea::make('reason')->label('Alasan Penolakan')->required()->rows(3)->maxLength(2000),
                    ])
                    ->visible(fn (TransferPaymentSubmission $record): bool => $record->status === TransferPaymentSubmission::STATUS_PENDING)
                    ->action(function (array $data, TransferPaymentSubmission $record): void {
                        try {
                            app(RejectTransferPayment::class)->handle($record, Auth::user(), $data['reason']);

                            Notification::make()->title('Pengajuan transfer ditolak')->success()->send();
                        } catch (DomainException $exception) {
                            Notification::make()->title('Pengajuan belum dapat ditolak')->body($exception->getMessage())->danger()->send();
                        }
                    }),
            ])
            ->stackedOnMobile();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTransferPaymentSubmissions::route('/'),
        ];
    }
}
