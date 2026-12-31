<?php

namespace App\Filament\App\Resources\Orders\RelationManagers;

use App\Enums\PaymentType;
use App\Models\Payment;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    protected static ?string $title = 'Riwayat Pembayaran';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('type')
            ->defaultSort('paid_at', 'desc')
            ->columns([
                TextColumn::make('paid_at')
                    ->label('Waktu')
                    ->dateTime('d M Y H:i')
                    ->sortable(),

                TextColumn::make('type')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn (PaymentType $state): string => $state->label())
                    ->color(fn (PaymentType $state): string => $state->color()),

                TextColumn::make('method_name_snapshot')
                    ->label('Metode')
                    ->state(fn (Payment $record): string => $record->methodDisplayName()),

                TextColumn::make('method_details_snapshot')
                    ->label('Detail Metode')
                    ->state(fn (Payment $record): string => implode(' · ', array_filter([
                        $record->method_details_snapshot['bank_name'] ?? null,
                        $record->method_details_snapshot['account_number'] ?? null,
                        $record->method_details_snapshot['account_holder'] ?? null,
                        $record->method_details_snapshot['instructions'] ?? null,
                    ])))
                    ->placeholder('—')
                    ->limit(50),

                TextColumn::make('bank_details_snapshot')
                    ->label('Akun Tujuan')
                    ->state(fn (Payment $record): string => implode(' · ', array_filter([
                        $record->bank_details_snapshot['bank_name'] ?? null,
                        $record->bank_details_snapshot['account_number'] ?? null,
                        $record->bank_details_snapshot['coa_code'] ?? null,
                    ])))
                    ->placeholder('—')
                    ->limit(50),

                TextColumn::make('edc_machine_snapshot')
                    ->label('Mesin EDC')
                    ->state(fn (Payment $record): string => implode(' · ', array_filter([
                        $record->edc_machine_snapshot['terminal_name'] ?? null,
                        $record->edc_machine_snapshot['bank_name'] ?? null,
                        $record->edc_machine_snapshot['account_number'] ?? null,
                    ])))
                    ->placeholder('—')
                    ->limit(50),

                TextColumn::make('amount')
                    ->label('Nominal')
                    ->state(fn (Payment $record): string => $record->type === PaymentType::Refund ? '-'.$record->amount : $record->amount)
                    ->money('IDR', locale: 'id', decimalPlaces: 2),

                TextColumn::make('receiver.name')
                    ->label('Dicatat Oleh')
                    ->placeholder('—'),

                TextColumn::make('reference')
                    ->label('Referensi')
                    ->placeholder('—'),

                TextColumn::make('notes')
                    ->label('Catatan')
                    ->placeholder('—')
                    ->limit(40),
            ])
            ->stackedOnMobile();
    }
}
