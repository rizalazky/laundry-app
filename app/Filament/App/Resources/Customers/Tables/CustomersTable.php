<?php

namespace App\Filament\App\Resources\Customers\Tables;

use App\Models\Customer;
use App\Support\MoneyFormatter;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

class CustomersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Nama')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('phone')
                    ->label('Telepon')
                    ->searchable()
                    ->getStateUsing(fn (Customer $record): string => $record->hasValidPhone()
                        ? $record->phone
                        : 'Nomor HP belum diisi')
                    ->color(fn (Customer $record): ?string => $record->hasValidPhone() ? null : 'warning')
                    ->icon(fn (Customer $record): ?string => $record->hasValidPhone() ? null : 'heroicon-m-exclamation-triangle'),

                TextColumn::make('email')
                    ->label('Email')
                    ->searchable()
                    ->placeholder('—')
                    ->visibleFrom('md'),

                TextColumn::make('address')
                    ->label('Alamat')
                    ->limit(50)
                    ->placeholder('—')
                    ->visibleFrom('md'),

                TextColumn::make('outstanding_balance')
                    ->label('Piutang')
                    ->getStateUsing(fn (Customer $record): string => $record->outstandingBalance())
                    ->formatStateUsing(fn (string $state): string => 'Rp '.MoneyFormatter::format($state))
                    ->color(fn (string $state): ?string => (float) $state > 0 ? 'danger' : null),

                TextColumn::make('loyalty_points')
                    ->label('Poin')
                    ->suffix(' poin')
                    ->visibleFrom('md'),
            ])
            ->filters([
                // Soft-deleted customers stay recoverable (UAT-073); the
                // filter defaults to hiding them, exactly like before.
                TrashedFilter::make()
                    ->label('Pelanggan terhapus')
                    ->placeholder('Sembunyikan yang terhapus')
                    ->trueLabel('Tampilkan semua')
                    ->falseLabel('Hanya yang terhapus'),
            ])
            ->recordActions([
                EditAction::make()
                    ->visible(fn (Customer $record): bool => ! $record->trashed()),
                DeleteAction::make(),
                RestoreAction::make()
                    ->label('Pulihkan')
                    ->modalHeading('Pulihkan pelanggan')
                    ->modalDescription('Pelanggan akan kembali muncul di daftar dan pilihan order baru, dengan riwayat, deposit, dan poin yang sama.')
                    ->modalSubmitActionLabel('Pulihkan')
                    ->successNotificationTitle('Pelanggan berhasil dipulihkan.')
                    ->using(function (Customer $record): bool {
                        try {
                            return (bool) $record->restore();
                        } catch (ValidationException|UniqueConstraintViolationException $exception) {
                            // e.g. the phone number was reused by a new
                            // customer while this one was deleted. The
                            // saving-event check is not atomic, so a race
                            // can still hit the unique index instead;
                            // surface the same clear message, never SQL.
                            Notification::make()
                                ->title('Pelanggan tidak dapat dipulihkan.')
                                ->body($exception instanceof ValidationException
                                    ? collect($exception->errors())->flatten()->implode(' ')
                                    : 'Nomor telepon / WhatsApp sudah digunakan oleh pelanggan lain.')
                                ->danger()
                                ->send();

                            return false;
                        }
                    }),
            ])
            ->toolbarActions([
                DeleteBulkAction::make(),
                // No bulk restore: mass restore would bypass the duplicate
                // phone check that runs on each record's saving event.
            ])
            ->stackedOnMobile();
    }
}
