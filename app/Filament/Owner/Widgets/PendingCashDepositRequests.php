<?php

namespace App\Filament\Owner\Widgets;

use App\Actions\Accounting\ReviewCashDepositRequest;
use App\Filament\Forms\Components\IdrInput;
use App\Models\CashDepositRequest;
use App\Models\User;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Facades\Auth;

class PendingCashDepositRequests extends TableWidget
{
    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Pengajuan Setoran Kas Menunggu Verifikasi';

    public static function canView(): bool
    {
        $user = Auth::user();

        return $user instanceof User
            && $user->is_active
            && $user->role === 'tenant_owner'
            && $user->tenant_id !== null
            && $user->hasPermissionTo('finance.view');
    }

    public static function canManage(): bool
    {
        $user = Auth::user();
        $tenant = $user?->tenant_id === null
            ? null
            : \\App\\Models\\Tenant::query()->find($user->tenant_id);

        return $user instanceof User
            && $user->is_active
            && $user->role === 'tenant_owner'
            && $user->hasPermissionTo('finance.manage')
            && $tenant !== null
            && app(\\App\\Services\\EntitlementService::class)->canWrite($tenant);
    }

    public function table(Table $table): Table
    {
        $user = Auth::user();

        abort_unless(static::canView(), 403);

        return $table
            ->query(
                CashDepositRequest::withoutGlobalScope('tenant')
                    ->where('tenant_id', $user->tenant_id)
                    ->where('status', CashDepositRequest::STATUS_PENDING)
                    ->with(['branch', 'requester', 'targetAccount'])
                    ->latest('requested_at')
            )
            ->columns([
                TextColumn::make('requested_at')->label('Diajukan')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('branch.name')->label('Outlet / Workshop'),
                TextColumn::make('requester.name')->label('Kasir'),
                TextColumn::make('amount')->label('Nominal')->money('IDR', locale: 'id', decimalPlaces: 2)->sortable(),
                TextColumn::make('targetAccount.code')->label('Kode COA'),
                TextColumn::make('targetAccount.name')->label('Akun Tujuan'),
                TextColumn::make('reference_number')->label('Referensi')->placeholder('—'),
                TextColumn::make('notes')->label('Catatan Kasir')->limit(50)->placeholder('—'),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label('Verifikasi & Setujui')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (): bool => static::canManage())
                    ->schema([
                        IdrInput::make('verified_amount')
                            ->label('Nominal Fisik / Terverifikasi')
                            ->rule('numeric')
                            ->minValue(0.01)
                            ->step('0.01')
                            ->prefix('Rp')
                            ->default(fn (CashDepositRequest $record): string => (string) $record->amount)
                            ->required(),
                        Textarea::make('review_note')
                            ->label('Catatan Owner (opsional)')
                            ->rows(2)
                            ->maxLength(1000),
                    ])
                    ->requiresConfirmation()
                    ->action(function (CashDepositRequest $record, array $data): void {
                        try {
                            app(ReviewCashDepositRequest::class)->post(
                                requestId: (int) $record->getKey(),
                                verifiedAmount: (string) $data['verified_amount'],
                                note: $data['review_note'] ?? null,
                            );

                            Notification::make()
                                ->success()
                                ->title('Setoran disetujui dan settlement berhasil dicatat')
                                ->send();
                        } catch (DomainException $exception) {
                            Notification::make()
                                ->danger()
                                ->title('Setoran gagal diproses')
                                ->body($exception->getMessage())
                                ->send();
                        }
                    }),
                Action::make('reject')
                    ->label('Tolak')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (): bool => Auth::user()?->hasPermissionTo('finance.manage') === true)
                    ->schema([
                        Textarea::make('review_note')
                            ->label('Alasan Penolakan')
                            ->rows(3)
                            ->required()
                            ->maxLength(1000),
                    ])
                    ->action(function (CashDepositRequest $record, array $data): void {
                        try {
                            app(ReviewCashDepositRequest::class)->reject(
                                (int) $record->getKey(),
                                (string) $data['review_note'],
                            );

                            Notification::make()
                                ->success()
                                ->title('Pengajuan setoran ditolak')
                                ->send();
                        } catch (DomainException $exception) {
                            Notification::make()
                                ->danger()
                                ->title('Penolakan gagal')
                                ->body($exception->getMessage())
                                ->send();
                        }
                    }),
            ])
            ->emptyStateHeading('Tidak ada pengajuan setoran yang menunggu verifikasi')
            ->emptyStateDescription('Pengajuan baru dari kasir akan muncul di bagian ini.');
    }
}
