<?php

namespace App\Observers;

use App\Actions\Accounting\EnsureBranchCashAccount;
use App\Models\Branch;

class BranchObserver
{
    public function __construct(
        private EnsureBranchCashAccount $ensureBranchCashAccount,
    ) {}

    public function created(Branch $branch): void
    {
        $this->ensureBranchCashAccount->handle($branch);
    }
}
