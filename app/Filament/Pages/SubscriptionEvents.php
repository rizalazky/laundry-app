<?php

namespace App\Filament\Pages;

use App\Models\SubscriptionEvent;
use App\Models\User;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class SubscriptionEvents extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.subscription-events';

    protected static ?string $slug = 'subscription-events';

    protected static ?string $navigationLabel = 'Subscription Audit';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static string|UnitEnum|null $navigationGroup = 'SaaS Platform';

    protected static ?int $navigationSort = 70;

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
            ->query(SubscriptionEvent::query()->with(['tenant', 'subscription.plan', 'invoice', 'payment', 'actor', 'fromPlan', 'toPlan']))
            ->columns([
                TextColumn::make('occurred_at')
                    ->label('Waktu')
                    ->dateTime('d M Y H:i:s')
                    ->sortable(),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->description(fn (SubscriptionEvent $record): string => 'ID '.$record->tenant_id)
                    ->searchable()
                    ->sortable(),

                TextColumn::make('event_type')
                    ->label('Event')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => str($state ?? 'unknown')->replace('_', ' ')->title())
                    ->searchable()
                    ->sortable(),

                TextColumn::make('from_status')
                    ->label('Perubahan Status')
                    ->formatStateUsing(fn ($state, SubscriptionEvent $record): string => ($record->from_status ?? '—').' → '.($record->to_status ?? '—')),

                TextColumn::make('fromPlan.name')
                    ->label('Paket')
                    ->formatStateUsing(fn ($state, SubscriptionEvent $record): string => ($record->fromPlan?->name ?? '—').' → '.($record->toPlan?->name ?? '—')),

                TextColumn::make('invoice.invoice_number')
                    ->label('Invoice')
                    ->placeholder('—')
                    ->searchable(),

                TextColumn::make('actor.name')
                    ->label('Actor')
                    ->placeholder('System / Gateway'),

                TextColumn::make('metadata')
                    ->label('Metadata')
                    ->state(fn (SubscriptionEvent $record): string => filled($record->metadata)
                        ? (string) json_encode($record->metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                        : '—')
                    ->wrap()
                    ->limit(100)
                    ->copyable()
                    ->toggleable(),
            ])
            ->defaultSort('occurred_at', 'desc')
            ->searchable()
            ->paginated([10, 25, 50]);
    }
}
