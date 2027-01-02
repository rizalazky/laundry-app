<?php

namespace App\Filament\App\Resources\Orders\Schemas;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\OrderItem;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class OrderInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Order')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema([
                        TextEntry::make('invoice_no')->label('No. Nota')->copyable(),
                        TextEntry::make('customer.name')->label('Pelanggan'),
                        TextEntry::make('customer.phone')->label('Telepon')->placeholder('—'),
                        TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->formatStateUsing(fn (OrderStatus $state): string => $state->label())
                            ->color(fn (OrderStatus $state): string => $state->color()),
                        TextEntry::make('delivery_confirmation')
                            ->label('Pengantaran')
                            ->state(fn (Order $record): ?string => $record->isDeliveredAwaitingConfirmation()
                                ? 'Diantar — menunggu konfirmasi kasir'
                                : null)
                            ->badge()
                            ->color('info')
                            ->placeholder('—')
                            ->visible(fn (Order $record): bool => $record->isDeliveredAwaitingConfirmation()),
                        TextEntry::make('delivery_recipient')
                            ->label('Diterima Oleh')
                            ->state(fn (Order $record): ?string => $record->completedDeliveryTask()?->recipient_name)
                            ->placeholder('—')
                            ->visible(fn (Order $record): bool => $record->isDeliveredAwaitingConfirmation()),
                        TextEntry::make('delivery_completed_at')
                            ->label('Waktu Diantar')
                            ->state(fn (Order $record): ?string => $record->completedDeliveryTask()?->completed_at?->format('d M Y H:i'))
                            ->placeholder('—')
                            ->visible(fn (Order $record): bool => $record->isDeliveredAwaitingConfirmation()),
                        TextEntry::make('delivery_proof')
                            ->label('Foto Bukti Serah Terima')
                            ->state(fn (Order $record): ?string => $record->completedDeliveryTask()?->proof_photo_path !== null ? 'Lihat foto bukti' : null)
                            ->url(fn (Order $record): ?string => ($task = $record->completedDeliveryTask()) !== null && $task->proof_photo_path !== null
                                ? route('courier-tasks.proof.show', $task)
                                : null)
                            ->openUrlInNewTab()
                            ->placeholder('—')
                            ->visible(fn (Order $record): bool => $record->isDeliveredAwaitingConfirmation()),
                        TextEntry::make('order_date')->label('Tanggal Order')->dateTime('d M Y H:i'),
                        TextEntry::make('due_at')->label('Estimasi Selesai')->dateTime('d M Y H:i')->placeholder('—'),
                        TextEntry::make('notes')->label('Catatan')->placeholder('—')->columnSpanFull(),
                    ]),

                Section::make('Pembatalan')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->visible(fn (Order $record): bool => $record->status === OrderStatus::Cancelled
                        || $record->cancellationRequests()->exists())
                    ->schema([
                        TextEntry::make('cancellation_status')
                            ->label('Status Pembatalan')
                            ->state(fn (Order $record): string => OrderStatus::Cancelled->label())
                            ->badge()
                            ->color(OrderStatus::Cancelled->color())
                            ->visible(fn (Order $record): bool => $record->status === OrderStatus::Cancelled),
                        TextEntry::make('cancelled_by_name')
                            ->label('Dibatalkan Oleh')
                            ->state(fn (Order $record): ?string => $record->cancelledBy?->name)
                            ->placeholder('—')
                            ->visible(fn (Order $record): bool => $record->status === OrderStatus::Cancelled),
                        TextEntry::make('cancelled_at')
                            ->label('Waktu Dibatalkan')
                            ->dateTime('d M Y H:i')
                            ->placeholder('—')
                            ->visible(fn (Order $record): bool => $record->status === OrderStatus::Cancelled),
                        TextEntry::make('cancel_reason')
                            ->label('Alasan Pembatalan')
                            ->placeholder('—')
                            ->columnSpanFull()
                            ->visible(fn (Order $record): bool => $record->status === OrderStatus::Cancelled),
                        RepeatableEntry::make('cancellation_requests_history')
                            ->label('Riwayat Pengajuan Pembatalan')
                            ->columnSpanFull()
                            ->state(fn (Order $record) => $record->cancellationRequests()
                                ->with(['requester', 'reviewer'])
                                ->latest('id')
                                ->get())
                            ->visible(fn (Order $record): bool => $record->cancellationRequests()->exists())
                            ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                            ->schema([
                                TextEntry::make('status')
                                    ->label('Status Pengajuan')
                                    ->badge()
                                    ->formatStateUsing(fn (string $state): string => match ($state) {
                                        OrderCancellationRequest::STATUS_PENDING => 'Menunggu Persetujuan',
                                        OrderCancellationRequest::STATUS_APPROVED => 'Disetujui',
                                        OrderCancellationRequest::STATUS_REJECTED => 'Ditolak',
                                        OrderCancellationRequest::STATUS_SUPERSEDED => 'Digantikan Pembatalan Langsung',
                                        default => $state,
                                    })
                                    ->color(fn (string $state): string => match ($state) {
                                        OrderCancellationRequest::STATUS_PENDING => 'warning',
                                        OrderCancellationRequest::STATUS_APPROVED => 'success',
                                        OrderCancellationRequest::STATUS_REJECTED => 'danger',
                                        default => 'gray',
                                    }),
                                TextEntry::make('requester.name')
                                    ->label('Diajukan Oleh')
                                    ->placeholder('—'),
                                TextEntry::make('requested_at')
                                    ->label('Waktu Pengajuan')
                                    ->dateTime('d M Y H:i')
                                    ->placeholder('—'),
                                TextEntry::make('reason')
                                    ->label('Alasan Pengajuan')
                                    ->placeholder('—')
                                    ->columnSpanFull(),
                                TextEntry::make('reviewer.name')
                                    ->label(fn (OrderCancellationRequest $record): string => match ($record->status) {
                                        OrderCancellationRequest::STATUS_APPROVED => 'Disetujui Oleh',
                                        OrderCancellationRequest::STATUS_REJECTED => 'Ditolak Oleh',
                                        OrderCancellationRequest::STATUS_SUPERSEDED => 'Dibatalkan Langsung Oleh',
                                        default => 'Ditinjau Oleh',
                                    })
                                    ->placeholder('—')
                                    ->visible(fn (OrderCancellationRequest $record): bool => $record->reviewed_by !== null),
                                TextEntry::make('reviewed_at')
                                    ->label('Waktu Peninjauan')
                                    ->dateTime('d M Y H:i')
                                    ->placeholder('—')
                                    ->visible(fn (OrderCancellationRequest $record): bool => $record->reviewed_at !== null),
                                TextEntry::make('review_reason')
                                    ->label(fn (OrderCancellationRequest $record): string => $record->status === OrderCancellationRequest::STATUS_REJECTED
                                        ? 'Alasan Penolakan'
                                        : 'Catatan Peninjauan')
                                    ->placeholder('—')
                                    ->columnSpanFull()
                                    ->visible(fn (OrderCancellationRequest $record): bool => filled($record->review_reason)),
                            ]),
                    ]),

                Section::make('Layanan')
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('items')
                            ->hiddenLabel()
                            ->columns(['default' => 1, 'md' => 2, 'xl' => 4])
                            ->schema([
                                TextEntry::make('service_name')->label('Layanan'),
                                TextEntry::make('quantity')
                                    ->label('Jumlah')
                                    ->formatStateUsing(fn ($state, $record): string => rtrim(rtrim((string) $state, '0'), '.').' '.$record->unit->value),
                                TextEntry::make('unit_price')->label('Harga')->money('IDR', locale: 'id', decimalPlaces: 2),
                                TextEntry::make('subtotal')->label('Subtotal')->money('IDR', locale: 'id', decimalPlaces: 2),
                                TextEntry::make('notes')->label('Instruksi khusus')->placeholder('—')->columnSpanFull(),
                                ViewEntry::make('photos')
                                    ->label('Foto kondisi awal')
                                    ->view('filament.app.resources.orders.item-photos')
                                    ->viewData(fn (OrderItem $record): array => ['item' => $record])
                                    ->columnSpanFull(),
                            ]),
                    ]),

                Section::make('Tagihan')
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema([
                        TextEntry::make('subtotal')->label('Subtotal')->money('IDR', locale: 'id', decimalPlaces: 2),
                        TextEntry::make('discount')->label('Total Diskon')->money('IDR', locale: 'id', decimalPlaces: 2),
                        TextEntry::make('promo_name_snapshot')->label('Promo')->placeholder('—'),
                        TextEntry::make('voucher_code_snapshot')->label('Kode Voucher')->placeholder('—'),
                        TextEntry::make('promo_discount')->label('Diskon Promo')->money('IDR', locale: 'id', decimalPlaces: 2),
                        TextEntry::make('point_reward_name_snapshot')->label('Hadiah Poin')->placeholder('—'),
                        TextEntry::make('points_redeemed')->label('Poin Ditukar'),
                        TextEntry::make('point_discount')->label('Diskon Poin')->money('IDR', locale: 'id', decimalPlaces: 2),
                        TextEntry::make('total')->label('Total')->money('IDR', locale: 'id', decimalPlaces: 2)->weight('bold'),
                        TextEntry::make('paid_amount')->label('Sudah Dibayar')->money('IDR', locale: 'id', decimalPlaces: 2),
                        TextEntry::make('balance_due')
                            ->label('Sisa Tagihan')
                            ->state(fn (Order $record): string => $record->balanceDue())
                            ->money('IDR', locale: 'id', decimalPlaces: 2)
                            ->weight('bold'),
                        TextEntry::make('payment_status')
                            ->label('Status Pembayaran')
                            ->badge()
                            ->formatStateUsing(fn (PaymentStatus $state): string => $state->label())
                            ->color(fn (PaymentStatus $state): string => $state->color()),
                    ]),
            ]);
    }
}
