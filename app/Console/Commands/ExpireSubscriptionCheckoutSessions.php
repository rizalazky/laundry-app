<?php

namespace App\\Console\\Commands;

use App\\Services\\SubscriptionCheckoutService;
use Illuminate\\Console\\Command;

class ExpireSubscriptionCheckoutSessions extends Command
{
    protected $signature = 'subscriptions:expire-checkout-sessions';

    protected $description = 'Expire checkout sessions that were not confirmed before their validity window';

    public function handle(SubscriptionCheckoutService $checkouts): int
    {
        $expired = $checkouts->expireUnconfirmedSessions();

        $this->info("Expired {$expired} checkout session(s).");

        return self::SUCCESS;
    }
}
