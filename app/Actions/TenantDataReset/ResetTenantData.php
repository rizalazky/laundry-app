<?php

namespace App\Actions\TenantDataReset;

use App\Actions\Accounting\EnsureDefaultChartOfAccounts;
use App\Models\ChartOfAccount;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\Tenant;
use App\Models\TenantResetLog;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ResetTenantData
{
    public function availableOpeningBalanceAccounts(int $tenantId): array
    {
        $bankAccountIds = DB::table('bank_accounts')
            ->where('tenant_id', $tenantId)
            ->pluck('coa_id')
            ->all();

        return ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('account_type', 'asset')
            ->where('is_group', false)
            ->where(function ($query) use ($bankAccountIds): void {
                $query->whereIn('code', ['1000', '1010', '1020', '1030'])
                    ->orWhereIn('id', $bankAccountIds)
                    ->orWhereHas('parent', fn ($parent) => $parent->whereIn('code', ['G110', 'G130']));
            })
            ->orderBy('branch_id')
            ->orderBy('code')
            ->lockForUpdate()
            ->get()
            ->all();
    }

    public function handle(User $actor, string $scope, array $openingBalances = []): TenantResetLog
    {
        if (! in_array($scope, [
            TenantResetLog::SCOPE_TRANSACTIONS_ONLY,
            TenantResetLog::SCOPE_FULL_FINANCIALS,
        ], true)) {
            throw new DomainException('Jenis reset tidak dikenal.');
        }

        $tenantId = (int) $actor->tenant_id;

        if (
            $tenantId < 1
            || $actor->role !== 'tenant_owner'
            || ! $actor->is_active
            || ! $actor->hasPermissionTo('finance.manage')
        ) {
            throw new DomainException('Hanya Owner aktif dengan izin finance.manage yang dapat menjalankan reset.');
        }

        $photoFilesToDelete = [];

        $resetLog = DB::transaction(function () use ($actor, $tenantId, $scope, $openingBalances, &$photoFilesToDelete): TenantResetLog {
            $photoFilesToDelete = [];
            Tenant::withoutGlobalScope('tenant')
                ->whereKey($tenantId)
                ->lockForUpdate()
                ->firstOrFail();

            $freshActor = User::withoutGlobalScope('tenant')
                ->whereKey($actor->getKey())
                ->where('tenant_id', $tenantId)
                ->where('role', 'tenant_owner')
                ->where('is_active', true)
                ->first();

            if ($freshActor === null || ! $freshActor->hasPermissionTo('finance.manage')) {
                throw new DomainException('Akses Owner tidak valid untuk tenant ini.');
            }

            $orderIds = DB::table('orders')
                ->where('tenant_id', $tenantId)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            $this->assertNoPendingOperations($tenantId, $scope);

            app(EnsureDefaultChartOfAccounts::class)->handle($tenantId);

            $accounts = $this->availableOpeningBalanceAccounts($tenantId);
            if ($accounts === []) {
                throw new DomainException('Akun kas, bank, QRIS, atau clearing tidak ditemukan. Periksa COA sebelum menjalankan reset.');
            }

            $balancesToRestore = $scope === TenantResetLog::SCOPE_TRANSACTIONS_ONLY
                ? $this->currentBalances($tenantId, $accounts)
                : $this->normalizeOpeningBalances($openingBalances, $accounts);

            $resetLog = TenantResetLog::withoutGlobalScope('tenant')->create([
                'tenant_id' => $tenantId,
                'executed_by' => (int) $freshActor->getKey(),
                'reset_scope' => $scope,
                'records_purged_count' => 0,
                'executed_at' => now(),
                'details' => [],
            ]);

            DB::table('tenant_reset_authorizations')->insert([
                'tenant_id' => $tenantId,
                'executed_by' => (int) $freshActor->getKey(),
                'reset_scope' => $scope,
                'created_at' => now(),
            ]);

            $deleted = [];

            $adjustmentExpenseIds = DB::table('order_adjustments')
                ->where('tenant_id', $tenantId)
                ->whereNotNull('expense_id')
                ->lockForUpdate()
                ->pluck('expense_id')
                ->unique()
                ->values()
                ->all();

            $this->reverseOrderLoyaltyPoints($tenantId, $orderIds, $scope);
            $this->releaseVoucherUsage($tenantId, $orderIds);

            $this->purgeOrderRecords($tenantId, $orderIds, $deleted, $photoFilesToDelete);

            if ($scope === TenantResetLog::SCOPE_FULL_FINANCIALS) {
                $this->purgeFinancialRecords($tenantId, $deleted);
            } else {
                $this->purgeOrderAdjustmentExpenses($tenantId, $adjustmentExpenseIds, $deleted);
                $this->purgeOrderJournals($tenantId, $adjustmentExpenseIds, $deleted);
            }

            $remainingBalances = $scope === TenantResetLog::SCOPE_TRANSACTIONS_ONLY
                ? $this->currentBalances($tenantId, $accounts)
                : [];

            $this->createOpeningBalanceJournals(
                tenantId: $tenantId,
                actorId: (int) $freshActor->getKey(),
                resetLog: $resetLog,
                accounts: $accounts,
                balances: $scope === TenantResetLog::SCOPE_TRANSACTIONS_ONLY
                    ? $this->balanceDifference($balancesToRestore, $remainingBalances)
                    : $balancesToRestore,
            );

            DB::table('tenant_reset_authorizations')
                ->where('tenant_id', $tenantId)
                ->where('executed_by', $freshActor->getKey())
                ->where('reset_scope', $scope)
                ->delete();

            $resetLog->forceFill([
                'records_purged_count' => array_sum($deleted),
                'details' => [
                    'deleted_by_table' => $deleted,
                    'opening_balances' => $balancesToRestore,
                    'balance_policy' => $scope === TenantResetLog::SCOPE_TRANSACTIONS_ONLY
                        ? 'preserve_pre_reset_book_balances'
                        : 'owner_entered_actual_balances',
                ],
            ])->save();

            return $resetLog->refresh();
        }, attempts: 3);

        $this->deleteOrderItemPhotoFiles($photoFilesToDelete);

        return $resetLog;
    }

    private function assertNoPendingOperations(int $tenantId, string $scope): void
    {
        $activeOrders = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->lockForUpdate()
            ->get(['id'])
            ->count();

        if ($activeOrders > 0) {
            throw new DomainException("Reset diblokir: masih ada {$activeOrders} order yang belum selesai atau dibatalkan.");
        }

        $unsettledOrders = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where(function ($query): void {
                $query->where(function ($query): void {
                    $query->where('status', '!=', 'cancelled')
                        ->where('payment_status', '!=', 'paid');
                })->orWhere(function ($query): void {
                    $query->where('status', 'cancelled')
                        ->where('paid_amount', '>', 0);
                });
            })
            ->lockForUpdate()
            ->get(['id'])
            ->count();

        if ($unsettledOrders > 0) {
            throw new DomainException("Reset diblokir: masih ada {$unsettledOrders} order yang belum lunas atau belum menyelesaikan pengembalian pembayaran.");
        }

        $pendingGatewayAttempts = DB::table('order_gateway_payment_attempts')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['creating', 'pending'])
            ->lockForUpdate()
            ->get(['id'])
            ->count();

        if ($pendingGatewayAttempts > 0) {
            throw new DomainException("Reset diblokir: masih ada {$pendingGatewayAttempts} pembayaran gateway yang sedang diproses.");
        }

        $pendingAdjustments = DB::table('order_adjustments')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['pending', 'approved'])
            ->lockForUpdate()
            ->get(['id'])
            ->count();

        if ($pendingAdjustments > 0) {
            throw new DomainException("Reset diblokir: masih ada {$pendingAdjustments} pengajuan penyesuaian/refund yang belum final.");
        }

        $pendingCancellationRequests = DB::table('order_cancellation_requests')
            ->where('tenant_id', $tenantId)
            ->where('status', 'pending')
            ->lockForUpdate()
            ->get(['id'])
            ->count();

        if ($pendingCancellationRequests > 0) {
            throw new DomainException("Reset diblokir: masih ada {$pendingCancellationRequests} permintaan pembatalan order yang menunggu review.");
        }

        $pendingDeposits = DB::table('cash_deposit_requests')
            ->where('tenant_id', $tenantId)
            ->where('status', 'pending')
            ->lockForUpdate()
            ->get(['id'])
            ->count();

        if ($pendingDeposits > 0) {
            throw new DomainException("Reset diblokir: masih ada {$pendingDeposits} setoran kas yang menunggu review Owner.");
        }

        $pendingDrawerRequests = DB::table('cash_drawer_requests')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['pending', 'approved'])
            ->lockForUpdate()
            ->get(['id'])
            ->count();

        if ($pendingDrawerRequests > 0) {
            throw new DomainException("Reset diblokir: masih ada {$pendingDrawerRequests} permintaan kas yang menunggu persetujuan.");
        }

        $gatewayReferences = DB::table('order_gateway_payment_attempts')
            ->where('tenant_id', $tenantId)
            ->pluck('provider_reference')
            ->all();

        $pendingWebhookEvents = $gatewayReferences === []
            ? 0
            : DB::table('order_gateway_webhook_events')
                ->where('tenant_id', $tenantId)
                ->whereIn('provider_reference', $gatewayReferences)
                ->whereIn('status', ['received', 'processing'])
                ->lockForUpdate()
                ->get(['id'])
                ->count();

        if ($pendingWebhookEvents > 0) {
            throw new DomainException("Reset diblokir: masih ada {$pendingWebhookEvents} webhook pembayaran yang belum selesai diproses.");
        }

        if ($scope === TenantResetLog::SCOPE_FULL_FINANCIALS) {
            $customerDeposits = DB::table('customers')
                ->where('tenant_id', $tenantId)
                ->where('deposit_balance', '>', 0)
                ->lockForUpdate()
                ->get(['id'])
                ->count();

            if ($customerDeposits > 0) {
                throw new DomainException("Reset keuangan diblokir: {$customerDeposits} pelanggan masih memiliki saldo deposit. Selesaikan atau kembalikan deposit sebelum reset agar kewajiban pelanggan tidak hilang.");
            }

            $outstandingEmployeeLoans = DB::table('employee_loans')
                ->where('tenant_id', $tenantId)
                ->where('remaining_amount', '>', 0)
                ->lockForUpdate()
                ->get(['id'])
                ->count();

            if ($outstandingEmployeeLoans > 0) {
                throw new DomainException("Reset keuangan diblokir: masih ada {$outstandingEmployeeLoans} pinjaman karyawan dengan saldo terutang. Lunasi atau selesaikan terlebih dahulu.");
            }
        }
    }

    private function reverseOrderLoyaltyPoints(int $tenantId, array $orderIds, string $scope): void
    {
        if ($scope === TenantResetLog::SCOPE_FULL_FINANCIALS) {
            $pointsByCustomer = DB::table('point_logs')
                ->where('tenant_id', $tenantId)
                ->select('customer_id')
                ->selectRaw('SUM(points) as points')
                ->groupBy('customer_id')
                ->get();
        } elseif ($orderIds !== []) {
            $pointsByCustomer = DB::table('point_logs')
                ->where('tenant_id', $tenantId)
                ->whereIn('transaction_id', $orderIds)
                ->select('customer_id')
                ->selectRaw('SUM(points) as points')
                ->groupBy('customer_id')
                ->get();
        } else {
            $pointsByCustomer = collect();
        }

        foreach ($pointsByCustomer as $row) {
            $customer = DB::table('customers')
                ->where('tenant_id', $tenantId)
                ->where('id', $row->customer_id)
                ->first(['loyalty_points']);

            if ($customer !== null) {
                DB::table('customers')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $row->customer_id)
                    ->update([
                        'loyalty_points' => max(0, (int) $customer->loyalty_points - (int) $row->points),
                    ]);
            }
        }
    }

    private function releaseVoucherUsage(int $tenantId, array $orderIds): void
    {
        if ($orderIds === []) {
            return;
        }

        $usage = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $orderIds)
            ->whereNotNull('voucher_id')
            ->select('voucher_id')
            ->selectRaw('COUNT(*) as usage_count')
            ->groupBy('voucher_id')
            ->get();

        foreach ($usage as $row) {
            $voucher = DB::table('vouchers')
                ->where('tenant_id', $tenantId)
                ->where('id', $row->voucher_id)
                ->first(['used_count']);

            if ($voucher !== null) {
                DB::table('vouchers')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $row->voucher_id)
                    ->update([
                        'used_count' => max(0, (int) $voucher->used_count - (int) $row->usage_count),
                    ]);
            }
        }
    }

    private function purgeOrderRecords(int $tenantId, array $orderIds, array &$deleted, array &$photoFilesToDelete): void
    {
        $deleted['mass_invoice_items'] = DB::table('mass_invoice_items')
            ->where('tenant_id', $tenantId)
            ->delete();
        $deleted['mass_invoices'] = DB::table('mass_invoices')
            ->where('tenant_id', $tenantId)
            ->delete();

        if ($orderIds === []) {
            return;
        }

        $attemptReferences = DB::table('order_gateway_payment_attempts')
            ->where('tenant_id', $tenantId)
            ->whereIn('order_id', $orderIds)
            ->pluck('provider_reference')
            ->all();

        $this->deleteWhereIn($deleted, 'order_package_items', 'order_id', $orderIds, $tenantId);
        $this->deleteWhereIn($deleted, 'order_item_stage_assignments', 'order_id', $orderIds, $tenantId);
        $deleted['order_item_progress'] = DB::table('order_item_progress')
            ->where('tenant_id', $tenantId)
            ->whereIn('order_item_id', function ($query) use ($orderIds): void {
                $query->select('id')
                    ->from('order_items')
                    ->whereIn('order_id', $orderIds);
            })
            ->delete();
        $deleted['order_item_status_logs'] = DB::table('order_item_status_logs')
            ->where('tenant_id', $tenantId)
            ->whereIn('order_item_id', function ($query) use ($orderIds): void {
                $query->select('id')
                    ->from('order_items')
                    ->whereIn('order_id', $orderIds);
            })
            ->delete();
        $photoFilesToDelete = DB::table('order_item_photos')
            ->where('tenant_id', $tenantId)
            ->whereIn('order_id', $orderIds)
            ->get(['disk', 'path', 'thumbnail_path'])
            ->map(fn ($photo): array => [
                'disk' => (string) $photo->disk,
                'path' => (string) $photo->path,
                'thumbnail_path' => $photo->thumbnail_path === null ? null : (string) $photo->thumbnail_path,
            ])
            ->all();
        $deleted['order_item_photos'] = DB::table('order_item_photos')
            ->where('tenant_id', $tenantId)
            ->whereIn('order_id', $orderIds)
            ->delete();
        $this->deleteWhereIn($deleted, 'production_logs', 'order_id', $orderIds, $tenantId);
        $this->deleteWhereIn($deleted, 'commission_logs', 'order_id', $orderIds, $tenantId);
        $this->deleteWhereIn($deleted, 'courier_tasks', 'order_id', $orderIds, $tenantId);
        $deleted['order_status_logs'] = DB::table('order_status_logs')
            ->whereIn('order_id', $orderIds)
            ->delete();
        $this->deleteWhereIn($deleted, 'order_cancellation_requests', 'order_id', $orderIds, $tenantId);
        $this->deleteWhereIn($deleted, 'order_adjustments', 'order_id', $orderIds, $tenantId);
        $deleted['loyalty_point_lots'] = DB::table('loyalty_point_lots')
            ->where('tenant_id', $tenantId)
            ->whereIn('transaction_id', $orderIds)
            ->delete();
        $this->deleteWhereIn($deleted, 'point_logs', 'transaction_id', $orderIds, $tenantId);

        if ($attemptReferences !== []) {
            $deleted['order_gateway_webhook_events'] = DB::table('order_gateway_webhook_events')
                ->where('tenant_id', $tenantId)
                ->whereIn('provider_reference', $attemptReferences)
                ->delete();
        }

        $this->deleteWhereIn($deleted, 'order_gateway_payment_attempts', 'order_id', $orderIds, $tenantId);
        $this->deleteWhereIn($deleted, 'order_packages', 'order_id', $orderIds, $tenantId);
        $this->deleteWhereIn($deleted, 'payments', 'order_id', $orderIds, $tenantId);
        $deleted['order_items'] = DB::table('order_items')
            ->whereIn('order_id', $orderIds)
            ->delete();
        $this->deleteWhereIn($deleted, 'orders', 'id', $orderIds, $tenantId);
    }

    /**
     * Remove private order-item media only after the database reset commits.
     *
     * @param  list<array{disk: string, path: string, thumbnail_path: ?string}>  $files
     */
    private function deleteOrderItemPhotoFiles(array $files): void
    {
        foreach ($files as $file) {
            try {
                $disk = Storage::disk($file['disk']);

                foreach ([$file['path'], $file['thumbnail_path']] as $path) {
                    if ($path !== null && $path !== '' && $disk->exists($path) && ! $disk->delete($path)) {
                        Log::warning('Tenant reset could not delete an order-item photo file.', [
                            'disk' => $file['disk'],
                            'path' => $path,
                        ]);
                    }
                }
            } catch (Throwable $exception) {
                Log::warning('Tenant reset failed to clean up an order-item photo file.', [
                    'disk' => $file['disk'],
                    'path' => $file['path'],
                    'exception' => $exception->getMessage(),
                ]);
            }
        }
    }

    private function purgeOrderAdjustmentExpenses(int $tenantId, array $expenseIds, array &$deleted): void
    {
        if ($expenseIds === []) {
            return;
        }

        $deleted['expenses'] = DB::table('expenses')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $expenseIds)
            ->delete();
    }

    private function purgeOrderJournals(int $tenantId, array $expenseIds, array &$deleted): void
    {
        $query = DB::table('journals')->where('tenant_id', $tenantId)
            ->whereIn('reference_type', ['order', 'payment', 'order_cancellation']);

        if ($expenseIds !== []) {
            $query->orWhere(function ($query) use ($tenantId, $expenseIds): void {
                $query->where('tenant_id', $tenantId)
                    ->where('reference_type', 'expense')
                    ->whereIn('reference_id', $expenseIds);
            });
        }

        $journalIds = $query->pluck('id')->all();

        if ($journalIds === []) {
            $deleted['journals'] = 0;
            return;
        }

        $deleted['journal_entries'] = ($deleted['journal_entries'] ?? 0) + DB::table('journal_entries')
            ->where('tenant_id', $tenantId)
            ->whereIn('journal_id', $journalIds)
            ->count();

        $deleted['journals'] = DB::table('journals')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $journalIds)
            ->delete();
    }

    private function purgeFinancialRecords(int $tenantId, array &$deleted): void
    {
        foreach ([
            'cash_deposit_requests',
            'cash_drawer_requests',
            'profit_sharings',
            'employee_loan_repayments',
            'payrolls',
            'employee_loans',
            'cash_settlements',
            'bank_transfers',
            'expenses',
            'capital_movements',
            'point_logs',
        ] as $table) {
            $deleted[$table] = ($deleted[$table] ?? 0) + DB::table($table)
                ->where('tenant_id', $tenantId)
                ->delete();
        }

        $journalIds = DB::table('journals')
            ->where('tenant_id', $tenantId)
            ->pluck('id')
            ->all();

        if ($journalIds !== []) {
            $deleted['journal_entries'] = ($deleted['journal_entries'] ?? 0) + DB::table('journal_entries')
                ->where('tenant_id', $tenantId)
                ->whereIn('journal_id', $journalIds)
                ->count();

            $deleted['journals'] = DB::table('journals')
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $journalIds)
                ->delete();
        } else {
            $deleted['journals'] = 0;
        }

        DB::table('customers')
            ->where('tenant_id', $tenantId)
            ->update(['loyalty_points' => 0]);
    }

    private function deleteWhereIn(array &$deleted, string $table, string $column, array $ids, int $tenantId): void
    {
        $deleted[$table] = DB::table($table)
            ->where('tenant_id', $tenantId)
            ->whereIn($column, $ids)
            ->delete();
    }

    private function currentBalances(int $tenantId, array $accounts): array
    {
        $accountIds = collect($accounts)->pluck('id')->all();

        $rows = DB::table('journal_entries')
            ->join('journals', function ($join) use ($tenantId): void {
                $join->on('journals.id', '=', 'journal_entries.journal_id')
                    ->where('journals.tenant_id', '=', $tenantId);
            })
            ->where('journal_entries.tenant_id', $tenantId)
            ->whereIn('journal_entries.coa_id', $accountIds)
            ->select('journal_entries.coa_id')
            ->selectRaw('SUM(journal_entries.debit - journal_entries.credit) as balance')
            ->groupBy('journal_entries.coa_id')
            ->get()
            ->keyBy('coa_id');

        $balances = [];

        foreach ($accountIds as $accountId) {
            $balance = $rows->get($accountId)?->balance ?? '0.00';
            $balances[(string) $accountId] = (string) BigDecimal::of((string) $balance)->toScale(2, RoundingMode::HalfUp);
        }

        return $balances;
    }

    private function normalizeOpeningBalances(array $input, array $accounts): array
    {
        $allowedIds = collect($accounts)->map(fn (ChartOfAccount $account): string => (string) $account->getKey())->all();
        $normalized = [];

        foreach ($input as $row) {
            if (! is_array($row) || ! isset($row['coa_id'], $row['amount'])) {
                throw new DomainException('Setiap saldo awal wajib memiliki akun dan nominal.');
            }

            $accountId = (string) $row['coa_id'];

            if (! in_array($accountId, $allowedIds, true) || array_key_exists($accountId, $normalized)) {
                throw new DomainException('Akun saldo awal tidak valid atau dipilih lebih dari sekali.');
            }

            try {
                $normalized[$accountId] = (string) BigDecimal::of((string) $row['amount'])->toScale(2);
            } catch (NumberFormatException|RoundingNecessaryException) {
                throw new DomainException('Nominal saldo awal harus berupa angka dengan maksimal 2 desimal.');
            }
        }

        sort($allowedIds);
        $providedIds = array_map('strval', array_keys($normalized));
        sort($providedIds);

        if ($allowedIds !== $providedIds) {
            throw new DomainException('Isi saldo aktual untuk seluruh akun kas dan bank yang tersedia sebelum reset keuangan.');
        }

        return $normalized;
    }

    private function balanceDifference(array $target, array $remaining): array
    {
        $difference = [];

        foreach ($target as $accountId => $amount) {
            $difference[$accountId] = (string) BigDecimal::of($amount)
                ->minus($remaining[$accountId] ?? '0.00')
                ->toScale(2);
        }

        return $difference;
    }

    private function createOpeningBalanceJournals(
        int $tenantId,
        int $actorId,
        TenantResetLog $resetLog,
        array $accounts,
        array $balances,
    ): void {
        $hasNonZeroBalance = collect($balances)->contains(
            fn ($amount): bool => ! BigDecimal::of((string) $amount)->toScale(2)->isZero(),
        );

        if (! $hasNonZeroBalance) {
            return;
        }

        $equity = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('code', '3200')
            ->where('account_type', 'equity')
            ->where('is_group', false)
            ->where('is_active', true)
            ->first();

        if ($equity === null) {
            throw new DomainException('Akun Saldo Laba (3200) tidak tersedia atau tidak aktif; saldo awal tidak dapat diseimbangkan.');
        }

        $accountMap = collect($accounts)->keyBy(fn (ChartOfAccount $account): string => (string) $account->getKey());

        foreach ($balances as $accountId => $rawAmount) {
            $amount = BigDecimal::of((string) $rawAmount)->toScale(2);

            if ($amount->isZero()) {
                continue;
            }

            $account = $accountMap->get((string) $accountId);

            if ($account === null) {
                throw new DomainException('Akun saldo awal tidak lagi tersedia. Muat ulang halaman dan coba lagi.');
            }

            $positive = $amount->isGreaterThan(0);
            $absoluteAmount = (string) $amount->abs();

            $journal = Journal::withoutGlobalScope('tenant')->create([
                'tenant_id' => $tenantId,
                'branch_id' => $account->branch_id,
                'journal_date' => now(),
                'reference_type' => 'tenant_reset_opening_balance_'.$resetLog->getKey(),
                'reference_id' => (int) $account->getKey(),
                'description' => 'Saldo awal setelah reset #'.$resetLog->getKey().' — '.$account->name,
                'created_by' => $actorId,
            ]);

            JournalEntry::withoutGlobalScope('tenant')->create([
                'tenant_id' => $tenantId,
                'journal_id' => $journal->getKey(),
                'coa_id' => $positive ? $account->getKey() : $equity->getKey(),
                'debit' => $positive ? $absoluteAmount : '0.00',
                'credit' => $positive ? '0.00' : $absoluteAmount,
            ]);

            JournalEntry::withoutGlobalScope('tenant')->create([
                'tenant_id' => $tenantId,
                'journal_id' => $journal->getKey(),
                'coa_id' => $positive ? $equity->getKey() : $account->getKey(),
                'debit' => $positive ? '0.00' : $absoluteAmount,
                'credit' => $positive ? $absoluteAmount : '0.00',
            ]);
        }
    }
}
