<?php

namespace App\Actions\EmployeeLoans;

use App\Models\EmployeeLoan;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class CreateEmployeeLoan
{
    public function __construct(
        private EmployeeLoanAuthorization $authorization,
        private ResolveEmployeeLoanPostingAccount $resolvePostingAccount,
        private PostEmployeeLoanJournal $postJournal,
    ) {}

    public function handle(
        User $actor,
        int $employeeId,
        string|int|float $amount,
        ?string $notes = null,
        ?int $fundingAccountId = null,
        ?string $idempotencyKey = null,
    ): EmployeeLoan {
        $idempotencyKey = trim((string) $idempotencyKey);

        if ($idempotencyKey === '' || strlen($idempotencyKey) > 128) {
            throw new DomainException('Kunci idempotensi pencairan kasbon tidak valid.');
        }

        return DB::transaction(function () use ($actor, $employeeId, $amount, $notes, $fundingAccountId, $idempotencyKey): EmployeeLoan {
            $actor = $this->authorization->authorizeManager($actor);

            $employee = User::query()->find($employeeId);

            if ($employee === null) {
                throw new DomainException('Karyawan tidak ditemukan.');
            }

            $employee = $this->authorization->authorizeEmployee($actor, $employee);
            $amountInCents = $this->toCents($amount);

            if ($amountInCents <= 0) {
                throw new DomainException('Nominal kasbon harus lebih besar dari nol.');
            }

            if ($fundingAccountId === null) {
                throw new DomainException('Pilih akun kas/bank sumber pencairan kasbon.');
            }

            $formattedAmount = $this->fromCents($amountInCents);
            $payloadHash = $this->payloadHash(
                (int) $employee->getKey(),
                $formattedAmount,
                $notes,
                $fundingAccountId,
            );

            $existing = EmployeeLoan::withoutGlobalScope('tenant')
                ->where('tenant_id', $actor->tenant_id)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if (hash_equals((string) $existing->payload_hash, $payloadHash)) {
                    return $existing;
                }

                throw new DomainException('Kunci idempotensi kasbon sudah digunakan untuk data transaksi yang berbeda.');
            }

            $fundingAccount = $this->resolvePostingAccount->handle($actor, $fundingAccountId);

            $loan = EmployeeLoan::query()->create([
                'tenant_id' => $actor->tenant_id,
                'user_id' => $employee->getKey(),
                'created_by' => $actor->getKey(),
                'funding_coa_id' => $fundingAccount->getKey(),
                'idempotency_key' => $idempotencyKey,
                'payload_hash' => $payloadHash,
                'amount' => $formattedAmount,
                'remaining_amount' => $formattedAmount,
                'status' => 'active',
                'issued_at' => now(),
                'notes' => $notes,
            ]);

            $this->postJournal->disbursement($actor, $loan, $fundingAccount);

            return $loan;
        }, 3);
    }

    private function payloadHash(int $employeeId, string $amount, ?string $notes, int $fundingAccountId): string
    {
        return hash('sha256', json_encode([
            'employee_id' => $employeeId,
            'amount' => $amount,
            'notes' => $notes,
            'funding_coa_id' => $fundingAccountId,
        ], JSON_THROW_ON_ERROR));
    }

    private function toCents(string|int|float $amount): int
    {
        $value = trim((string) $amount);

        if (! preg_match('/^(\d{1,13})(?:\.(\d{1,2}))?$/', $value, $matches)) {
            throw new DomainException('Nominal kasbon harus berupa angka dengan maksimal dua angka desimal.');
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
