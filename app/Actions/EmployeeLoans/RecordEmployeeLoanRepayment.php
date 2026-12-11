<?php

namespace App\Actions\EmployeeLoans;

use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanRepayment;
use App\Models\User;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class RecordEmployeeLoanRepayment
{
    public function __construct(
        private EmployeeLoanAuthorization $authorization,
        private ResolveEmployeeLoanPostingAccount $resolvePostingAccount,
        private PostEmployeeLoanJournal $postJournal,
    ) {}

    public function handle(
        User $actor,
        int $loanId,
        string|int|float $amount,
        ?Carbon $paidAt = null,
        ?string $notes = null,
        ?int $receivingAccountId = null,
        ?string $idempotencyKey = null,
    ): EmployeeLoanRepayment {
        $idempotencyKey = trim((string) $idempotencyKey);

        if ($idempotencyKey === '' || strlen($idempotencyKey) > 128) {
            throw new DomainException('Kunci idempotensi pembayaran kasbon tidak valid.');
        }

        return DB::transaction(function () use ($actor, $loanId, $amount, $paidAt, $notes, $receivingAccountId, $idempotencyKey): EmployeeLoanRepayment {
            $actor = $this->authorization->authorizeManager($actor);

            $loan = EmployeeLoan::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->whereKey($loanId)
                ->lockForUpdate()
                ->first();

            if ($loan === null) {
                throw new DomainException('Data kasbon tidak ditemukan.');
            }

            $this->authorization->authorizeEmployee($actor, $loan->user, false);

            if ($receivingAccountId === null) {
                throw new DomainException('Pilih akun kas/bank penerima pembayaran cicilan.');
            }

            $paymentInCents = $this->toCents($amount);

            if ($paymentInCents <= 0) {
                throw new DomainException('Pembayaran harus lebih dari nol.');
            }

            $formattedAmount = $this->fromCents($paymentInCents);
            $payloadHash = $this->payloadHash(
                $loanId,
                $formattedAmount,
                $paidAt?->toIso8601String(),
                $notes,
                $receivingAccountId,
            );

            $existing = EmployeeLoanRepayment::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if (
                    (int) $existing->employee_loan_id === $loanId
                    && hash_equals((string) $existing->payload_hash, $payloadHash)
                ) {
                    return $existing;
                }

                throw new DomainException('Kunci idempotensi pembayaran sudah digunakan untuk data transaksi yang berbeda.');
            }

            if ($loan->status !== 'active') {
                throw new DomainException('Kasbon ini sudah lunas dan tidak menerima pembayaran lagi.');
            }

            $remainingInCents = $this->toCents($loan->remaining_amount);

            if ($paymentInCents > $remainingInCents) {
                throw new DomainException('Pembayaran tidak boleh melebihi sisa kasbon.');
            }

            $receivingAccount = $this->resolvePostingAccount->handle($actor, $receivingAccountId);
            $newRemainingInCents = $remainingInCents - $paymentInCents;

            $repayment = EmployeeLoanRepayment::query()->create([
                'tenant_id' => $actor->tenant_id,
                'employee_loan_id' => $loan->getKey(),
                'recorded_by' => $actor->getKey(),
                'receiving_coa_id' => $receivingAccount->getKey(),
                'idempotency_key' => $idempotencyKey,
                'payload_hash' => $payloadHash,
                'amount' => $formattedAmount,
                'paid_at' => $paidAt ?? now(),
                'notes' => $notes,
            ]);

            $loan->forceFill([
                'remaining_amount' => $this->fromCents($newRemainingInCents),
                'status' => $newRemainingInCents === 0 ? 'paid' : 'active',
            ])->save();

            $this->postJournal->repayment($actor, $repayment, $receivingAccount);

            return $repayment;
        }, 3);
    }

    private function payloadHash(
        int $loanId,
        string $amount,
        ?string $paidAt,
        ?string $notes,
        int $receivingAccountId,
    ): string {
        return hash('sha256', json_encode([
            'employee_loan_id' => $loanId,
            'amount' => $amount,
            'paid_at' => $paidAt,
            'notes' => $notes,
            'receiving_coa_id' => $receivingAccountId,
        ], JSON_THROW_ON_ERROR));
    }

    private function toCents(string|int|float $amount): int
    {
        $value = trim((string) $amount);

        if (! preg_match('/^(\d{1,13})(?:\.(\d{1,2}))?$/', $value, $matches)) {
            throw new DomainException('Nominal pembayaran harus berupa angka dengan maksimal dua angka desimal.');
        }

        $whole = (int) $matches[1];
        $fraction = (int) str_pad($matches[2] ?? '', 2, '0');

        return ($whole * 100) + $fraction;
    }

    private function fromCents(int $amount): string
    {
        return intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }
}
