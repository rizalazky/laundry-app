<?php

namespace App\Services;

use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\SubscriptionInvoice;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

class SubscriptionInvoiceActivationService
{
    public function activateIfDue(SubscriptionInvoice|int $invoice): string
    {
        $invoiceId = $invoice instanceof SubscriptionInvoice ? (int) $invoice->getKey() : $invoice;

        return DB::transaction(function () use ($invoiceId): string {
            $lockedInvoice = SubscriptionInvoice::withoutGlobalScopes()
                ->whereKey($invoiceId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedInvoice->status !== 'paid') {
                return 'not_paid';
            }

            app(SubscriptionCheckoutService::class)->markInvoicePaid($lockedInvoice);

            if ($lockedInvoice->period_start->isFuture() && $lockedInvoice->type !== 'initial') {
                return 'scheduled';
            }

            if (! $lockedInvoice->period_end->isFuture()) {
                return 'period_expired';
            }

            $subscription = Subscription::withoutGlobalScopes()
                ->whereKey($lockedInvoice->subscription_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Activation is recorded per invoice in the same transaction, so
            // an invoice that already activated must never apply again. The
            // scheduled reconciliation re-processes every paid invoice in its
            // period; without this guard a superseded upgrade invoice flips
            // the plan back and forth against a newer one (UAT-080).
            $alreadyActivated = SubscriptionEvent::withoutGlobalScopes()
                ->where('invoice_id', $lockedInvoice->getKey())
                ->whereIn('event_type', [
                    'plan_upgraded',
                    'subscription_activated',
                    'plan_changed',
                    'subscription_renewed',
                ])
                ->exists();

            if ($alreadyActivated) {
                app(SubscriptionCheckoutService::class)->markScheduledPlanChangeApplied($lockedInvoice);

                return 'already_activated';
            }

            if (
                (int) $subscription->plan_id === (int) $lockedInvoice->plan_id
                && $subscription->current_period_end?->equalTo($lockedInvoice->period_end)
                && $subscription->status === 'active'
                && ($lockedInvoice->type === 'upgrade'
                    || $subscription->current_period_start?->equalTo($lockedInvoice->period_start))
            ) {
                app(SubscriptionCheckoutService::class)->markScheduledPlanChangeApplied($lockedInvoice);

                return 'already_activated';
            }

            if ($lockedInvoice->type === 'upgrade') {
                if (
                    $subscription->current_period_end === null
                    || ! $subscription->current_period_end->equalTo($lockedInvoice->period_end)
                    || ! $subscription->current_period_end->isFuture()
                ) {
                    return 'stale_upgrade';
                }
            } elseif (
                $subscription->current_period_end !== null
                && $lockedInvoice->period_start->lt($subscription->current_period_end)
            ) {
                return 'period_conflict';
            }

            $fromStatus = $subscription->status;
            $fromPlanId = (int) $subscription->plan_id;
            $toPlanId = (int) ($lockedInvoice->plan_id ?? $subscription->plan_id);
            $hadPaidPeriod = $subscription->current_period_end !== null;

            if ($lockedInvoice->type === 'upgrade') {
                // An upgrade changes entitlements immediately but preserves the
                // original billing period boundaries.
                $subscription->forceFill([
                    'plan_id' => $toPlanId,
                    'status' => 'active',
                    'grace_ends_at' => null,
                ])->save();

                app(SubscriptionEventRecorder::class)->record($subscription, 'plan_upgraded', [
                    'invoice_id' => $lockedInvoice->getKey(),
                    'from_status' => $fromStatus,
                    'to_status' => 'active',
                    'from_plan_id' => $fromPlanId,
                    'to_plan_id' => $toPlanId,
                    'metadata' => [
                        'invoice_number' => $lockedInvoice->invoice_number,
                        'amount' => $lockedInvoice->total_amount,
                        'billing_interval' => $lockedInvoice->billing_interval,
                        'period_end' => $lockedInvoice->period_end->toIso8601String(),
                    ],
                ]);

                return 'activated';
            }

            $subscription->forceFill([
                'plan_id' => $toPlanId,
                'status' => 'active',
                'current_period_start' => $lockedInvoice->period_start,
                'current_period_end' => $lockedInvoice->period_end,
                'grace_ends_at' => null,
            ])->save();

            $tenant = Tenant::withoutGlobalScopes()
                ->whereKey($lockedInvoice->tenant_id)
                ->lockForUpdate()
                ->first();

            if ($tenant !== null) {
                $tenant->forceFill([
                    'subscription_ends_at' => $lockedInvoice->period_end,
                ])->save();
            }

            $eventType = ! $hadPaidPeriod
                ? 'subscription_activated'
                : ($fromPlanId !== $toPlanId ? 'plan_changed' : 'subscription_renewed');

            app(SubscriptionEventRecorder::class)->record($subscription, $eventType, [
                'invoice_id' => $lockedInvoice->getKey(),
                'from_status' => $fromStatus,
                'to_status' => 'active',
                'from_plan_id' => $fromPlanId,
                'to_plan_id' => $toPlanId,
                'metadata' => [
                    'invoice_number' => $lockedInvoice->invoice_number,
                    'invoice_type' => $lockedInvoice->type,
                    'amount' => $lockedInvoice->total_amount,
                    'billing_interval' => $lockedInvoice->billing_interval,
                    'period_start' => $lockedInvoice->period_start->toIso8601String(),
                    'period_end' => $lockedInvoice->period_end->toIso8601String(),
                ],
            ]);

            app(SubscriptionCheckoutService::class)->markScheduledPlanChangeApplied($lockedInvoice);

            return 'activated';
        });
    }
}
