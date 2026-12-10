<?php

namespace App\Filament\Resources\Tenants\Tables;

use App\Models\Tenant;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

class TenantsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Brand Laundry')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('owner_email')
                    ->label('Email Owner')
                    ->searchable(),

                TextColumn::make('subscription.plan.name')
                    ->label('Paket SaaS')
                    ->placeholder('Belum berlangganan')
                    ->badge()
                    ->sortable(),

                TextColumn::make('subscription.status')
                    ->label('Status Langganan')
                    ->badge()
                    ->placeholder('Belum ada subscription')
                    ->sortable(),

                TextColumn::make('subscription_ends_at')
                    ->label('Masa Trial / Legacy')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—')
                    ->sortable(),

                IconColumn::make('is_active')
                    ->label('Tenant Aktif')
                    ->boolean(),
            ])
            ->filters([
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }
}
