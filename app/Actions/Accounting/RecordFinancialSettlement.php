<?php

namespace App\Actions\Accounting;

use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\CashSettlement;
use App\Models\ChartOfAccount;
use App\Models\EdcMachine;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\Auth;

class RecordFinancialSettlement
{
    /**
     * Record a cash deposit, EDC settlement, or payment gateway settlement and its balanced journal.
     *
     * For EDC and payment gateways, gross is the customer payment amount, MDR is
     * the fee actually withheld, and net is the amount credited by the bank.
     * The configured MDR percentage is informational and never overwrites
     * actual bank-statement values.
     *
     * @throws DomainException
     */
    public function handle(
        int $tenantId,
        int $branchId,
        string $sourceType,
        ?int $targetBankId,
        string|int $grossAmount,
        string|int $mdrAmount,
        string|int $netAmount,
        CarbonInterface $settledAt,
        ?int $edcMachineId = null,
        ?string $referenceNumber = null,
        ?int $createdBy = null,
        ?string $idempotencyKey = null,
        ?int $targetCoaId = null,
    ): CashSettlement {
        $authenticatedUser = Auth::user();

        if ($authenticatedUser !== null) {
            if ((int) $authenticatedUser->tenant_id !== $tenantId) {
                throw new DomainException('Tenant settlement tidak sesuai dengan tenant pengguna.');
            }

            if ($createdBy !== null && (int) $createdBy !== (int) $authenticatedUser->getKey()) {
                throw new DomainException('Pengguna pencatat settlement harus sesuai dengan akun yang sedang login.');
            }

            $createdBy = (int) $authenticatedUser->getKey();
        }

        if (! in_array($sourceType, [
            CashSettlement::SOURCE_OUTLET_CASH,
            CashSettlement::SOURCE_WORKSHOP_CASH,
            CashSettlement::SOURCE_EDC,
            CashSettlement::SOURCE_PAYMENT_GATEWAY,
        ], true)) {
            throw new DomainException('Jenis sumber settlement tidak valid.');
        }

        try {
            $gross = BigDecimal::of((string) $grossAmount)->toScale(2);
            $mdr = BigDecimal::of((string) $mdrAmount)->toScale(2);
            $net = BigDecimal::of((string) $netAmount)->toScale(2);
        } catch (NumberFormatException|RoundingNecessaryException) {
            throw new DomainException('Nominal settlement harus berupa angka dengan maksimal 2 desimal.');
        }

        if ($gross->isLessThanOrEqualTo(0) || $mdr->isLessThan(0) || $net->isLessThanOrEqualTo(0)) {
            throw new DomainException('Gross dan net harus lebih besar dari nol; MDR tidak boleh negatif.');
        }

        if (! $gross->isEqualTo($mdr->plus($net))) {
            throw new DomainException('Gross harus sama dengan MDR ditambah net aktual yang diterima bank.');
        }

        if ($sourceType === CashSettlement::SOURCE_EDC && $edcMachineId === null) {
            throw new DomainException('Mesin EDC wajib dipilih untuk settlement EDC.');
        }

        $isMdrSettlement = in_array($sourceType, [
            CashSettlement::SOURCE_EDC,
            CashSettlement::SOURCE_PAYMENT_GATEWAY,
        ], true);

        if (! $isMdrSettlement && ($edcMachineId !== null || ! $mdr->isZero())) {
            throw new DomainException('Setoran kas tidak boleh menggunakan mesin EDC atau biaya MDR.');
        }

        if ($sourceType === CashSettlement::SOURCE_PAYMENT_GATEWAY && $edcMachineId !== null) {
            throw new DomainException('Settlement payment gateway tidak menggunakan mesin EDC.');
        }

        $referenceNumber = $referenceNumber !== null ? trim($referenceNumber) : null;
        $idempotencyKey = $idempotencyKey !== null ? trim($idempotencyKey) : null;
        $referenceNumber = $referenceNumber === '' ? null : $referenceNumber;
        $idempotencyKey = $idempotencyKey === '' ? null : $idempotencyKey;

        if ($referenceNumber !== null && strlen($referenceNumber) > 100) {
            throw new DomainException('Reference number maksimal 100 karakter.');
        }

        if ($idempotencyKey !== null && strlen($idempotencyKey) > 128) {
            throw new DomainException('Idempotency key maksimal 128 karakter.');
        }

        if ($referenceNumber === null && $idempotencyKey === null) {
            throw new DomainException('Reference number atau idempotency key wajib diisi untuk mencegah pencatatan ganda.');
        }

        $payloadHash = hash('sha256', json_encode([
            'branch_id' => $branchId,
            'source_type' => $sourceType,
            'target_bank_id' => $targetBankId,
            'target_coa_id' => $targetCoaId,
            'gross_amount' => (string) $gross,
            'mdr_amount' => (string) $mdr,
            'net_amount' => (string) $net,
            'settled_at' => $settledAt->format('Y-m-d H:i:s'),
            'edc_machine_id' => $edcMachineId,
            'reference_number' => $referenceNumber,
            'idempotency_key' => $idempotencyKey,
        ], JSON_THROW_ON_ERROR));

        return app(TenantScopedIdempotency::class)->execute(
            modelClass: CashSettlement::class,
            tenantId: $tenantId,
            referenceNumber: $referenceNumber,
            idempotencyKey: $idempotencyKey,
            payloadHash: $payloadHash,
            callback: function () use (
                $tenantId,
                $branchId,
                $sourceType,
                $targetBankId,
                $targetCoaId,
                $gross,
                $mdr,
                $net,
                $settledAt,
                $edcMachineId,
                $referenceNumber,
                $createdBy,
                $idempotencyKey,
                $payloadHash,
            ): CashSettlement {
                app(FinanceActionAuthorization::class)->authorizeBranch($tenantId, $branchId);

                // Serialize settlement attempts per branch so concurrent deposits cannot
                // consume the same clearing balance.
                $branch = Branch::withoutGlobalScope('tenant')
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->whereKey($branchId)
                    ->lockForUpdate()
                    ->first();

                if ($branch === null) {
                    throw new DomainException('Cabang tidak ditemukan, nonaktif, atau bukan milik tenant ini.');
                }

                $expectedWorkshop = $sourceType === CashSettlement::SOURCE_WORKSHOP_CASH;
                $isMdrSettlement = in_array($sourceType, [CashSettlement::SOURCE_EDC, CashSettlement::SOURCE_PAYMENT_GATEWAY], true);

                if (! in_array($sourceType, [CashSettlement::SOURCE_EDC, CashSettlement::SOURCE_PAYMENT_GATEWAY], true)
                    && (bool) $branch->is_workshop !== $expectedWorkshop) {
                    throw new DomainException('Jenis setoran kas tidak sesuai dengan tipe cabang.');
                }

                if ($sourceType === CashSettlement::SOURCE_EDC && $branch->is_workshop) {
                    throw new DomainException('Settlement EDC hanya dapat dicatat untuk cabang outlet.');
                }

                if ($sourceType === CashSettlement::SOURCE_PAYMENT_GATEWAY && $branch->is_workshop) {
                    throw new DomainException('Settlement payment gateway hanya dapat dicatat untuk cabang outlet.');
                }

                $bank = null;

                if ($targetBankId !== null) {
                    $bank = BankAccount::withoutGlobalScope('tenant')
                        ->where('tenant_id', $tenantId)
                        ->where('is_active', true)
                        ->whereKey($targetBankId)
                        ->first();

                    if ($bank === null) {
                        throw new DomainException('Rekening bank tidak ditemukan, nonaktif, atau bukan milik tenant ini.');
                    }
                }

                if ($isMdrSettlement && $bank === null) {
                    throw new DomainException('Settlement EDC dan payment gateway wajib memiliki rekening bank tujuan.');
                }

                $machine = null;

                if ($sourceType === CashSettlement::SOURCE_EDC) {
                    $machine = EdcMachine::withoutGlobalScope('tenant')
                        ->where('tenant_id', $tenantId)
                        ->where('branch_id', $branchId)
                        ->where('bank_account_id', $targetBankId)
                        ->where('is_active', true)
                        ->whereKey($edcMachineId)
                        ->first();

                    if ($machine === null) {
                        throw new DomainException('Mesin EDC harus aktif, terdaftar pada cabang ini, dan terhubung ke rekening tujuan.');
                    }
                }

                $availableBalance = app(GetFinancialClearingBalance::class)->handle(
                    tenantId: $tenantId,
                    branchId: $branchId,
                    sourceType: $sourceType,
                    forUpdate: true,
                );

                if ($gross->isGreaterThan(BigDecimal::of($availableBalance))) {
                    $accountLabel = match ($sourceType) {
                        CashSettlement::SOURCE_EDC => 'saldo EDC belum diselesaikan',
                        CashSettlement::SOURCE_PAYMENT_GATEWAY => 'saldo QRIS / payment gateway belum diselesaikan',
                        default => 'saldo kas laci',
                    };
                    throw new DomainException(
                        'Nominal settlement melebihi '.$accountLabel.' yang tercatat. Saldo tersedia: Rp '
                        .number_format((float) $availableBalance, 2, ',', '.').'.'
                    );
                }

                $resolver = app(AccountingAccountResolver::class);
                $clearingAccount = match ($sourceType) {
                    CashSettlement::SOURCE_EDC => $resolver->system($tenantId, 'edc_clearing'),
                    CashSettlement::SOURCE_PAYMENT_GATEWAY => $resolver->system($tenantId, 'qris_clearing'),
                    default => $resolver->cash($tenantId, $branchId),
                };

                $bankAccount = $bank === null ? null : ChartOfAccount::withoutGlobalScope('tenant')
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->where('is_group', false)
                    ->whereNull('branch_id')
                    ->whereKey($bank->coa_id)
                    ->first();

                $targetAccount = $targetCoaId === null
                    ? $bankAccount
                    : ChartOfAccount::withoutGlobalScope('tenant')
                        ->where('tenant_id', $tenantId)
                        ->where('is_active', true)
                        ->where('is_group', false)
                        ->where('account_type', 'asset')
                        ->whereNull('branch_id')
                        ->whereKey($targetCoaId)
                        ->where(function ($query) use ($tenantId) {
                            $query->where('code', '1000')
                                ->orWhereHas('bankAccounts', fn ($bankQuery) => $bankQuery
                                    ->where('tenant_id', $tenantId)
                                    ->where('is_active', true));
                        })
                        ->first();

                if ($targetAccount === null
                    || $targetAccount->account_type !== 'asset'
                    || $targetAccount->getKey() === $clearingAccount->getKey()) {
                    if ($targetCoaId === null) {
                        throw new DomainException('Akun Kas/EDC Clearing dan rekening bank harus tersedia, aktif, serta bertipe aset.');
                    }

                    throw new DomainException('Akun tujuan harus berupa akun aset aktif milik tenant, berupa Kas Besar Tenant atau COA rekening bank aktif.');
                }

                if ($bankAccount !== null && $bankAccount->getKey() !== $targetAccount->getKey()) {
                    throw new DomainException('COA rekening bank tidak sesuai dengan akun tujuan settlement.');
                }

                $mdrAccount = $mdr->isZero()
                    ? null
                    : $resolver->system($tenantId, 'payment_mdr_expense');

                $clearingCode = $clearingAccount->code;

                if ($mdrAccount !== null && $targetAccount->getKey() === $mdrAccount->getKey()) {
                    throw new DomainException('Akun tujuan tidak boleh menggunakan akun biaya MDR.');
                }

                $settlement = CashSettlement::query()->create([
                    'tenant_id' => $tenantId,
                    'branch_id' => $branchId,
                    'source_type' => $sourceType,
                    'amount' => (string) $gross,
                    'gross_amount' => (string) $gross,
                    'mdr_amount' => (string) $mdr,
                    'net_amount' => (string) $net,
                    'edc_machine_id' => $machine?->getKey(),
                    'target_bank_id' => $bank?->getKey(),
                    'target_coa_id' => $targetAccount->getKey(),
                    'reference_number' => $referenceNumber,
                    'idempotency_key' => $idempotencyKey,
                    'payload_hash' => $payloadHash,
                    'settled_at' => $settledAt,
                    'created_by' => $createdBy ?? Auth::id(),
                ]);

                $entries = [
                    [
                        'account_code' => $targetAccount->code,
                        'debit' => (string) $net,
                        'credit' => '0.00',
                    ],
                ];

                if ($isMdrSettlement && ! $mdr->isZero()) {
                    $entries[] = [
                        'account_code' => $mdrAccount->code,
                        'debit' => (string) $mdr,
                        'credit' => '0.00',
                    ];
                }

                $entries[] = [
                    'account_code' => $clearingCode,
                    'debit' => '0.00',
                    'credit' => (string) $gross,
                ];

                app(CreateJournal::class)->handle(
                    tenantId: $tenantId,
                    branchId: $branchId,
                    journalDate: $settledAt,
                    referenceType: 'cash_settlement',
                    referenceId: $settlement->getKey(),
                    description: match ($sourceType) {
                        CashSettlement::SOURCE_EDC => 'Settlement EDC '.($machine?->terminal_name ?? ''),
                        CashSettlement::SOURCE_PAYMENT_GATEWAY => 'Settlement payment gateway / QRIS',
                        default => 'Setoran kas '.($expectedWorkshop ? 'workshop' : 'outlet'),
                    },
                    entries: $entries,
                    createdBy: $createdBy ?? Auth::id(),
                );

                return $settlement;
        })->load(['branch', 'edcMachine', 'targetBank', 'targetAccount']);
    }

    /**
     * Calculate the configured MDR estimate for display in a form. This is not
     * a substitute for the actual MDR/net amounts on the bank settlement slip.
     */
    public function estimateMdr(string|int $grossAmount, string|int $mdrPercent): string
    {
        try {
            return BigDecimal::of((string) $grossAmount)
                ->multipliedBy(BigDecimal::of((string) $mdrPercent))
                ->dividedBy('100', 2, RoundingMode::HalfUp)
                ->toScale(2)
                ->__toString();
        } catch (NumberFormatException|RoundingNecessaryException) {
            throw new DomainException('Nominal gross atau persentase MDR tidak valid.');
        }
    }
}
