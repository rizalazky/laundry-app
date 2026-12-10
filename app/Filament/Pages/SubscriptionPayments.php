<?php

namespace App\Filament\Pages;

use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Support\MoneyFormatter;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class SubscriptionPayments extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.subscription-payments';

    protected static ?string $slug = 'subscription-payments';

    protected static ?string $navigationLabel = 'Transaksi Subscription';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static string|UnitEnum|null $navigationGroup = 'SaaS Platform';

    protected static ?int $navigationSort = 40;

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
            ->query(SubscriptionPayment::query()->with(['tenant', 'invoice']))
            ->columns([
                TextColumn::make('created_at')
                    ->label('Waktu')
                    ->dateTime('d M Y H:i')
                    ->sortable(),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->description(fn (SubscriptionPayment $record): string => $record->tenant?->owner_email ?? '—')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('tenant', fn (Builder $tenantQuery) => $tenantQuery
                        ->where('name', 'like', '%'.$search.'%')
                        ->orWhere('owner_email', 'like', '%'.$search.'%')))
                    ->sortable(),

                TextColumn::make('invoice.invoice_number')
                    ->label('Invoice')
                    ->description(fn (SubscriptionPayment $record): string => $record->invoice?->status ?? 'Invoice unavailable')
                    ->searchable(),

                TextColumn::make('provider')
                    ->label('Provider')
                    ->formatStateUsing(fn (?string $state): string => strtoupper($state ?? '—'))
                    ->description(fn (SubscriptionPayment $record): string => $record->payment_method ?: 'Metode belum tersedia')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('provider_reference')
                    ->label('Referensi Provider')
                    ->searchable()
                    ->copyable()
                    ->placeholder('—'),

                TextColumn::make('amount')
                    ->label('Nominal')
                    ->alignEnd()
                    ->formatStateUsing(fn ($state, SubscriptionPayment $record): string => ($record->invoice?->currency ?? 'IDR').' '.MoneyFormatter::format($state))
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'succeeded' => 'success',
                        'pending' => 'warning',
                        'failed', 'expired' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (?string $state): string => str($state ?? 'unknown')->replace('_', ' ')->title())
                    ->sortable(),

                TextColumn::make('paid_at')
                    ->label('Waktu Bayar')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status pembayaran')
                    ->options([
                        'pending' => 'Menunggu',
                        'succeeded' => 'Berhasil',
                        'failed' => 'Gagal',
                        'expired' => 'Kedaluwarsa',
                    ]),
            ])
            ->defaultSort('created_at', 'desc')
            ->searchable()
            ->paginated([10, 25, 50]);
    }
}
