<?php

namespace App\Filament\App\Pages;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionCheckoutSession;
use App\Models\SubscriptionCheckoutEvent;
use App\Models\ScheduledSubscriptionPlanChange;
use App\Models\User;
use Brick\Math\BigDecimal;
use App\Services\SubscriptionCheckoutService;
use App\Services\SubscriptionPaymentService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class Billing extends Page implements HasTable
{
    use InteractsWithTable;
    protected string $view = 'filament.app.pages.billing';

    protected static ?string $slug = 'billing';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static string|UnitEnum|null $navigationGroup = 'Keuangan & Laporan';

    protected static ?int $navigationSort = 90;

    public string $billingInterval = 'monthly';

    public ?string $selectedPlanId = null;

    public ?int $checkoutSessionId = null;

    public static function canAccess(): bool
    {
        $user = static::authenticatedActor();

        return $user !== null
            && $user->is_active
            && $user->role === 'tenant_owner'
            && $user->tenant_id !== null
            && $user->tenant !== null;
    }

    private static function authenticatedActor(): ?User
    {
        $authenticatedUserId = Auth::id();

        return $authenticatedUserId === null
            ? null
            : User::query()->find($authenticatedUserId);
    }

    /**
     * Re-check page access for every subsequent Livewire request.
     */
    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $user = static::authenticatedActor();

        abort_unless($user !== null, 403);

        $subscription = Subscription::query()
            ->where('tenant_id', $user->tenant_id)
            ->first();

        $this->selectedPlanId = $subscription ? (string) $subscription->plan_id : null;
    }

    public function startInitialCheckout(): void
    {
        $this->validate([
            'billingInterval' => ['required', 'in:monthly,yearly'],
            'selectedPlanId' => ['required', 'integer', 'exists:plans,id'],
        ]);

        $this->startCheckout((int) $this->selectedPlanId);
    }

    public function purchasePlan(int $planId): void
    {
        $this->startCheckout($planId);
    }

    public function startCheckout(int $planId): void
    {
        $this->validate([
            'billingInterval' => ['required', 'in:monthly,yearly'],
        ]);

        $user = static::authenticatedActor();
        abort_unless($user !== null && static::canAccess(), 403);

        $session = app(SubscriptionCheckoutService::class)->start($planId, $this->billingInterval);
        $this->checkoutSessionId = (int) $session->getKey();

        Notification::make()
            ->title('Review pembelian')
            ->body('Periksa ringkasan paket dan jadwal pembayaran sebelum konfirmasi.')
            ->info()
            ->send();
    }

    public function confirmCheckout(): void
    {
        $user = static::authenticatedActor();
        abort_unless($user !== null && static::canAccess(), 403);
        abort_unless($this->checkoutSessionId !== null, 404);

        $session = app(SubscriptionCheckoutService::class)->confirm($this->checkoutSessionId);

        if (in_array($session->status, ['expired', 'abandoned', 'cancelled'], true)) {
            Notification::make()
                ->title('Sesi checkout tidak lagi aktif')
                ->body('Mulai checkout baru untuk melanjutkan pembelian.')
                ->warning()
                ->send();

            $this->checkoutSessionId = null;

            return;
        }

        if ($session->getAttribute('requires_review')) {
            Notification::make()
                ->title('Harga atau periode berubah')
                ->body('Ringkasan checkout diperbarui. Periksa kembali sebelum melanjutkan.')
                ->warning()
                ->send();

            return;
        }

        if ($session->status === 'scheduled') {
            Notification::make()
                ->title('Downgrade berhasil dijadwalkan')
                ->body('Paket saat ini tetap aktif sampai akhir periode. Invoice dibuat saat periode paket saat ini berakhir.')
                ->success()
                ->send();

            $this->checkoutSessionId = null;

            return;
        }

        Notification::make()
            ->title($session->status === 'paid' ? 'Pembelian berhasil' : 'Invoice berhasil dibuat')
            ->body($session->status === 'paid'
                ? 'Pembayaran telah tervalidasi dan langganan diproses.'
                : 'Invoice tersedia di riwayat invoice. Lanjutkan pembayaran untuk mengaktifkan paket.')
            ->success()
            ->send();

        $this->checkoutSessionId = null;
    }

    public function cancelCheckout(): void
    {
        $user = static::authenticatedActor();
        abort_unless($user !== null && static::canAccess(), 403);

        if ($this->checkoutSessionId !== null) {
            $session = SubscriptionCheckoutSession::query()
                ->where('tenant_id', $user->tenant_id)
                ->whereKey($this->checkoutSessionId)
                ->first();

            if ($session !== null && in_array($session->status, ['review', 'quote_changed'], true)) {
                $fromStatus = $session->status;
                $session->forceFill([
                    'status' => 'cancelled',
                    'cancelled_at' => now(),
                    'last_activity_at' => now(),
                ])->save();

                SubscriptionCheckoutEvent::query()->create([
                    'tenant_id' => $session->tenant_id,
                    'checkout_session_id' => $session->getKey(),
                    'actor_id' => $user->getKey(),
                    'event_type' => 'checkout_cancelled',
                    'from_status' => $fromStatus,
                    'to_status' => 'cancelled',
                    'occurred_at' => now(),
                ]);
            }
        }

        $this->checkoutSessionId = null;
    }

    public function cancelScheduledDowngrade(): void
    {
        $cancelled = app(SubscriptionCheckoutService::class)->cancelScheduledDowngrade();

        Notification::make()
            ->title($cancelled ? 'Downgrade dibatalkan' : 'Tidak ada downgrade yang dapat dibatalkan')
            ->body($cancelled ? 'Paket Anda tetap menggunakan paket saat ini.' : 'Perubahan paket mungkin sudah memasuki proses penagihan.')
            ->color($cancelled ? 'success' : 'warning')
            ->send();
    }

    public function payInvoice(int $invoiceId)
    {
        $user = static::authenticatedActor();
        abort_unless($user !== null && static::canAccess(), 403);

        $invoice = SubscriptionInvoice::query()
            ->where('tenant_id', $user->tenant_id)
            ->findOrFail($invoiceId);

        $payment = app(SubscriptionPaymentService::class)->startPayment($invoice);
        app(SubscriptionCheckoutService::class)->markPaymentPending($invoice);

        if (blank($payment->payment_url)) {
            Notification::make()
                ->title('Link pembayaran belum tersedia')
                ->danger()
                ->send();

            return null;
        }

        return redirect()->away($payment->payment_url);
    }


    public function table(Table $table): Table
    {
        $user = static::authenticatedActor();

        abort_unless($user !== null && static::canAccess(), 403);

        return $table
            ->query(
                SubscriptionInvoice::query()
                    ->with(['payments' => fn ($query) => $query->latest()])
                    ->where('tenant_id', $user->tenant_id),
            )
            ->columns([
                TextColumn::make('invoice_number')
                    ->label('Invoice')
                    ->searchable()
                    ->description(fn (SubscriptionInvoice $record): ?string => $record->created_at?->format('d M Y')),

                TextColumn::make('plan_name_snapshot')
                    ->label('Paket')
                    ->searchable()
                    ->wrap(),

                TextColumn::make('billing_interval')
                    ->label('Periode')
                    ->formatStateUsing(fn (?string $state): string => str($state)->title()),

                TextColumn::make('period_start')
                    ->label('Periode layanan')
                    ->dateTime('d M Y')
                    ->description(fn (SubscriptionInvoice $record): string => 's.d. '.$record->period_end?->format('d M Y'))
                    ->sortable(),

                TextColumn::make('total_amount')
                    ->label('Total')
                    ->formatStateUsing(fn ($state, SubscriptionInvoice $record): string => $record->currency.' '.\App\Support\MoneyFormatter::format($state)),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => str($state)->replace('_', ' ')->title())
                    ->color(fn (?string $state): string => match ($state) {
                        'paid' => 'success',
                        'issued', 'pending' => 'warning',
                        'expired', 'failed', 'cancelled' => 'danger',
                        default => 'gray',
                    })
                    ->description(function (SubscriptionInvoice $record): ?string {
                        $latestPayment = $record->payments->first();

                        return $latestPayment
                            ? 'Pembayaran: '.str($latestPayment->status)->title()
                            : null;
                    }),
            ])
            ->recordActions([
                Action::make('pay')
                    ->label('Bayar')
                    ->button()
                    ->visible(fn (SubscriptionInvoice $record): bool => in_array($record->status, ['issued', 'pending'], true)
                        && (float) $record->total_amount > 0)
                    ->action(fn (SubscriptionInvoice $record) => $this->payInvoice((int) $record->getKey())),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginated([10, 25, 50])
            ->emptyStateHeading('Belum ada invoice')
            ->emptyStateDescription('Invoice akan tersedia setelah Anda mengonfirmasi review pembelian.');
    }

    protected function getViewData(): array
    {
        $user = static::authenticatedActor();

        abort_unless($user !== null, 403);

        $subscription = Subscription::query()
            ->with('plan.features')
            ->where('tenant_id', $user->tenant_id)
            ->first();

        $pendingUpgradeInvoice = SubscriptionInvoice::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('type', 'upgrade')
            ->whereIn('status', ['issued', 'pending'])
            ->latest('id')
            ->first();

        $upgradeBreakdown = null;

        if (
            $pendingUpgradeInvoice !== null
            && $subscription?->plan !== null
            && $subscription->current_period_start !== null
            && $subscription->current_period_end !== null
        ) {
            $currentPrice = $pendingUpgradeInvoice->billing_interval === 'yearly'
                ? $subscription->plan->yearly_price
                : $subscription->plan->monthly_price;

            if ($currentPrice !== null) {
                $targetPrice = BigDecimal::of($pendingUpgradeInvoice->unit_price_snapshot);
                $priceDifference = $targetPrice->minus(BigDecimal::of($currentPrice));
                $totalPeriodSeconds = max(1, (int) $subscription->current_period_start->diffInSeconds($subscription->current_period_end));
                $remainingSeconds = max(0, (int) $pendingUpgradeInvoice->period_start->diffInSeconds($pendingUpgradeInvoice->period_end));

                $upgradeBreakdown = [
                    'invoice' => $pendingUpgradeInvoice,
                    'current_price' => (string) $currentPrice,
                    'target_price' => (string) $targetPrice,
                    'price_difference' => (string) $priceDifference,
                    'remaining_percentage' => round(($remainingSeconds / $totalPeriodSeconds) * 100, 1),
                    'period_end' => $pendingUpgradeInvoice->period_end,
                ];
            }
        }

        $checkoutSession = $this->checkoutSessionId === null
            ? null
            : SubscriptionCheckoutSession::query()
                ->with(['plan', 'invoice'])
                ->where('tenant_id', $user->tenant_id)
                ->find($this->checkoutSessionId);

        $scheduledPlanChange = ScheduledSubscriptionPlanChange::query()
            ->with(['fromPlan', 'toPlan', 'invoice'])
            ->where('tenant_id', $user->tenant_id)
            ->whereIn('status', ['scheduled', 'invoice_created'])
            ->latest('id')
            ->first();

        $gatewayDriver = (string) config('services.payment_gateway.driver');

        return [
            'plans' => Plan::query()
                ->where('is_active', true)
                ->with('features')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(),
            'subscription' => $subscription,
            'upgradeBreakdown' => $upgradeBreakdown,
            'checkoutSession' => $checkoutSession,
            'scheduledPlanChange' => $scheduledPlanChange,
            'gatewayConfigured' => $gatewayDriver === 'midtrans'
                ? filled(config('services.midtrans.server_key'))
                : filled($gatewayDriver),
        ];
    }
}
