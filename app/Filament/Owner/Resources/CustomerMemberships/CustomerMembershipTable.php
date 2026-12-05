<?php

namespace App\Filament\Owner\Resources\CustomerMemberships;

use App\Models\CustomerMembership;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CustomerMembershipTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('customer.name')
                    ->label('Pelanggan')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('customer.phone')
                    ->label('WhatsApp')
                    ->placeholder('—'),

                TextColumn::make('memberTier.name')
                    ->label('Jenis Member')
                    ->sortable(),

                TextColumn::make('started_at')
                    ->label('Mulai')
                    ->dateTime('d M Y H:i')
                    ->sortable(),

                TextColumn::make('expired_at')
                    ->label('Berakhir')
                    ->dateTime('d M Y H:i')
                    ->sortable(),

                TextColumn::make('activatedBy.name')
                    ->label('Diaktifkan oleh')
                    ->placeholder('—'),

                TextColumn::make('activatedAtBranch.name')
                    ->label('Outlet aktivasi')
                    ->placeholder('—'),

                TextColumn::make('activated_at')
                    ->label('Waktu aktivasi')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state, CustomerMembership $record): string => $state === CustomerMembership::STATUS_ACTIVE && $record->expired_at?->isPast()
                        ? 'Kedaluwarsa'
                        : match ($state) {
                            CustomerMembership::STATUS_ACTIVE => 'Aktif',
                            CustomerMembership::STATUS_EXPIRED => 'Kedaluwarsa',
                            CustomerMembership::STATUS_CANCELLED => 'Dibatalkan',
                            CustomerMembership::STATUS_REPLACED => 'Digantikan',
                            default => ucfirst($state),
                        })
                    ->color(fn (string $state, CustomerMembership $record): string => $state === CustomerMembership::STATUS_ACTIVE && $record->expired_at?->isPast()
                        ? 'gray'
                        : match ($state) {
                            CustomerMembership::STATUS_ACTIVE => 'success',
                            CustomerMembership::STATUS_EXPIRED, CustomerMembership::STATUS_REPLACED => 'gray',
                            CustomerMembership::STATUS_CANCELLED => 'danger',
                            default => 'gray',
                        }),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        CustomerMembership::STATUS_ACTIVE => 'Aktif',
                        CustomerMembership::STATUS_EXPIRED => 'Kedaluwarsa',
                        CustomerMembership::STATUS_CANCELLED => 'Dibatalkan',
                        CustomerMembership::STATUS_REPLACED => 'Digantikan',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        CustomerMembership::STATUS_ACTIVE => $query
                            ->where('status', CustomerMembership::STATUS_ACTIVE)
                            ->where('started_at', '<=', now())
                            ->where('expired_at', '>', now()),
                        CustomerMembership::STATUS_EXPIRED => $query->where(function (Builder $expired): void {
                            $expired->where('status', CustomerMembership::STATUS_EXPIRED)
                                ->orWhere(function (Builder $stale): void {
                                    $stale->where('status', CustomerMembership::STATUS_ACTIVE)
                                        ->where('expired_at', '<=', now());
                                });
                        }),
                        CustomerMembership::STATUS_CANCELLED => $query->where('status', CustomerMembership::STATUS_CANCELLED),
                        CustomerMembership::STATUS_REPLACED => $query->where('status', CustomerMembership::STATUS_REPLACED),
                        default => $query,
                    }),
            ]);
    }
}
