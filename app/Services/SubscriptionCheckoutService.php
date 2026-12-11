<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\ScheduledSubscriptionPlanChange;
use App\Models\Subscription;
use App\Models\SubscriptionCheckoutEvent;
use App\Models\SubscriptionCheckoutSession;
use App\Models\SubscriptionInvoice;
use App\Models\Tenant;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SubscriptionCheckoutService
{
    public function __construct(
        private readonly SubscriptionInvoiceService $invoices,
        private readonly SubscriptionInvoiceActivationService $activation,
    ) {
    }

    public function start(int $planId, string $billingInterval): SubscriptionCheckoutSession
    {
        $user = $this->authenticatedOwner();
        $this->validateInterval($billingInterval);

        return DB::transaction(function () use ($user, $planId, $billingInterval): SubscriptionCheckoutSession {
            $tenant = Tenant::withoutGlobalScopes()->findOrFail($user->tenant_id);
            $subscription = Subscription::withoutGlobalScopes()
                ->where('tenant_id', $tenant->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $plan = Plan::query()->where('is_active', true)->findOrFail($planId);

            $scheduledChangeExists = ScheduledSubscriptionPlanChange::query()
                ->where('subscription_id', $subscription->getKey())
                ->whereIn('status', ['scheduled', 'invoice_created'])
                ->exists();

            if ($scheduledChangeExists) {
                throw ValidationException::withMessages([
                    'checkout' => 'Masih ada perubahan paket terjadwal. Batalkan jadwal tersebut sebelum memulai checkout baru.',
                ]);
            }

            $activeSession = SubscriptionCheckoutSession::query()
                ->where('tenant_id', $tenant->getKey())
                ->whereIn('status', ['review', 'quote_changed'])
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if ($activeSession !== null) {
                if (
                    (int) $activeSession->plan_id === (int) $plan->getKey()
                    && $activeSession->billing_interval === $billingInterval
                ) {
                    $activeSession->forceFill(['last_activity_at' => now()])->save();

                    return $activeSession;
                }

                throw ValidationException::withMessages([
                    'checkout' => 'Selesaikan atau batalkan checkout yang sedang berlangsung sebelum memilih paket lain.',
                ]);
            }

            $quote = $this->buildQuote($subscription, $plan, $billingInterval);
            $session = SubscriptionCheckoutSession::query()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenant->getKey(),
                'subscription_id' => $subscription->getKey(),
                'user_id' => $user->getKey(),
                'plan_id' => $plan->getKey(),
                'billing_interval' => $billingInterval,
                'change_type' => $quote['change_type'],
                'status' => 'review',
                'quote_snapshot' => $quote,
                'expires_at' => now()->addMinutes(30),
                'reviewed_at' => now(),
                'last_activity_at' => now(),
            ]);

            $this->recordEvent($session, 'checkout_started', null, 'review');
            $this->recordEvent($session, 'review_opened', 'review', 'review');

            return $session->refresh();
        });
    }

    public function confirm(int $sessionId): SubscriptionCheckoutSession
    {
        $user = $this->authenticatedOwner();

        return DB::transaction(function () use ($user, $sessionId): SubscriptionCheckoutSession {
            $session = SubscriptionCheckoutSession::query()
                ->where('tenant_id', $user->tenant_id)
                ->whereKey($sessionId)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($session->status, ['invoice_created', 'payment_pending', 'paid', 'scheduled'], true)) {
                return $session;
            }

            if (! in_array($session->status, ['review', 'quote_changed'], true)) {
                throw ValidationException::withMessages([
                    'checkout' => 'Checkout ini tidak lagi dapat dikonfirmasi.',
                ]);
            }

            if (! $session->expires_at->isFuture()) {
                $from = $session->status;
                $session->forceFill(['status' => 'expired'])->save();
                $this->recordEvent($session, 'checkout_expired', $from, 'expired');

                return $session->refresh();
            }

            $subscription = Subscription::withoutGlobalScopes()
                ->whereKey($session->subscription_id)
                ->lockForUpdate()
                ->firstOrFail();
            $plan = Plan::query()->where('is_active', true)->findOrFail($session->plan_id);
            $quotedAt = Carbon::parse($session->quote_snapshot['quoted_at'] ?? $session->created_at);
            $freshQuote = $this->buildQuote($subscription, $plan, $session->billing_interval, $quotedAt);

            if (! $this->sameQuote($session->quote_snapshot, $freshQuote)) {
                $from = $session->status;
                $previousQuote = $session->quote_snapshot;
                $session->forceFill([
                    'quote_snapshot' => $freshQuote,
                    'change_type' => $freshQuote['change_type'],
                    'status' => 'quote_changed',
                    'last_activity_at' => now(),
                ])->save();
                $this->recordEvent($session, 'quote_revalidated', $from, 'quote_changed', [
                    'previous_quote' => $previousQuote,
                    'updated_quote' => $freshQuote,
                ]);

                $session->setAttribute('requires_review', true);

                return $session->refresh()->setAttribute('requires_review', true);
            }

            if ($freshQuote['change_type'] === 'downgrade') {
                $openInvoiceExists = SubscriptionInvoice::withoutGlobalScopes()
                    ->where('subscription_id', $subscription->getKey())
                    ->whereIn('status', ['issued', 'pending'])
                    ->exists();

                $paidFuturePurchaseExists = SubscriptionInvoice::withoutGlobalScopes()
                    ->where('subscription_id', $subscription->getKey())
                    ->where('status', 'paid')
                    ->where('period_start', '>', now())
                    ->where('period_end', '>', now())
                    ->exists();

                if ($openInvoiceExists || $paidFuturePurchaseExists) {
                    throw ValidationException::withMessages([
                        'checkout' => 'Selesaikan pembelian paket yang masih berjalan sebelum menjadwalkan downgrade.',
                    ]);
                }

                $existing = ScheduledSubscriptionPlanChange::query()
                    ->where('subscription_id', $subscription->getKey())
                    ->where('status', 'scheduled')
                    ->first();

                if ($existing !== null) {
                    throw ValidationException::withMessages([
                        'checkout' => 'Sudah ada perubahan paket yang dijadwalkan.',
                    ]);
                }

                $scheduled = ScheduledSubscriptionPlanChange::query()->create([
                    'tenant_id' => $session->tenant_id,
                    'subscription_id' => $subscription->getKey(),
                    'from_plan_id' => $subscription->plan_id,
                    'to_plan_id' => $plan->getKey(),
                    'requested_by' => $user->getKey(),
                    'billing_interval' => $session->billing_interval,
                    'effective_at' => $freshQuote['effective_at'],
                    'status' => 'scheduled',
                ]);

                $session->forceFill([
                    'scheduled_plan_change_id' => $scheduled->getKey(),
                    'status' => 'scheduled',
                    'confirmed_at' => now(),
                    'completed_at' => now(),
                    'last_activity_at' => now(),
                ])->save();

                $this->recordEvent($session, 'downgrade_scheduled', 'review', 'scheduled', [
                    'scheduled_change_id' => $scheduled->getKey(),
                    'effective_at' => $scheduled->effective_at->toIso8601String(),
                ]);

                return $session->refresh();
            }

            $invoice = $this->invoices->createCheckoutInvoice(
                $this->tenantFor($session),
                $plan,
                $freshQuote,
            );

            $nextStatus = $invoice->status === 'paid' ? 'paid' : 'invoice_created';
            $session->forceFill([
                'invoice_id' => $invoice->getKey(),
                'status' => $nextStatus,
                'confirmed_at' => now(),
                'completed_at' => $invoice->status === 'paid' ? now() : null,
                'last_activity_at' => now(),
            ])->save();

            $this->recordEvent($session, 'purchase_confirmed', 'review', $nextStatus, [
                'invoice_id' => $invoice->getKey(),
                'invoice_number' => $invoice->invoice_number,
                'total_amount' => $invoice->total_amount,
            ]);

            if ($invoice->status === 'paid') {
                $this->recordEvent($session, 'checkout_paid', $nextStatus, 'paid');
            } else {
                $this->recordEvent($session, 'invoice_created', $nextStatus, $nextStatus, [
                    'invoice_id' => $invoice->getKey(),
                ]);
            }

            return $session->refresh();
        });
    }

    public function markPaymentPending(SubscriptionInvoice $invoice): void
    {
        $session = SubscriptionCheckoutSession::query()->where('invoice_id', $invoice->getKey())->first();

        if ($session === null || in_array($session->status, ['paid', 'scheduled'], true)) {
            return;
        }

        $from = $session->status;
        $session->forceFill(['status' => 'payment_pending', 'last_activity_at' => now()])->save();
        $this->recordEvent($session, 'payment_pending', $from, 'payment_pending');
    }

    public function markInvoicePaid(SubscriptionInvoice $invoice): void
    {
        $session = SubscriptionCheckoutSession::query()->where('invoice_id', $invoice->getKey())->first();

        if ($session !== null && $session->status !== 'paid') {
            $from = $session->status;
            $session->forceFill([
                'status' => 'paid',
                'completed_at' => now(),
                'last_activity_at' => now(),
            ])->save();
            $this->recordEvent($session, 'checkout_paid', $from, 'paid', [
                'invoice_id' => $invoice->getKey(),
            ]);
        }

    }

    public function markScheduledPlanChangeApplied(SubscriptionInvoice $invoice): void
    {
        ScheduledSubscriptionPlanChange::query()
            ->where('invoice_id', $invoice->getKey())
            ->where('status', 'invoice_created')
            ->update(['status' => 'applied', 'applied_at' => now()]);
    }

    public function cancelScheduledDowngrade(): bool
    {
        $user = $this->authenticatedOwner();

        return DB::transaction(function () use ($user): bool {
            $scheduled = ScheduledSubscriptionPlanChange::query()
                ->where('tenant_id', $user->tenant_id)
                ->where('status', 'scheduled')
                ->where('effective_at', '>', now())
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($scheduled === null) {
                return false;
            }

            $scheduled->forceFill([
                'status' => 'cancelled',
                'cancelled_at' => now(),
            ])->save();

            $session = SubscriptionCheckoutSession::query()
                ->where('scheduled_plan_change_id', $scheduled->getKey())
                ->latest('id')
                ->first();

            if ($session !== null) {
                $session->forceFill([
                    'status' => 'cancelled',
                    'cancelled_at' => now(),
                    'last_activity_at' => now(),
                ])->save();
                $this->recordEvent($session, 'downgrade_cancelled', 'scheduled', 'cancelled');
            }

            return true;
        });
    }

    public function createDueDowngradeInvoices(): int
    {
        $created = 0;

        ScheduledSubscriptionPlanChange::query()
            ->where('status', 'scheduled')
            ->where('effective_at', '<=', now())
            ->orderBy('id')
            ->chunkById(100, function ($changes) use (&$created): void {
                foreach ($changes as $change) {
                    $wasCreated = DB::transaction(function () use ($change): bool {
                        $scheduled = ScheduledSubscriptionPlanChange::query()
                            ->whereKey($change->getKey())
                            ->lockForUpdate()
                            ->first();

                        if ($scheduled === null || $scheduled->status !== 'scheduled' || $scheduled->effective_at->isFuture()) {
                            return false;
                        }

                        $existing = SubscriptionInvoice::withoutGlobalScopes()
                            ->where('subscription_id', $scheduled->subscription_id)
                            ->where('plan_id', $scheduled->to_plan_id)
                            ->where('period_start', $scheduled->effective_at)
                            ->whereIn('status', ['issued', 'pending', 'paid'])
                            ->latest('id')
                            ->first();

                        if ($existing !== null) {
                            $scheduled->forceFill([
                                'invoice_id' => $existing->getKey(),
                                'status' => 'invoice_created',
                            ])->save();

                            $session = SubscriptionCheckoutSession::query()
                                ->where('scheduled_plan_change_id', $scheduled->getKey())
                                ->latest('id')
                                ->first();

                            if ($session !== null) {
                                $session->forceFill([
                                    'invoice_id' => $existing->getKey(),
                                    'status' => 'invoice_created',
                                    'last_activity_at' => now(),
                                ])->save();
                            }

                            return false;
                        }

                        $openInvoice = SubscriptionInvoice::withoutGlobalScopes()
                            ->where('subscription_id', $scheduled->subscription_id)
                            ->whereIn('status', ['issued', 'pending'])
                            ->exists();

                        if ($openInvoice) {
                            return false;
                        }

                        $session = SubscriptionCheckoutSession::query()
                            ->where('scheduled_plan_change_id', $scheduled->getKey())
                            ->latest('id')
                            ->first();
                        $quote = $session?->quote_snapshot ?? [];

                        // The downgrade price was accepted during confirmation.
                        // Keep that quote snapshot even if the public plan price changes later.
                        $plan = Plan::query()->find($scheduled->to_plan_id);

                        if ($plan === null) {
                            $scheduled->forceFill(['status' => 'blocked'])->save();

                            return false;
                        }

                        $price = $quote['unit_price'] ?? ($scheduled->billing_interval === 'yearly'
                            ? $plan->yearly_price
                            : $plan->monthly_price);

                        if ($price === null || BigDecimal::of($price)->isLessThan(0)) {
                            $scheduled->forceFill(['status' => 'blocked'])->save();

                            return false;
                        }

                        $periodStart = $scheduled->effective_at;
                        $periodEnd = $scheduled->billing_interval === 'yearly'
                            ? $periodStart->copy()->addYear()
                            : $periodStart->copy()->addMonth();

                        $invoice = SubscriptionInvoice::create([
                            'tenant_id' => $scheduled->tenant_id,
                            'subscription_id' => $scheduled->subscription_id,
                            'plan_id' => $plan->getKey(),
                            'invoice_number' => sprintf('SUB-%d-%s-%s', $scheduled->tenant_id, now()->format('Ymd'), Str::upper(Str::random(8))),
                            'type' => 'renewal',
                            'plan_code_snapshot' => $quote['plan_code'] ?? $plan->code,
                            'plan_name_snapshot' => $quote['plan_name'] ?? $plan->name,
                            'billing_interval' => $scheduled->billing_interval,
                            'unit_price_snapshot' => (string) $price,
                            'subtotal' => (string) $price,
                            'discount_amount' => '0.00',
                            'total_amount' => (string) $price,
                            'currency' => $quote['currency'] ?? $plan->currency,
                            'status' => BigDecimal::of($price)->isZero() ? 'paid' : 'issued',
                            'period_start' => $periodStart,
                            'period_end' => $periodEnd,
                            'due_at' => now()->addHours((int) config('services.subscription.invoice_validity_hours', 24)),
                            'paid_at' => BigDecimal::of($price)->isZero() ? now() : null,
                        ]);

                        $scheduled->forceFill([
                            'invoice_id' => $invoice->getKey(),
                            'status' => $invoice->status === 'paid' ? 'invoice_created' : 'invoice_created',
                        ])->save();

                        if ($session !== null) {
                            $session->forceFill([
                                'invoice_id' => $invoice->getKey(),
                                'status' => 'invoice_created',
                                'last_activity_at' => now(),
                            ])->save();

                            $this->recordEvent($session, 'invoice_created', 'scheduled', 'invoice_created', [
                                'invoice_id' => $invoice->getKey(),
                                'invoice_number' => $invoice->invoice_number,
                            ]);
                        }

                        if ($invoice->status === 'paid') {
                            $this->activation->activateIfDue($invoice);
                            $this->markInvoicePaid($invoice);
                        }

                        return true;
                    });

                    if ($wasCreated) {
                        $created++;
                    }
                }
            });

        return $created;
    }

    public function expireUnconfirmedSessions(): int
    {
        $count = 0;

        SubscriptionCheckoutSession::query()
            ->whereIn('status', ['review', 'quote_changed'])
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById(100, function ($sessions) use (&$count): void {
                foreach ($sessions as $record) {
                    $wasAbandoned = DB::transaction(function () use ($record): bool {
                        $session = SubscriptionCheckoutSession::query()
                            ->whereKey($record->getKey())
                            ->lockForUpdate()
                            ->first();

                        if (
                            $session === null
                            || ! in_array($session->status, ['review', 'quote_changed'], true)
                            || $session->expires_at->isFuture()
                        ) {
                            return false;
                        }

                        $from = $session->status;
                        $session->forceFill(['status' => 'abandoned'])->save();
                        $this->recordEvent($session, 'checkout_abandoned', $from, 'abandoned');

                        return true;
                    });

                    if ($wasAbandoned) {
                        $count++;
                    }
                }
            });

        return $count;
    }

    private function buildQuote(
        Subscription $subscription,
        Plan $plan,
        string $billingInterval,
        ?Carbon $asOf = null,
    ): array {
        $this->validateInterval($billingInterval);
        $asOf ??= now();

        $targetPrice = $billingInterval === 'yearly' ? $plan->yearly_price : $plan->monthly_price;

        if ($targetPrice === null || BigDecimal::of($targetPrice)->isLessThan(0)) {
            throw ValidationException::withMessages([
                'plan' => 'Paket tidak memiliki harga valid untuk periode yang dipilih.',
            ]);
        }

        $periodStart = $subscription->current_period_start;
        $periodEnd = $subscription->current_period_end;
        $currentPlan = $subscription->plan()->first();
        $changeType = 'initial';
        $amountDueNow = BigDecimal::of($targetPrice);
        $nextPeriodAmount = BigDecimal::of($targetPrice);
        $effectiveAt = null;
        $currentPrice = null;
        $priceDifference = null;
        $totalSeconds = null;
        $remainingSeconds = null;
        $proratedSubtotal = null;
        $prorateCredit = null;

        if ($periodStart !== null && $periodEnd !== null && $periodEnd->isFuture()) {
            $currentPrice = $billingInterval === 'yearly' ? $currentPlan?->yearly_price : $currentPlan?->monthly_price;

            $activeInvoice = SubscriptionInvoice::withoutGlobalScopes()
                ->where('subscription_id', $subscription->getKey())
                ->where('status', 'paid')
                ->where('plan_id', $subscription->plan_id)
                ->where('period_start', '<=', $asOf)
                ->where('period_end', '>=', $asOf)
                ->latest('id')
                ->first();

            $activeInterval = $activeInvoice?->billing_interval ?? $billingInterval;

            if ($activeInterval !== $billingInterval) {
                throw ValidationException::withMessages([
                    'billing_interval' => 'Perubahan paket harus menggunakan periode tagihan yang sama dengan paket aktif.',
                ]);
            }

            if ($currentPrice === null) {
                throw ValidationException::withMessages([
                    'plan' => 'Harga paket aktif tidak tersedia untuk periode tagihan ini.',
                ]);
            }

            $comparison = BigDecimal::of($targetPrice)->compareTo(BigDecimal::of($currentPrice));

            if ($comparison > 0) {
                $changeType = 'upgrade';
                $totalSeconds = max(1, (int) $periodStart->diffInSeconds($periodEnd));
                $remainingSeconds = max(0, (int) $asOf->diffInSeconds($periodEnd, false));
                $priceDifference = BigDecimal::of($targetPrice)->minus(BigDecimal::of($currentPrice));
                $amountDueNow = $priceDifference
                    ->multipliedBy((string) $remainingSeconds)
                    ->dividedBy((string) $totalSeconds, 0, RoundingMode::HalfUp)
                    ->toScale(2);
                $prorateCredit = BigDecimal::of($currentPrice)
                    ->multipliedBy((string) $remainingSeconds)
                    ->dividedBy((string) $totalSeconds, 0, RoundingMode::HalfUp)
                    ->toScale(2);
                // Keep the displayed subtotal and credit reconciled to the exact invoice amount.
                $proratedSubtotal = $amountDueNow->plus($prorateCredit)->toScale(2);
            } elseif ($comparison < 0) {
                $changeType = 'downgrade';
                $effectiveAt = $periodEnd;
                $periodStart = $periodEnd;
                $periodEnd = $billingInterval === 'yearly'
                    ? $periodStart->copy()->addYear()
                    : $periodStart->copy()->addMonth();
                $amountDueNow = BigDecimal::zero()->toScale(2);
            } else {
                $changeType = 'renewal';
                $periodStart = $periodEnd;
                $periodEnd = $billingInterval === 'yearly'
                    ? $periodStart->copy()->addYear()
                    : $periodStart->copy()->addMonth();
            }
        } else {
            $candidate = $subscription->current_period_end ?? $subscription->trial_ends_at;
            $periodStart = $candidate !== null && $candidate->isFuture() ? $candidate : $asOf;
            $periodEnd = $billingInterval === 'yearly'
                ? $periodStart->copy()->addYear()
                : $periodStart->copy()->addMonth();
            $changeType = $subscription->current_period_start === null && $subscription->current_period_end === null
                ? 'initial'
                : 'renewal';
        }

        return [
            'quoted_at' => $asOf->toIso8601String(),
            'change_type' => $changeType,
            'plan_id' => $plan->getKey(),
            'plan_code' => $plan->code,
            'plan_name' => $plan->name,
            'billing_interval' => $billingInterval,
            'currency' => $plan->currency,
            'unit_price' => (string) $targetPrice,
            'current_plan_id' => $currentPlan?->getKey(),
            'current_plan_name' => $currentPlan?->name,
            'current_unit_price' => $currentPrice === null ? null : (string) $currentPrice,
            'price_difference' => $priceDifference === null ? null : (string) $priceDifference,
            'prorated_subtotal' => $proratedSubtotal === null ? null : (string) $proratedSubtotal,
            'prorate_credit' => $prorateCredit === null ? null : (string) $prorateCredit,
            'total_period_seconds' => $totalSeconds,
            'remaining_seconds' => $remainingSeconds,
            'amount_due_now' => (string) $amountDueNow,
            'next_period_amount' => (string) $nextPeriodAmount,
            'effective_at' => $effectiveAt?->toIso8601String(),
            'period_start' => $periodStart?->toIso8601String(),
            'period_end' => $periodEnd?->toIso8601String(),
        ];
    }

    private function sameQuote(array $old, array $new): bool
    {
        foreach (['change_type', 'plan_id', 'plan_code', 'plan_name', 'billing_interval', 'currency', 'unit_price', 'current_plan_id', 'current_plan_name', 'current_unit_price', 'prorated_subtotal', 'prorate_credit', 'total_period_seconds', 'remaining_seconds', 'amount_due_now', 'next_period_amount', 'effective_at', 'period_start', 'period_end'] as $key) {
            if (($old[$key] ?? null) !== ($new[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private function tenantFor(SubscriptionCheckoutSession $session): Tenant
    {
        return Tenant::withoutGlobalScopes()->findOrFail($session->tenant_id);
    }

    private function authenticatedOwner(): User
    {
        $user = Auth::user();

        if (
            ! $user instanceof User
            || ! $user->is_active
            || $user->role !== 'tenant_owner'
            || $user->tenant_id === null
        ) {
            throw new AuthorizationException('Hanya owner tenant yang dapat melakukan checkout subscription.');
        }

        return $user;
    }

    private function validateInterval(string $billingInterval): void
    {
        if (! in_array($billingInterval, ['monthly', 'yearly'], true)) {
            throw ValidationException::withMessages([
                'billing_interval' => 'Periode tagihan harus bulanan atau tahunan.',
            ]);
        }
    }

    private function recordEvent(
        SubscriptionCheckoutSession $session,
        string $eventType,
        ?string $fromStatus,
        ?string $toStatus,
        array $metadata = [],
    ): void {
        SubscriptionCheckoutEvent::query()->create([
            'tenant_id' => $session->tenant_id,
            'checkout_session_id' => $session->getKey(),
            'actor_id' => Auth::id(),
            'event_type' => $eventType,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'metadata' => $metadata === [] ? null : $metadata,
            'occurred_at' => now(),
        ]);
    }
}
