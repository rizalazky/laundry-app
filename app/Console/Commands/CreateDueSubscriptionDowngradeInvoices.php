<?php

namespace App\\Console\\Commands;

use App\\Services\\SubscriptionCheckoutService;
use Illuminate\\Console\\Command;

class CreateDueSubscriptionDowngradeInvoices extends Command
{
    protected $signature = 'subscriptions:create-due-downgrade-invoices';

    protected $description = 'Create full-price invoices when scheduled subscription downgrades become effective';

    public function handle(SubscriptionCheckoutService $checkouts): int
    {
        $created = $checkouts->createDueDowngradeInvoices();

        $this->info("Created {$created} scheduled downgrade invoice(s).");

        return self::SUCCESS;
    }
}
