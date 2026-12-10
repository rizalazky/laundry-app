<?php

namespace App\Filament\Pages;

use App\Models\SubscriptionEvent;
use App\Models\User;
use App\Services\SubscriptionEventRecorder;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class SubscriptionPaymentReviews extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.subscription-payment-reviews';

    protected static ?string $slug = 'subscription-payment-reviews';

    protected static ?string $navigationLabel = 'Payment Reviews';

    protected static string|\\BackedEnum|null $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static string|UnitEnum|null $navigationGroup = 'SaaS Platform';

    protected static ?int $navigationSort = 60;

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

    /**
     * Return the base query for late successful payments awaiting platform review.
     */
    protected function getPendingReviewQuery(): Builder
    {
        return SubscriptionEvent::query()
            ->where('event_type', 'payment_received')
            ->whereJsonContains('metadata->requires_manual_review', true)
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('subscription_events as review_events')
                    ->whereColumn('review_events.payment_id', 'subscription_events.payment_id')
                    ->where('review_events.event_type', 'late_payment_reviewed');
            })
            ->with(['tenant', 'subscription.plan', 'invoice', 'payment']);
    }

    /**
     * Keep the collection accessor available for existing callers and tests.
     */
    public function getPendingReviewEvents(): Collection
    {
        abort_unless(static::canAccess(), 403);

        return $this->getPendingReviewQuery()
            ->latest('occurred_at')
            ->get();
    }

    public function table(Table $table): Table
    {
        abort_unless(static::canAccess(), 403);

        return $table
            ->query($this->getPendingReviewQuery())
            ->columns([
                TextColumn::make('occurred_at')
                    ->label('Waktu Pembayaran')
                    ->dateTime('d M Y H:i:s')
                    ->sortable(),

                TextColumn::make('tenant.name')
                    ->label('Tenant')
                    ->description(fn (SubscriptionEvent $record): string => 'ID '.$record->tenant_id)
                    ->searchable(),

                TextColumn::make('invoice.invoice_number')
                    ->label('Invoice')
                    ->description(fn (SubscriptionEvent $record): string => $record->invoice?->status ?? 'Invoice unavailable')
                    ->searchable(),

                TextColumn::make('metadata.amount')
                    ->label('Nominal')
                    ->formatStateUsing(fn ($state, SubscriptionEvent $record): string => (string) data_get($record->metadata, 'currency', 'IDR').' '.number_format((float) $state, 2, ',', '.')),

                TextColumn::make('metadata.provider_reference')
                    ->label('Provider Reference')
                    ->copyable()
                    ->placeholder('—'),

                TextColumn::make('metadata.invoice_due_at')
                    ->label('Batas Invoice')
                    ->dateTime('d M Y H:i:s')
                    ->placeholder('—'),
            ])
            ->recordActions([
                Action::make('markReviewed')
                    ->label('Tandai Ditinjau')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalDescription('Tindakan ini hanya mencatat review. Status pembayaran, invoice, dan subscription tidak akan diubah.')
                    ->action(fn (SubscriptionEvent $record) => $this->markReviewed((int) $record->getKey())),
            ])
            ->defaultSort('occurred_at', 'desc')
            ->searchable()
            ->paginated([10, 25, 50]);
    }

    public function markReviewed(int $eventId): void
    {
        abort_unless(static::canAccess(), 403);

        DB::transaction(function () use ($eventId): void {
            $event = SubscriptionEvent::query()
                ->whereKey($eventId)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $event->event_type === 'payment_received'
                    && data_get($event->metadata, 'requires_manual_review') === true
                    && $event->payment_id !== null,
                404,
            );

            $alreadyReviewed = SubscriptionEvent::query()
                ->where('payment_id', $event->payment_id)
                ->where('event_type', 'late_payment_reviewed')
                ->exists();

            if ($alreadyReviewed) {
                return;
            }

            app(SubscriptionEventRecorder::class)->record(
                $event->subscription,
                'late_payment_reviewed',
                [
                    'invoice_id' => $event->invoice_id,
                    'payment_id' => $event->payment_id,
                    'metadata' => [
                        'reviewed_event_id' => $event->getKey(),
                    ],
                    'occurred_at' => now(),
                ],
            );
        });

        Notification::make()
            ->title('Pembayaran ditandai sudah ditinjau')
            ->success()
            ->send();
    }
}
