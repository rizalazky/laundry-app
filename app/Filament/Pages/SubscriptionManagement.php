<?php

namespace App\Filament\Pages;

use App\Models\Subscription;
use App\Models\User;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class SubscriptionManagement extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.subscription-management';

    protected static ?string $slug = 'subscription-management';

    protected static ?string $navigationLabel = 'Subscription Tenants';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static string|UnitEnum|null $navigationGroup = 'SaaS Platform';

    protected static ?int $navigationSort = 20;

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
            ->query(Subscription::query()->with(['tenant', 'plan']))
            ->columns([
                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->description(fn (Subscription $record): string => $record->tenant?->owner_email ?? 'Email owner tidak tersedia')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('tenant', fn (Builder $tenantQuery) => $tenantQuery
                        ->where('name', 'like', '%'.$search.'%')
                        ->orWhere('owner_email', 'like', '%'.$search.'%')))
                    ->sortable(),

                TextColumn::make('plan.name')
                    ->label('Paket')
                    ->description(fn (Subscription $record): string => $record->plan?->code ?? 'Paket tidak tersedia')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('plan', fn (Builder $planQuery) => $planQuery
                        ->where('name', 'like', '%'.$search.'%')
                        ->orWhere('code', 'like', '%'.$search.'%')))
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'active' => 'success',
                        'trialing' => 'info',
                        'past_due' => 'warning',
                        'expired', 'cancelled' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (?string $state): string => str($state ?? 'unknown')->replace('_', ' ')->title())
                    ->sortable(),

                TextColumn::make('trial_starts_at')
                    ->label('Mulai Trial')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('trial_ends_at')
                    ->label('Trial Berakhir')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('current_period_start')
                    ->label('Periode Berbayar')
                    ->dateTime('d M Y')
                    ->placeholder('—')
                    ->description(fn (Subscription $record): string => $record->current_period_end?->format('d M Y H:i') ?? '—'),

                TextColumn::make('grace_ends_at')
                    ->label('Grace Period')
                    ->dateTime('d M Y H:i')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('updated_at')
                    ->label('Diperbarui')
                    ->since()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status subscription')
                    ->options([
                        'trialing' => 'Trial',
                        'active' => 'Aktif',
                        'past_due' => 'Menunggak',
                        'expired' => 'Kedaluwarsa',
                        'cancelled' => 'Dibatalkan',
                    ]),
            ])
            ->defaultSort('updated_at', 'desc')
            ->searchable()
            ->paginated([10, 25, 50]);
    }
}
