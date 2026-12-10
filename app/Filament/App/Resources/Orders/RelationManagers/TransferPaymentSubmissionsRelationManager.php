<?php

namespace App\Filament\App\Resources\Orders\RelationManagers;

use App\Models\TransferPaymentSubmission;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TransferPaymentSubmissionsRelationManager extends RelationManager
{
    protected static string $relationship = 'transferPaymentSubmissions';

    protected static ?string $title = 'Pengajuan Transfer';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('reference')
            ->defaultSort('submitted_at', 'desc')
            ->columns([
                TextColumn::make('submitted_at')->label('Diajukan')->dateTime('d M Y H:i')->sortable(),
                TextColumn::make('bank_details_snapshot.bank_name')->label('Bank Tujuan'),
                TextColumn::make('bank_details_snapshot.account_number')->label('No. Rekening'),
                TextColumn::make('bank_details_snapshot.coa_code')->label('COA'),
                TextColumn::make('amount')->label('Nominal')->money('IDR', locale: 'id', decimalPlaces: 2),
                TextColumn::make('reference')->label('No. Referensi')->placeholder('—'),
                TextColumn::make('notes')->label('Keterangan')->placeholder('—')->limit(80),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        TransferPaymentSubmission::STATUS_PENDING => 'Menunggu Verifikasi',
                        TransferPaymentSubmission::STATUS_VERIFYING => 'Sedang Diverifikasi',
                        TransferPaymentSubmission::STATUS_VERIFIED => 'Terverifikasi',
                        TransferPaymentSubmission::STATUS_REJECTED => 'Ditolak',
                        default => $state,
                    })
                    ->color(fn (string $state): string => match ($state) {
                        TransferPaymentSubmission::STATUS_PENDING, TransferPaymentSubmission::STATUS_VERIFYING => 'warning',
                        TransferPaymentSubmission::STATUS_VERIFIED => 'success',
                        TransferPaymentSubmission::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('creator.name')->label('Dicatat Oleh'),
                TextColumn::make('verified_at')->label('Diverifikasi')->dateTime('d M Y H:i')->placeholder('—'),
                TextColumn::make('verifier.name')->label('Diverifikasi Oleh')->placeholder('—'),
                TextColumn::make('rejecter.name')->label('Ditolak Oleh')->placeholder('—'),
                TextColumn::make('rejection_reason')->label('Alasan Penolakan')->placeholder('—')->limit(60),
            ])
            ->stackedOnMobile();
    }
}
