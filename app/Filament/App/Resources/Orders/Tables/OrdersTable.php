<?php

namespace App\Filament\App\Resources\Orders\Tables;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('order_date', 'desc')
            ->columns([
                TextColumn::make('invoice_no')
                    ->label('No. Nota')
                    ->searchable()
                    ->sortable()
                    ->copyable(),

                TextColumn::make('customer.name')
                    ->label('Pelanggan')
                    ->searchable(),

                TextColumn::make('customer.phone')
                    ->label('No. HP')
                    ->searchable()
                    ->copyable()
                    ->placeholder('—')
                    ->visibleFrom('md'),

                TextColumn::make('order_source')
                    ->label('Sumber Order')
                    ->badge()
                    ->formatStateUsing(fn (OrderSource $state): string => $state->label())
                    ->color('gray')
                    ->visibleFrom('md'),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (OrderStatus $state): string => $state->label())
                    ->color(fn (OrderStatus $state): string => $state->color()),

                TextColumn::make('delivery_confirmation')
                    ->label('Pengantaran')
                    ->state(fn (Order $record): ?string => $record->isDeliveredAwaitingConfirmation()
                        ? 'Diantar — menunggu konfirmasi'
                        : null)
                    ->badge()
                    ->color('info')
                    ->placeholder('—'),

                TextColumn::make('deadline_status')
                    ->label('Tenggat')
                    ->state(fn (Order $record): string => match (true) {
                        $record->due_at === null => 'Tanpa Tenggat',
                        $record->status->isFinal() => 'Ditutup',
                        $record->due_at->isPast() => 'Terlambat',
                        default => 'Sesuai Jadwal',
                    })
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Terlambat' => 'danger',
                        'Sesuai Jadwal' => 'success',
                        'Tanpa Tenggat' => 'gray',
                        default => 'gray',
                    })
                    ->visibleFrom('md'),

                TextColumn::make('payment_status')
                    ->label('Pembayaran')
                    ->badge()
                    ->formatStateUsing(fn (PaymentStatus $state): string => $state->label())
                    ->color(fn (PaymentStatus $state): string => $state->color())
                    ->visibleFrom('md'),

                TextColumn::make('total')
                    ->label('Total')
                    ->money('IDR', locale: 'id', decimalPlaces: 2)
                    ->sortable(),

                TextColumn::make('paid_amount')
                    ->label('Dibayar')
                    ->money('IDR', locale: 'id', decimalPlaces: 2)
                    ->visibleFrom('md'),

                TextColumn::make('balance_due')
                    ->label('Sisa')
                    ->state(fn (Order $record): string => $record->balanceDue())
                    ->money('IDR', locale: 'id', decimalPlaces: 2)
                    ->visibleFrom('md'),

                TextColumn::make('order_date')
                    ->label('Tanggal')
                    ->dateTime('d M Y H:i')
                    ->sortable()
                    ->visibleFrom('md'),

                TextColumn::make('due_at')
                    ->label('Estimasi Selesai')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('order_source')
                    ->label('Sumber Order')
                    ->options(OrderSource::options()),

                SelectFilter::make('status')
                    ->label('Status')
                    ->options(OrderStatus::options())
                    ->multiple(),

                SelectFilter::make('deadline')
                    ->label('Tenggat')
                    ->options([
                        'overdue' => 'Terlambat',
                        'today' => 'Harus Selesai Hari Ini',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $activeStatuses = array_map(
                            fn (OrderStatus $status): string => $status->value,
                            array_filter(
                                OrderStatus::cases(),
                                fn (OrderStatus $status): bool => ! $status->isFinal(),
                            ),
                        );

                        return match ($data['value'] ?? null) {
                            'overdue' => $query
                                ->whereIn('status', $activeStatuses)
                                ->whereNotNull('due_at')
                                ->where('due_at', '<', now()),
                            'today' => $query
                                ->whereIn('status', $activeStatuses)
                                ->whereBetween('due_at', [now(), today()->endOfDay()]),
                            default => $query,
                        };
                    }),

                SelectFilter::make('payment_status')
                    ->label('Pembayaran')
                    ->options(PaymentStatus::options()),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('receipt')
                    ->label('Nota')
                    ->icon('heroicon-o-printer')
                    ->url(fn (Order $record): string => route('orders.receipt', $record))
                    ->openUrlInNewTab(),
            ])
            ->stackedOnMobile();
    }
}
