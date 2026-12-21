<?php

namespace App\Actions\Accounting;

use App\Models\CapitalMovement;
use App\Models\ChartOfAccount;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;
use Brick\Math\Exception\RoundingNecessaryException;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class RecordCapitalMovement
{
    public function handle(
        int $tenantId,
        string $type,
        int $accountId,
        string|int $amount,
        CarbonInterface $transactedAt,
        ?string $notes = null,
    ): CapitalMovement {
        $authenticatedUserId = Auth::id();
        $user = $authenticatedUserId !== null
            ? User::query()->find($authenticatedUserId)
            : null;

        if ($user === null || ! $user->is_active || $user->role !== 'tenant_owner'
            || (int) $user->tenant_id !== $tenantId || ! $user->hasPermissionTo('finance.manage')) {
            throw new DomainException('Hanya owner aktif dengan izin keuangan yang dapat mencatat setoran modal atau prive.');
        }

        $tenant = Tenant::query()->find($tenantId);

        if ($tenant === null) {
            throw new DomainException('Tenant tidak ditemukan.');
        }

        app(EntitlementService::class)->assertCanWrite($tenant);

        if (! in_array($type, [CapitalMovement::TYPE_MODAL_IN, CapitalMovement::TYPE_PRIVE_OUT], true)) {
            throw new DomainException('Jenis pergerakan modal tidak valid.');
        }

        try {
            $normalizedAmount = BigDecimal::of((string) $amount)->toScale(2);
        } catch (NumberFormatException|RoundingNecessaryException) {
            throw new DomainException('Nominal harus berupa angka dengan maksimal 2 desimal.');
        }

        if (! $normalizedAmount->isGreaterThan(0)) {
            throw new DomainException('Nominal harus lebih besar dari nol.');
        }

        $notes = $notes !== null ? trim($notes) : null;

        return DB::transaction(function () use ($tenantId, $type, $accountId, $normalizedAmount, $transactedAt, $notes, $user): CapitalMovement {
            // Resolve only the tenant's actual cash or registered bank accounts.
            // Locking this COA row serializes concurrent prive submissions against
            // the same source account before its ledger balance is checked.
            $resolvedAccount = app(AccountingAccountResolver::class)->cashOrBank($tenantId, $accountId);

            $cashAccount = ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->whereKey($resolvedAccount->getKey())
                ->where('is_active', true)
                ->where('account_type', 'asset')
                ->where('is_group', false)
                ->lockForUpdate()
                ->first();

            if ($cashAccount === null) {
                throw new DomainException('Pilih akun Kas/Bank aktif milik perusahaan.');
            }

            if ($type === CapitalMovement::TYPE_PRIVE_OUT) {
                // Use a locking/current read for ledger rows. Under MySQL REPEATABLE READ,
                // a normal aggregate may reuse a snapshot created before this request
                // waited for the account lock, missing a concurrent committed withdrawal.
                $entries = DB::table('journal_entries as entries')
                    ->join('journals', 'journals.id', '=', 'entries.journal_id')
                    ->where('entries.tenant_id', $tenantId)
                    ->where('journals.tenant_id', $tenantId)
                    ->where('entries.coa_id', $cashAccount->getKey())
                    ->select(['entries.debit', 'entries.credit'])
                    ->lockForUpdate()
                    ->get();

                // Asset accounts have a debit-normal balance.
                $availableBalance = $entries->reduce(
                    fn (BigDecimal $balance, object $entry): BigDecimal => $balance
                        ->plus((string) $entry->debit)
                        ->minus((string) $entry->credit),
                    BigDecimal::zero(),
                );

                if ($normalizedAmount->isGreaterThan($availableBalance)) {
                    $formattedBalance = $availableBalance->toScale(2)->__toString();
                    [$integerPart, $decimalPart] = explode('.', $formattedBalance, 2);
                    $formattedBalance = preg_replace('/\\B(?=(\\d{3})+(?!\\d))/', '.', $integerPart).','.$decimalPart;

                    throw new DomainException(
                        'Saldo Kas/Bank tidak mencukupi untuk pengambilan prive. Saldo tersedia: Rp '
                        .$formattedBalance.'.'
                    );
                }
            }

            $equityCode = $type === CapitalMovement::TYPE_MODAL_IN ? '3000' : '3100';
            $equityAccount = ChartOfAccount::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->where('code', $equityCode)
                ->where('account_type', 'equity')
                ->where('is_active', true)
                ->first();

            if ($equityAccount === null) {
                throw new DomainException('Akun modal/prive standar belum tersedia atau tidak aktif.');
            }

            $movement = CapitalMovement::withoutGlobalScope('tenant')->create([
                'tenant_id' => $tenantId,
                'coa_id' => $cashAccount->id,
                'type' => $type,
                'amount' => (string) $normalizedAmount,
                'notes' => $notes,
                'transacted_at' => $transactedAt,
                'created_by' => $user->id,
            ]);

            $entries = $type === CapitalMovement::TYPE_MODAL_IN
                ? [
                    ['account_code' => $cashAccount->code, 'debit' => (string) $normalizedAmount, 'credit' => '0.00'],
                    ['account_code' => $equityCode, 'debit' => '0.00', 'credit' => (string) $normalizedAmount],
                ]
                : [
                    ['account_code' => $equityCode, 'debit' => (string) $normalizedAmount, 'credit' => '0.00'],
                    ['account_code' => $cashAccount->code, 'debit' => '0.00', 'credit' => (string) $normalizedAmount],
                ];

            app(CreateJournal::class)->handle(
                tenantId: $tenantId,
                branchId: null,
                journalDate: $transactedAt,
                referenceType: 'capital_movement',
                referenceId: $movement->id,
                description: $type === CapitalMovement::TYPE_MODAL_IN
                    ? 'Setoran modal pemilik'
                    : 'Pengambilan prive pemilik',
                entries: $entries,
                createdBy: (int) $user->id,
            );

            return $movement->load('account', 'creator');
        });
    }
}
