<?php

namespace App\\Console\\Commands;

use App\\Actions\\Accounting\\EnsureBranchCashAccount;
use App\\Models\\Branch;
use Illuminate\\Console\\Command;

class ProvisionBranchCashAccounts extends Command
{
    protected $signature = 'accounting:provision-branch-cash-accounts {--tenant= : Limit provisioning to one tenant ID}';

    protected $description = 'Provision cash posting accounts for existing outlets and workshops';

    public function handle(EnsureBranchCashAccount $ensureBranchCashAccount): int
    {
        $processed = 0;

        $branches = Branch::withoutGlobalScope('tenant')
            ->orderBy('id');

        if ($this->option('tenant') !== null) {
            $tenantId = filter_var($this->option('tenant'), FILTER_VALIDATE_INT);

            if ($tenantId === false || $tenantId < 1) {
                $this->error('Tenant ID harus berupa bilangan bulat positif.');

                return self::FAILURE;
            }

            $branches->where('tenant_id', $tenantId);
        }

        $branches->chunkById(100, function ($batch) use ($ensureBranchCashAccount, &$processed): void {
            foreach ($batch as $branch) {
                $ensureBranchCashAccount->handle($branch);
                $processed++;
            }
        });

        $this->info("Provisioning akun kas selesai: {$processed} outlet/workshop diproses.");

        return self::SUCCESS;
    }
}
