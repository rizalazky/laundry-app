<?php

namespace App\Observers;

use App\Actions\Accounting\EnsureBranchCashAccount;
use App\Models\Branch;
use App\Models\ChartOfAccount;

class BranchObserver
{
    public function __construct(
        private EnsureBranchCashAccount $ensureBranchCashAccount,
    ) {}

    public function created(Branch $branch): void
    {
        $this->ensureBranchCashAccount->handle($branch);
    }

    public function updated(Branch $branch): void
    {
        if (! $branch->wasChanged(['name', 'is_active'])) {
            return;
        }

        $account = $this->findSystemCashAccount($branch);

        if ($account === null) {
            return;
        }

        $updates = [];

        if ($branch->wasChanged('name')) {
            $previousDefaultName = $this->defaultAccountName(
                (bool) $branch->is_workshop,
                (string) $branch->getOriginal('name'),
            );

            if ($account->name === $previousDefaultName) {
                $updates['name'] = $this->defaultAccountName(
                    (bool) $branch->is_workshop,
                    (string) $branch->name,
                );
            }
        }

        if ($branch->wasChanged('is_active')) {
            $updates['is_active'] = (bool) $branch->is_active;
        }

        if ($updates !== []) {
            $account->forceFill($updates)->save();
        }
    }

    public function deleted(Branch $branch): void
    {
        if (! $branch->trashed()) {
            return;
        }

        $this->findSystemCashAccount($branch)?->forceFill(['is_active' => false])->save();
    }

    public function restored(Branch $branch): void
    {
        $this->findSystemCashAccount($branch)?->forceFill([
            'is_active' => (bool) $branch->is_active,
        ])->save();
    }

    private function findSystemCashAccount(Branch $branch): ?ChartOfAccount
    {
        return ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $branch->tenant_id)
            ->where('branch_id', $branch->getKey())
            ->where('is_system', true)
            ->first();
    }

    private function defaultAccountName(bool $isWorkshop, string $branchName): string
    {
        return ($isWorkshop ? 'Kas Workshop - ' : 'Kas Outlet - ').$branchName;
    }
}
