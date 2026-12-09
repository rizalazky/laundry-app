<?php

namespace App\Filament\Owner\Resources\CashDrawerRequests;

use App\Actions\Accounting\ReviewCashDrawerRequest;
use App\Filament\Owner\Resources\CashDrawerRequests\Pages\ListCashDrawerRequests;
use App\Models\CashDrawerRequest;
use App\Models\ChartOfAccount;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class CashDrawerRequestResource extends \App\Filament\App\Resources\CashDrawerRequests\CashDrawerRequestResource
{
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->role === 'tenant_owner' && $user->is_active
            && $user->tenant_id !== null && $user->hasPermissionTo('finance.view');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('sourceAccount')
            ->where('tenant_id', Auth::user()?->tenant_id);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('requested_at')->label('Tanggal Pengajuan')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('branch.name')->label('Outlet / Workshop'),
                TextColumn::make('requester.name')->label('Diajukan Oleh'),
                TextColumn::make('amount')->label('Nominal')->money('IDR', locale: 'id', decimalPlaces: 2)->sortable(),
                TextColumn::make('purpose')->label('Keperluan')->limit(55),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        CashDrawerRequest::STATUS_PENDING => 'Menunggu',
                        CashDrawerRequest::STATUS_APPROVED => 'Disetujui',
                        CashDrawerRequest::STATUS_REJECTED => 'Ditolak',
                        CashDrawerRequest::STATUS_FULFILLED => 'Direalisasikan',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        CashDrawerRequest::STATUS_PENDING => 'warning',
                        CashDrawerRequest::STATUS_APPROVED => 'info',
                        CashDrawerRequest::STATUS_REJECTED => 'danger',
                        CashDrawerRequest::STATUS_FULFILLED => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('review_note')->label('Catatan Owner')->limit(40)->placeholder('—'),
                TextColumn::make('sourceAccount.name')
                    ->label('Akun Sumber Dana')
                    ->state(fn (CashDrawerRequest $record): ?string => $record->sourceAccount?->name ?? $record->sourceBank?->bank_name)
                    ->placeholder('—'),
                TextColumn::make('reference_number')->label('Bukti Realisasi')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')->options([
                    CashDrawerRequest::STATUS_PENDING => 'Menunggu',
                    CashDrawerRequest::STATUS_APPROVED => 'Disetujui',
                    CashDrawerRequest::STATUS_REJECTED => 'Ditolak',
                    CashDrawerRequest::STATUS_FULFILLED => 'Direalisasikan',
                ]),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label('Setujui')
                    ->color('success')
                    ->icon('heroicon-o-check-circle')
                    ->visible(fn (CashDrawerRequest $record): bool => $record->status === CashDrawerRequest::STATUS_PENDING
                        && Auth::user()?->hasPermissionTo('finance.manage') === true)
                    ->schema([Textarea::make('review_note')->label('Catatan (opsional)')->rows(2)->maxLength(1000)])
                    ->action(fn (CashDrawerRequest $record, array $data) => app(ReviewCashDrawerRequest::class)->approve(
                        (int) $record->getKey(), $data['review_note'] ?? null,
                    ))
                    ->successNotificationTitle('Permintaan kas disetujui'),
                Action::make('reject')
                    ->label('Tolak')
                    ->color('danger')
                    ->icon('heroicon-o-x-circle')
                    ->visible(fn (CashDrawerRequest $record): bool => $record->status === CashDrawerRequest::STATUS_PENDING
                        && Auth::user()?->hasPermissionTo('finance.manage') === true)
                    ->schema([Textarea::make('review_note')->label('Alasan Penolakan')->rows(3)->required()->maxLength(1000)])
                    ->action(fn (CashDrawerRequest $record, array $data) => app(ReviewCashDrawerRequest::class)->reject(
                        (int) $record->getKey(), (string) $data['review_note'],
                    ))
                    ->successNotificationTitle('Permintaan kas ditolak'),
                Action::make('fulfill')
                    ->label('Realisasikan')
                    ->color('primary')
                    ->icon('heroicon-o-banknotes')
                    ->visible(fn (CashDrawerRequest $record): bool => $record->status === CashDrawerRequest::STATUS_APPROVED
                        && Auth::user()?->hasPermissionTo('finance.manage') === true)
                    ->schema([
                        Select::make('source_coa_id')
                            ->label('Akun Sumber Dana')
                            ->options(fn (): array => ChartOfAccount::withoutGlobalScope('tenant')
                                ->where('tenant_id', Auth::user()?->tenant_id)
                                ->where('is_active', true)
                                ->where('is_group', false)
                                ->where('account_type', 'asset')
                                ->whereNull('branch_id')
                                ->where(function (Builder $query): void {
                                    $query->where('code', '1000')
                                        ->orWhereHas('bankAccounts', fn (Builder $bankQuery) => $bankQuery
                                            ->where('tenant_id', Auth::user()?->tenant_id)
                                            ->where('is_active', true));
                                })
                                ->orderBy('code')
                                ->get()
                                ->mapWithKeys(fn (ChartOfAccount $account): array => [
                                    $account->getKey() => $account->code.' — '.$account->name,
                                ])
                                ->all())
                            ->searchable()
                            ->required(),
                        TextInput::make('reference_number')
                            ->label('Nomor Bukti Transfer / Penyerahan')
                            ->maxLength(100)
                            ->required(),
                    ])
                    ->requiresConfirmation()
                    ->action(fn (CashDrawerRequest $record, array $data) => app(ReviewCashDrawerRequest::class)->fulfill(
                        (int) $record->getKey(),
                        (int) $data['source_coa_id'],
                        (string) $data['reference_number'],
                    ))
                    ->successNotificationTitle('Dana kas laci berhasil direalisasikan dan dijurnal'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListCashDrawerRequests::route('/')];
    }
}
