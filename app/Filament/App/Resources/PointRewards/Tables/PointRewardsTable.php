<?php

namespace App\Filament\App\Resources\PointRewards\Tables;

use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PointRewardsTable
{
    public static function configure(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('reward_name')->label('Nama Hadiah')->searchable()->sortable(),
            TextColumn::make('points_required')->label('Poin Dibutuhkan')->numeric()->sortable(),
            TextColumn::make('discount_amount')->label('Voucher Tukar Poin')
                ->formatStateUsing(fn ($state): string => (float) $state > 0 ? 'Rp '.number_format((float) $state, 0, ',', '.') : 'Hadiah barang'),
            TextColumn::make('stock')->label('Stok')->placeholder('Tanpa batas'),
            IconColumn::make('is_active')->label('Aktif')->boolean(),
        ])->recordActions([
            EditAction::make(),
            DeleteAction::make(),
        ]);
    }
}
