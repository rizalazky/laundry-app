<?php

namespace App\Filament\Pages;

use App\Models\SubscriptionInvoice;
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

class SubscriptionInvoices extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.subscription-invoices';

    protected static ?string $slug = 'subscription-invoices';

    protected static ?string $navigationLabel = 'Invoice Subscription';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static string|UnitEnum|null $navigationGroup = 'SaaS Platform';

    protected static ?int $navigationSort = 30;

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
            ->query(SubscriptionInvoice::query()->with(['tenant', 'subscription.plan']))
            ->columns([
                TextColumn::make('invoice_number')
                    ->label('Invoice')
                    ->searchable()
                    ->copyable()
                    ->sortable()
                    ->description(fn (SubscriptionInvoice $record): string => $record->created_at?->format('d M Y H:i') ?? '—'),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->description(fn (SubscriptionInvoice $record): string => $record->tenant?->owner_email ?? '—')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('tenant', fn (Builder $tenantQuery) => $tenantQuery
                        ->where('name', 'like', '%'.$search.'%')
                        ->orWhere('owner_email', 'like', '%'.$search.'%')))
                    ->sortable(),

                TextColumn::make('type')
                    ->label('Jenis')
                    ->formatStateUsing(fn (?string $state): string => str($state ?? '—')->replace('_', ' ')->title())
                    ->description(fn (SubscriptionInvoice $record): string => $record->plan_name_snapshot.' · '.str($record->billing_interval)->title())
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('plan_name_snapshot', 'like', '%'.$search.'%')),

                TextColumn::make('period_start')
                    ->label('Periode layanan')
                    ->dateTime('d M Y')
                    ->description(fn (SubscriptionInvoice $record): string => 's.d. '.$record->period_end?->format('d M Y'))
                    ->sortable(),

                TextColumn::make('total_amount')
                    ->label('Total')
                    ->alignEnd()
                    ->formatStateUsing(fn ($state, SubscriptionInvoice $record): string => $record->currency.' '.MoneyFormatter::format($state))
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'paid' => 'success',
                        'issued', 'pending' => 'warning',
                        'expired' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (?string $state): string => str($state ?? 'unknown')->replace('_', ' ')->title())
                    ->sortable(),

                TextColumn::make('due_at')
                    ->label('Jatuh Tempo')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—')
                    ->description(fn (SubscriptionInvoice $record): string => $record->paid_at
                        ? 'Lunas '.$record->paid_at->format('d M Y H:i')
                        : 'Belum dibayar')
                    ->sortable(),

                TextColumn::make('payments_count')
                    ->label('Percobaan Bayar')
                    ->counts('payments')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status invoice')
                    ->options([
                        'issued' => 'Diterbitkan',
                        'pending' => 'Menunggu pembayaran',
                        'paid' => 'Lunas',
                        'expired' => 'Kedaluwarsa',
                    ]),
            ])
            ->defaultSort('created_at', 'desc')
            ->searchable()
            ->paginated([10, 25, 50]);
    }
}
