<?php

namespace App\Filament\Owner\Resources\Branches\Tables;

use App\Models\Branch;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class BranchesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label('Kode')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('name')
                    ->label('Nama Lokasi')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('is_workshop')
                    ->label('Jenis')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Workshop' : 'Outlet')
                    ->color(fn (bool $state): string => $state ? 'info' : 'success'),

                TextColumn::make('phone')
                    ->label('Telepon')
                    ->placeholder('—'),

                TextColumn::make('assigned_workshops')
                    ->label('Workshop Ditugaskan')
                    ->state(fn (Branch $record): array => $record->workshops
                        ->pluck('name')
                        ->all())
                    ->listWithLineBreaks()
                    ->limitList(2)
                    ->placeholder('Belum ditentukan'),

                TextColumn::make('default_workshop_name')
                    ->label('Workshop Default')
                    ->state(fn (Branch $record): ?string => $record->defaultWorkshop?->name)
                    ->placeholder('—'),

                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('is_workshop')
                    ->label('Jenis Lokasi')
                    ->options([
                        0 => 'Outlet',
                        1 => 'Workshop',
                    ]),

                TernaryFilter::make('is_active')
                    ->label('Status'),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->defaultSort('name');
    }
}
