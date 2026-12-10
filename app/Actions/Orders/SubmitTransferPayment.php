<?php

namespace App\Actions\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\BankAccount;
use App\Models\Order;
use App\Models\TenantPaymentMethod;
use App\Models\TransferPaymentSubmission;
use App\Models\User;
use App\Services\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;
use Brick\Math\Exception\RoundingNecessaryException;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class SubmitTransferPayment
{
    public function __construct(
        private OrderActionAuthorization $authorization,
        private ActivityLogger $activityLogger,
    ) {}

    public function handle(
        Order $order,
        string|int|float $amount,
        TenantPaymentMethod $method,
        int $bankAccountId,
        User $user,
        ?string $proofPath = null,
        ?string $reference = null,
        ?string $notes = null,
        ?string $idempotencyKey = null,
        bool $partOfFullSettlement = false,
        ?CarbonInterface $submittedAt = null,
    ): TransferPaymentSubmission {
        $this->authorization->authorizeOrder(
            $user,
            $order,
            ['tenant_owner', 'branch_manager', 'cashier'],
        );

        try {
            $amount = BigDecimal::of((string) $amount)->toScale(2);
        } catch (RoundingNecessaryException|NumberFormatException) {
            throw new DomainException('Nominal transfer tidak valid. Maksimal 2 angka desimal.');
        }

        if ($amount->isLessThanOrEqualTo(0)) {
            throw new DomainException('Nominal transfer harus lebih dari 0.');
        }

        if ($proofPath !== null && (
            ! str_starts_with($proofPath, 'transfer-payment-proofs/')
            || ! Storage::disk('local')->exists($proofPath)
        )) {
            throw new DomainException('File bukti transfer tidak valid atau tidak ditemukan.');
        }

        return DB::transaction(function () use (
            $order, $amount, $method, $bankAccountId, $user, $proofPath, $reference,
            $notes, $idempotencyKey, $partOfFullSettlement, $submittedAt,
        ): TransferPaymentSubmission {
            $locked = Order::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $order->tenant_id)
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($idempotencyKey !== null) {
                $existing = TransferPaymentSubmission::query()->withoutGlobalScope('tenant')
                    ->where('tenant_id', $locked->tenant_id)
                    ->where('order_id', $locked->getKey())
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    if (
                        ! BigDecimal::of((string) $existing->amount)->isEqualTo($amount)
                        || (int) $existing->bank_account_id !== $bankAccountId
                        || (int) $existing->payment_method_id !== (int) $method->getKey()
                        || $existing->reference !== $reference
                        || $existing->notes !== (filled($notes) ? trim($notes) : null)
                    ) {
                        throw new DomainException('Idempotency key sudah digunakan untuk pengajuan transfer berbeda.');
                    }

                    if (
                        $existing->status === TransferPaymentSubmission::STATUS_PENDING
                        && ! $locked->tenant?->requiresTransferPaymentVerification()
                    ) {
                        app(VerifyTransferPayment::class)->handle($existing, $user, automatic: true);
                    }

                    return $existing->fresh();
                }
            }

            if ($locked->status === OrderStatus::Cancelled) {
                throw new DomainException('Order yang dibatalkan tidak dapat menerima pengajuan pembayaran.');
            }

            $pendingAmount = TransferPaymentSubmission::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $locked->tenant_id)
                ->where('order_id', $locked->getKey())
                ->where('status', TransferPaymentSubmission::STATUS_PENDING)
                ->sum('amount');
            $availableBalance = BigDecimal::of($locked->balanceDue())->minus((string) $pendingAmount)->toScale(2);

            if ($amount->isGreaterThan($availableBalance)) {
                throw new DomainException('Nominal transfer melebihi sisa tagihan yang belum dicadangkan ('.$availableBalance.').');
            }

            $tenant = $locked->tenant;
            if (
                ! $partOfFullSettlement
                && $tenant !== null
                && ! $tenant->allowsPartialPayment()
                && $amount->isLessThan($availableBalance)
            ) {
                throw new DomainException('Pembayaran sebagian dinonaktifkan untuk perusahaan ini.');
            }

            $branch = $locked->branch()->withoutGlobalScope('tenant')->first();
            $paymentMethod = TenantPaymentMethod::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $locked->tenant_id)
                ->whereKey($method->getKey())
                ->first();

            if (
                $branch === null
                || $paymentMethod === null
                || ! $paymentMethod->is_active
                || $paymentMethod->processing_type !== 'manual'
                || $paymentMethod->category !== PaymentMethod::Transfer
                || ! $paymentMethod->isAvailableAt($branch)
            ) {
                throw new DomainException('Metode Transfer Bank tidak tersedia di outlet ini.');
            }

            $bankAccount = BankAccount::query()->withoutGlobalScope('tenant')
                ->where('tenant_id', $locked->tenant_id)
                ->whereKey($bankAccountId)
                ->where('is_active', true)
                ->with('account')
                ->first();

            if (
                $bankAccount === null
                || $bankAccount->account === null
                || ! $bankAccount->account->is_active
                || $bankAccount->account->account_type !== 'asset'
                || $bankAccount->account->is_group
                || $bankAccount->account->branch_id !== null
            ) {
                throw new DomainException('Rekening tujuan tidak tersedia atau COA rekening tidak valid.');
            }

            $submission = TransferPaymentSubmission::query()->create([
                'tenant_id' => $locked->tenant_id,
                'branch_id' => $locked->branch_id,
                'order_id' => $locked->getKey(),
                'payment_method_id' => $paymentMethod->getKey(),
                'bank_account_id' => $bankAccount->getKey(),
                'bank_coa_id' => $bankAccount->coa_id,
                'bank_details_snapshot' => [
                    'coa_id' => $bankAccount->coa_id,
                    'bank_name' => $bankAccount->bank_name,
                    'account_number' => $bankAccount->account_number,
                    'holder_name' => $bankAccount->holder_name,
                    'coa_code' => $bankAccount->account->code,
                    'coa_name' => $bankAccount->account->name,
                ],
                'created_by' => $user->getKey(),
                'amount' => (string) $amount,
                'proof_path' => $proofPath,
                'reference' => filled($reference) ? trim($reference) : null,
                'notes' => filled($notes) ? trim($notes) : null,
                'status' => TransferPaymentSubmission::STATUS_PENDING,
                'part_of_full_settlement' => $partOfFullSettlement,
                'idempotency_key' => $idempotencyKey,
                'submitted_at' => $submittedAt ?? now(),
            ]);

            $this->activityLogger->recordForAuthorizedActor($user, 'payment.transfer_submitted', $submission, [
                'order_id' => $locked->getKey(),
                'invoice_no' => $locked->invoice_no,
                'branch_id' => $locked->branch_id,
                'amount' => $submission->amount,
                'bank_account_id' => $bankAccount->getKey(),
                'reference' => $submission->reference,
            ]);

            if (! $tenant?->requiresTransferPaymentVerification()) {
                app(VerifyTransferPayment::class)->handle($submission, $user, automatic: true);
            }

            return $submission->fresh();
        });
    }
}
