<?php

namespace App\Actions\Orders;

use App\Actions\Accounting\PostOrderRevenue;
use App\Actions\Accounting\PostPaymentToAccounting;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\EdcMachine;
use App\Models\Order;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\Payment;
use App\Models\Tenant;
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

class RecordPayment
{
    public function __construct(
        private OrderActionAuthorization $authorization,
        private ActivityLogger $activityLogger,
    ) {}

    /**
     * Append a payment or refund to the order ledger and refresh the order's
     * cached paid amount. Any number of partial payments can be recorded.
     *
     * @throws DomainException
     */
    public function handle(
        Order $order,
        string|int|float $amount,
        PaymentMethod|TenantPaymentMethod $method,
        User $user,
        PaymentType $type = PaymentType::Payment,
        ?CarbonInterface $paidAt = null,
        ?string $reference = null,
        ?string $notes = null,
        ?string $idempotencyKey = null,
        bool $partOfFullSettlement = false,
        ?int $bankAccountId = null,
        ?int $bankCoaId = null,
        ?array $bankDetailsSnapshot = null,
        bool $allowInactiveMethod = false,
        bool $allowInactiveBankAccount = false,
        ?int $edcMachineId = null,
    ): Payment {
        $roles = $type === PaymentType::Refund
            ? ['tenant_owner', 'branch_manager']
            : ['tenant_owner', 'branch_manager', 'cashier'];

        $this->authorization->authorizeOrder($user, $order, $roles, requireActiveBusiness: $type !== PaymentType::Refund);

        try {
            $amount = BigDecimal::of((string) $amount)->toScale(2);
        } catch (RoundingNecessaryException|NumberFormatException) {
            throw new DomainException('Nominal tidak valid. Gunakan angka dengan maksimal 2 desimal.');
        }

        if ($amount->isLessThanOrEqualTo(0)) {
            throw new DomainException('Nominal harus lebih dari 0.');
        }

        return DB::transaction(function () use ($order, $amount, $method, $user, $type, $paidAt, $reference, $notes, $idempotencyKey, $partOfFullSettlement, $bankAccountId, $bankCoaId, $bankDetailsSnapshot, $allowInactiveMethod, $allowInactiveBankAccount, $edcMachineId): Payment {
            $locked = Order::query()
                ->withoutGlobalScope('tenant')
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($idempotencyKey !== null) {
                $existing = Payment::query()
                    ->withoutGlobalScope('tenant')
                    ->where('order_id', $locked->getKey())
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    $methodMatches = $method instanceof TenantPaymentMethod
                        ? (int) $existing->payment_method_id === (int) $method->getKey()
                        : $existing->method === $method;

                    if (
                        ! BigDecimal::of((string) $existing->amount)->isEqualTo($amount)
                        || $existing->type !== $type
                        || ! $methodMatches
                        || $existing->reference !== $reference
                        || (int) ($existing->bank_account_id ?? 0) !== (int) ($bankAccountId ?? 0)
                        || ($bankCoaId !== null && (int) ($existing->bank_coa_id ?? 0) !== $bankCoaId)
                        || (int) ($existing->edc_machine_id ?? 0) !== (int) ($edcMachineId ?? 0)
                    ) {
                        throw new DomainException('Idempotency key sudah digunakan untuk transaksi dengan nominal, jenis, metode, atau referensi berbeda.');
                    }

                    app(PostOrderRevenue::class)->handle($locked);
                    app(PostPaymentToAccounting::class)->handle($existing);

                    return $existing;
                }
            }

            if ($type === PaymentType::Payment) {
                $activeGatewayAttemptExists = OrderGatewayPaymentAttempt::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $locked->tenant_id)
                    ->where('order_id', $locked->getKey())
                    ->whereIn('status', [
                        OrderGatewayPaymentAttempt::STATUS_CREATING,
                        OrderGatewayPaymentAttempt::STATUS_PENDING,
                    ])
                    ->exists();

                if ($activeGatewayAttemptExists) {
                    throw new DomainException('Masih ada pembayaran gateway yang menunggu. Selesaikan atau tunggu kedaluwarsa sebelum mencatat pembayaran manual.');
                }
            }

            $paymentMethod = $method instanceof TenantPaymentMethod
                ? TenantPaymentMethod::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $locked->tenant_id)
                    ->whereKey($method->getKey())
                    ->first()
                : TenantPaymentMethod::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $locked->tenant_id)
                    ->where('code', $method->value)
                    ->first();

            if ($paymentMethod === null || ($type !== PaymentType::Refund && ! $allowInactiveMethod && ! $paymentMethod->is_active)) {
                throw new DomainException('Metode pembayaran tidak tersedia atau sudah dinonaktifkan.');
            }

            if ($paymentMethod->processing_type !== 'manual') {
                throw new DomainException('Metode gateway harus diproses melalui konfirmasi payment gateway.');
            }

            $branch = $locked->branch()->withoutGlobalScope('tenant')->first();

            if ($branch === null || ($type !== PaymentType::Refund && ! $paymentMethod->isAvailableAt($branch))) {
                throw new DomainException('Metode pembayaran tidak tersedia di outlet ini.');
            }

            $methodCategory = $paymentMethod->category;
            if (! $methodCategory instanceof PaymentMethod) {
                throw new DomainException('Kategori metode pembayaran tidak valid.');
            }

            $bankAccount = null;
            $bankCoa = null;

            if ($bankAccountId !== null) {
                if ($type !== PaymentType::Payment || $methodCategory !== PaymentMethod::Transfer) {
                    throw new DomainException('Rekening tujuan hanya dapat dipilih untuk pembayaran Transfer Bank.');
                }

                $bankAccount = BankAccount::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $locked->tenant_id)
                    ->whereKey($bankAccountId)
                    ->when(! $allowInactiveBankAccount, fn ($query) => $query->where('is_active', true))
                    ->first();

                $bankCoa = ChartOfAccount::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $locked->tenant_id)
                    ->whereKey($bankCoaId ?? $bankAccount?->coa_id)
                    ->first();

                if (
                    $bankAccount === null
                    || $bankCoa === null
                    || ! $bankCoa->is_active
                    || $bankCoa->account_type !== 'asset'
                    || $bankCoa->is_group
                    || $bankCoa->branch_id !== null
                ) {
                    throw new DomainException('Rekening tujuan tidak tersedia atau COA rekening tidak valid.');
                }
            }

            $edcMachine = null;

            if ($edcMachineId !== null) {
                if ($type !== PaymentType::Payment || ! in_array($methodCategory, [PaymentMethod::EdcDebit, PaymentMethod::EdcCredit], true)) {
                    throw new DomainException('Mesin EDC hanya dapat dipilih untuk pembayaran EDC Debit atau EDC Credit.');
                }

                $edcMachine = EdcMachine::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $locked->tenant_id)
                    ->where('branch_id', $locked->branch_id)
                    ->where('is_active', true)
                    ->whereKey($edcMachineId)
                    ->with('bankAccount')
                    ->first();

                if ($edcMachine === null) {
                    throw new DomainException('Mesin EDC tidak tersedia atau sudah dinonaktifkan di outlet ini.');
                }
            }

            if ($locked->status === OrderStatus::Cancelled) {
                throw new DomainException('Order yang dibatalkan tidak bisa menerima transaksi pembayaran.');
            }

            if ($type === PaymentType::Payment) {
                $pendingTransferAmount = TransferPaymentSubmission::query()->withoutGlobalScope('tenant')
                    ->where('tenant_id', $locked->tenant_id)
                    ->where('order_id', $locked->getKey())
                    ->where('status', TransferPaymentSubmission::STATUS_PENDING)
                    ->sum('amount');
                $availableBalance = BigDecimal::of($locked->balanceDue())->minus((string) $pendingTransferAmount)->toScale(2);

                if ($amount->isGreaterThan($availableBalance)) {
                    throw new DomainException('Nominal melebihi sisa tagihan yang belum dicadangkan ('.$availableBalance.').');
                }

                $tenant = Tenant::query()->find($locked->tenant_id);

                if (
                    ! $partOfFullSettlement
                    && $tenant !== null
                    && ! $tenant->allowsPartialPayment()
                    && $amount->isLessThan($availableBalance)
                ) {
                    throw new DomainException('Pembayaran sebagian dinonaktifkan untuk perusahaan ini. Silakan bayar seluruh sisa tagihan.');
                }
            }

            if ($type === PaymentType::Refund && $amount->isGreaterThan($locked->netPaidAmount())) {
                throw new DomainException('Nominal refund melebihi sisa dana yang dapat dikembalikan ('.$locked->netPaidAmount().').');
            }

            $payment = Payment::query()->create([
                'tenant_id' => $locked->tenant_id,
                'branch_id' => $locked->branch_id,
                'order_id' => $locked->getKey(),
                'received_by' => $user->getKey(),
                'type' => $type,
                'method' => $methodCategory,
                'payment_method_id' => $paymentMethod->getKey(),
                'bank_account_id' => $bankAccount?->getKey(),
                'bank_coa_id' => $bankCoa?->getKey(),
                'edc_machine_id' => $edcMachine?->getKey(),
                'bank_details_snapshot' => $bankAccount === null || $bankCoa === null ? null : ($bankDetailsSnapshot ?? [
                    'coa_id' => $bankCoa->getKey(),
                    'bank_name' => $bankAccount->bank_name,
                    'account_number' => $bankAccount->account_number,
                    'holder_name' => $bankAccount->holder_name,
                    'coa_code' => $bankCoa->code,
                    'coa_name' => $bankCoa->name,
                ]),
                'edc_machine_snapshot' => $edcMachine === null ? null : [
                    'terminal_name' => $edcMachine->terminal_name,
                    'bank_name' => $edcMachine->bankAccount?->bank_name,
                    'account_number' => $edcMachine->bankAccount?->account_number,
                    'mdr_percent' => (string) $edcMachine->mdr_percent,
                ],
                'method_name_snapshot' => $paymentMethod->name,
                'method_details_snapshot' => $paymentMethod->snapshotDetails(),
                'amount' => (string) $amount,
                'change_amount' => '0.00',
                'paid_at' => $paidAt ?? now(),
                'reference' => $reference,
                'notes' => $notes,
                'idempotency_key' => $idempotencyKey,
            ]);

            app(PostOrderRevenue::class)->handle($locked);
            app(PostPaymentToAccounting::class)->handle($payment);

            $locked->recalculatePayment();

            $this->activityLogger->recordForAuthorizedActor($user, $type === PaymentType::Refund ? 'payment.refunded' : 'payment.recorded', $payment, [
                'order_id' => $locked->getKey(),
                'invoice_no' => $locked->invoice_no,
                'branch_id' => $locked->branch_id,
                'type' => $type->value,
                'method' => $methodCategory->value,
                'method_name' => $paymentMethod->name,
                'edc_machine_id' => $payment->edc_machine_id,
                'amount' => $payment->amount,
                'paid_at' => $payment->paid_at?->toISOString(),
                'reference' => $payment->reference,
            ]);

            $order->refresh();

            return $payment;
        });
    }
}
