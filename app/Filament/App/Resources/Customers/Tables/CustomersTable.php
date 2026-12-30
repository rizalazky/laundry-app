<?php

namespace App\Filament\App\Resources\Customers\Tables;

use App\Models\Customer;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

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
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                DeleteBulkAction::make(),
            ])
            ->stackedOnMobile();
    }
}
