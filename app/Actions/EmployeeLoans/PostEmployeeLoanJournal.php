<?php

namespace App\Actions\EmployeeLoans;

use App\Actions\Accounting\CreateJournal;
use App\Models\ChartOfAccount;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanRepayment;
use App\Models\Journal;
use App\Models\Payroll;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;

class PostEmployeeLoanJournal
{
    public function __construct(private CreateJournal $createJournal) {}

    public function disbursement(User $actor, EmployeeLoan $loan, ChartOfAccount $fundingAccount): Journal
    {
        $receivable = $this->receivableAccount((int) $loan->tenant_id);

        return $this->createJournal->handle(
            tenantId: (int) $loan->tenant_id,
            branchId: $fundingAccount->branch_id === null ? null : (int) $fundingAccount->branch_id,
            journalDate: CarbonImmutable::parse($loan->issued_at),
            referenceType: 'employee_loan',
            referenceId: (int) $loan->getKey(),
            description: 'Pencairan kasbon karyawan #'.$loan->getKey(),
            entries: [
                ['account_code' => $receivable->code, 'debit' => $loan->amount, 'credit' => '0.00'],
                ['account_code' => $fundingAccount->code, 'debit' => '0.00', 'credit' => $loan->amount],
            ],
            createdBy: (int) $actor->getKey(),
        );
    }

    public function repayment(User $actor, EmployeeLoanRepayment $repayment, ChartOfAccount $receivingAccount): Journal
    {
        $receivable = $this->receivableAccount((int) $repayment->tenant_id);

        return $this->createJournal->handle(
            tenantId: (int) $repayment->tenant_id,
            branchId: $receivingAccount->branch_id === null ? null : (int) $receivingAccount->branch_id,
            journalDate: CarbonImmutable::parse($repayment->paid_at),
            referenceType: 'employee_loan_repayment',
            referenceId: (int) $repayment->getKey(),
            description: 'Pembayaran kasbon karyawan #'.$repayment->getKey(),
            entries: [
                ['account_code' => $receivingAccount->code, 'debit' => $repayment->amount, 'credit' => '0.00'],
                ['account_code' => $receivable->code, 'debit' => '0.00', 'credit' => $repayment->amount],
            ],
            createdBy: (int) $actor->getKey(),
        );
    }

    public function payroll(User $actor, Payroll $payroll, ?ChartOfAccount $paymentAccount): Journal
    {
        $grossSalary = $this->toCents($payroll->base_salary) + $this->toCents($payroll->commission_total);
        $loanDeduction = $this->toCents($payroll->loan_deduction);
        $netSalary = $this->toCents($payroll->net_salary);

        if ($grossSalary <= 0 || $grossSalary !== $loanDeduction + $netSalary) {
            throw new DomainException('Snapshot payroll tidak seimbang atau tidak memiliki nilai gaji bruto.');
        }

        if ($netSalary > 0 && $paymentAccount === null) {
            throw new DomainException('Pilih akun kas/bank untuk pembayaran gaji bersih.');
        }

        $salaryExpense = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $payroll->tenant_id)
            ->whereNull('branch_id')
            ->where('code', '5100')
            ->where('account_type', 'expense')
            ->where('is_group', false)
            ->where('is_active', true)
            ->first();

        if ($salaryExpense === null) {
            throw new DomainException('Akun Beban Gaji (5100) tidak tersedia atau tidak valid.');
        }

        $entries = [
            ['account_code' => $salaryExpense->code, 'debit' => $this->fromCents($grossSalary), 'credit' => '0.00'],
        ];

        if ($loanDeduction > 0) {
            $receivable = $this->receivableAccount((int) $payroll->tenant_id);
            $entries[] = [
                'account_code' => $receivable->code,
                'debit' => '0.00',
                'credit' => $this->fromCents($loanDeduction),
            ];
        }

        if ($netSalary > 0) {
            $entries[] = [
                'account_code' => $paymentAccount->code,
                'debit' => '0.00',
                'credit' => $this->fromCents($netSalary),
            ];
        }

        return $this->createJournal->handle(
            tenantId: (int) $payroll->tenant_id,
            branchId: $paymentAccount?->branch_id === null ? null : (int) $paymentAccount->branch_id,
            journalDate: CarbonImmutable::parse($payroll->paid_at),
            referenceType: 'payroll',
            referenceId: (int) $payroll->getKey(),
            description: 'Pembayaran payroll '.$payroll->period_month.' karyawan #'.$payroll->user_id,
            entries: $entries,
            createdBy: (int) $actor->getKey(),
        );
    }

    private function receivableAccount(int $tenantId): ChartOfAccount
    {
        $account = ChartOfAccount::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereNull('branch_id')
            ->where('code', '1110')
            ->where('account_type', 'asset')
            ->where('is_group', false)
            ->where('is_system', true)
            ->where('is_active', true)
            ->first();

        if ($account === null) {
            throw new DomainException('Akun Piutang Kasbon Karyawan (1110) tidak tersedia atau tidak valid.');
        }

        return $account;
    }

    private function toCents(string|int|float $amount): int
    {
        $value = trim((string) $amount);

        if (! preg_match('/^(\d{1,13})(?:\.(\d{1,2}))?$/', $value, $matches)) {
            throw new DomainException('Nominal payroll tidak valid.');
        }

        return ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    private function fromCents(int $amount): string
    {
        return intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }
}
