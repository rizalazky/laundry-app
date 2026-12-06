<?php

namespace App\\Actions\\PaymentGateways;

use App\\Models\\OrderGatewayWebhookEvent;
use Illuminate\\Support\\Facades\\DB;

class ClaimOrderGatewayWebhookEvent
{
    /**
     * Atomically claim a tenant gateway webhook event for processing.
     */
    public function handle(OrderGatewayWebhookEvent $event): string
    {
        return DB::transaction(function () use ($event): string {
            $lockedEvent = OrderGatewayWebhookEvent::query()
                ->whereKey($event->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($lockedEvent->status, ['processed', 'ignored'], true)) {
                return 'already_processed';
            }

            if (
                $lockedEvent->status === 'processing'
                && $lockedEvent->processing_started_at?->greaterThan(now()->subMinutes(5))
            ) {
                return 'already_processing';
            }

            $lockedEvent->forceFill([
                'status' => 'processing',
                'processing_attempts' => $lockedEvent->processing_attempts + 1,
                'processing_started_at' => now(),
                'last_error' => null,
            ])->save();

            return 'process';
        });
    }
}
