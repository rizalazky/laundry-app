<?php

namespace App\Filament\Pages;

use App\Models\SubscriptionCheckoutSession;
use App\Models\User;
use App\Support\MoneyFormatter;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class SubscriptionCheckoutMonitoring extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.subscription-checkout-monitoring';

    protected static ?string $slug = 'subscription-checkout-monitoring';

    protected static ?string $navigationLabel = 'Checkout Subscription';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shopping-cart';

    protected static string|UnitEnum|null $navigationGroup = 'SaaS Platform';

    protected static ?int $navigationSort = 25;

    public static function canAccess(): bool
    {
        $userId = Auth::id();
        $user = $userId === null ? null : User::query()->find($userId);

        return $user !== null
            && $user->is_active
            && $user->role === 'super_admin'
            && $user->tenant_id === null;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);

        return $table
            ->query(SubscriptionCheckoutSession::query()->with(['tenant', 'user', 'plan', 'invoice.payments', 'events.actor'])->withCount('events'))
            ->columns([
                TextColumn::make('created_at')
                    ->label('Mulai')
                    ->dateTime('d M Y H:i')
                    ->sortable(),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->description(fn (SubscriptionCheckoutSession $record): string => $record->tenant?->owner_email ?? '—')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('tenant', fn (Builder $tenantQuery) => $tenantQuery
                        ->where('name', 'like', '%'.$search.'%')
                        ->orWhere('owner_email', 'like', '%'.$search.'%')))
                    ->sortable(),

                TextColumn::make('user.name')
                    ->label('Owner')
                    ->description(fn (SubscriptionCheckoutSession $record): string => $record->user?->email ?? '—')
                    ->searchable(),

                TextColumn::make('plan.name')
                    ->label('Paket')
                    ->description(fn (SubscriptionCheckoutSession $record): string => str($record->change_type)->replace('_', ' ')->title())
                    ->searchable()
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Tahap')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => str($state ?? 'unknown')->replace('_', ' ')->title())
                    ->color(fn (?string $state): string => match ($state) {
                        'paid', 'scheduled' => 'success',
                        'review', 'quote_changed', 'invoice_created', 'payment_pending' => 'warning',
                        'expired', 'abandoned', 'cancelled', 'blocked' => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),

                TextColumn::make('quote_snapshot')
                    ->label('Nilai checkout')
                    ->alignEnd()
                    ->formatStateUsing(fn ($state, SubscriptionCheckoutSession $record): string => ($state['currency'] ?? 'IDR').' '.MoneyFormatter::format($state['amount_due_now'] ?? 0))
                    ->description(fn (SubscriptionCheckoutSession $record): string => ($record->change_type === 'downgrade'
                        ? 'Tagihan saat periode berikutnya: '.($record->quote_snapshot['currency'] ?? 'IDR').' '.MoneyFormatter::format($record->quote_snapshot['next_period_amount'] ?? 0)
                        : 'Dibayar saat konfirmasi'))
                    ->sortable(false),

                TextColumn::make('invoice.invoice_number')
                    ->label('Invoice')
                    ->placeholder('Belum dibuat')
                    ->searchable(),

                TextColumn::make('events_count')
                    ->label('Aktivitas')
                    ->counts('events')
                    ->sortable(),

                TextColumn::make('expires_at')
                    ->label('Kedaluwarsa')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('Detail')
                    ->icon('heroicon-m-eye')
                    ->modalHeading('Detail checkout subscription')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->modalContent(fn (SubscriptionCheckoutSession $record) => view(
                        'filament.pages.partials.subscription-checkout-detail',
                        ['record' => $record],
                    )),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Tahap checkout')
                    ->options([
                        'review' => 'Review',
                        'quote_changed' => 'Perlu review ulang',
                        'invoice_created' => 'Invoice dibuat',
                        'payment_pending' => 'Menunggu pembayaran',
                        'paid' => 'Lunas',
                        'scheduled' => 'Downgrade terjadwal',
                        'cancelled' => 'Dibatalkan',
                        'expired' => 'Kedaluwarsa',
                        'abandoned' => 'Abandoned',
                    ]),
                SelectFilter::make('change_type')
                    ->label('Jenis pembelian')
                    ->options([
                        'initial' => 'Pembelian awal',
                        'upgrade' => 'Upgrade',
                        'downgrade' => 'Downgrade',
                        'renewal' => 'Perpanjangan',
                    ]),
            ])
            ->defaultSort('created_at', 'desc')
            ->searchable()
            ->paginated([10, 25, 50]);
    }
}
