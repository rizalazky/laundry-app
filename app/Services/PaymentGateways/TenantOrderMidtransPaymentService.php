<?php

namespace App\Services\PaymentGateways;

use App\Actions\Accounting\PostOrderRevenue;
use App\Actions\PaymentGateways\ClaimOrderGatewayWebhookEvent;
use App\Actions\Orders\OrderActionAuthorization;
use App\Actions\Accounting\PostPaymentToAccounting;
use App\Enums\OrderStatus;
use App\Enums\PaymentType;
use App\Models\Order;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\OrderGatewayWebhookEvent;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\TenantPaymentGatewayConfiguration;
use App\Models\TenantPaymentMethod;
use App\Models\User;
use App\Support\TenantScopeBypass;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Illuminate\Support\Str;
use RuntimeException;

class TenantOrderMidtransPaymentService
{
    public function __construct(
        private MidtransTenantGatewayClient $gateway,
        private OrderActionAuthorization $authorization,
    ) {
    }

    /** @return array{attempt: OrderGatewayPaymentAttempt} */
    public function start(Order $order, TenantPaymentMethod $method, User $user, string|int|float|null $requestedAmount = null): array
    {
        return $this->startPayment($order, $method, $user, $requestedAmount);
    }

    /**
     * Start the tenant's QRIS payment from a customer tracking link.
     * The caller must resolve and validate the unguessable tracking token first.
     *
     * @return array{attempt: OrderGatewayPaymentAttempt}
     */
    public function startForPublicTracking(Order $order): array
    {
        // Authorized by the tracking token, not by the visitor's session:
        // a visitor logged in as staff of another tenant must not block
        // QRIS creation for the tracked order (see TenantScopeBypass).
        return TenantScopeBypass::run(fn (): array => $this->startForPublicTrackingWithinSystemContext($order));
    }

    /** @return array{attempt: OrderGatewayPaymentAttempt} */
    private function startForPublicTrackingWithinSystemContext(Order $order): array
    {
        $method = TenantPaymentMethod::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $order->tenant_id)
            ->where('code', 'midtrans')
            ->first();

        if ($method === null) {
            throw new RuntimeException('Pembayaran QRIS belum tersedia untuk laundry ini.');
        }

        return $this->startPayment($order, $method, null);
    }

    /** @return array{attempt: OrderGatewayPaymentAttempt} */
    private function startPayment(
        Order $order,
        TenantPaymentMethod $method,
        ?User $user,
        string|int|float|null $requestedAmount = null,
    ): array {
        if ($user !== null) {
            $order = $this->authorization->authorizeOrder($user, $order, ['tenant_owner', 'branch_manager', 'cashier']);
        } else {
            $order = Order::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $order->tenant_id)
                ->whereKey($order->getKey())
                ->firstOrFail();
        }
        if ((int) $method->tenant_id !== (int) $order->tenant_id) {
            throw new RuntimeException('Metode pembayaran tidak termasuk tenant order ini.');
        }
        $method = TenantPaymentMethod::query()->withoutGlobalScope('tenant')
            ->where('tenant_id', $order->tenant_id)->whereKey($method->getKey())->firstOrFail();
        $order->loadMissing('branch');
        if ($order->status === OrderStatus::Cancelled) {
            throw new RuntimeException('Order yang dibatalkan tidak dapat dibayar.');
        }
        if ($method->code !== 'midtrans' || ! $method->is_active || $method->processing_type !== 'gateway'
            || $method->category?->value !== 'gateway' || ! $method->isAvailableAt($order->branch)) {
            throw new RuntimeException('Metode QRIS Midtrans tidak tersedia di outlet ini.');
        }
        $configuration = TenantPaymentGatewayConfiguration::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $order->tenant_id)->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
            ->where('is_active', true)->first();
        if ($configuration === null || ! $configuration->isConfigured()) {
            throw new RuntimeException('Payment gateway tenant belum aktif atau credential belum lengkap.');
        }
        $providerReference = 'LND-'.$order->tenant_id.'-'.Str::ulid();
        $attempt = DB::transaction(function () use ($order, $method, $configuration, $providerReference, $requestedAmount): OrderGatewayPaymentAttempt {
            $lockedOrder = Order::query()->withoutGlobalScope('tenant')                ->where('tenant_id', $order->tenant_id)->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if ($lockedOrder->status === OrderStatus::Cancelled) {
                throw new RuntimeException('Order yang dibatalkan tidak dapat dibayar.');
            }
            $balance = BigDecimal::of($lockedOrder->balanceDue())->toScale(2);
            try {
                $amount = $requestedAmount === null ? $balance->toScale(0, RoundingMode::Unnecessary)
                    : BigDecimal::of((string) $requestedAmount)->toScale(0, RoundingMode::Unnecessary);
            } catch (\Throwable) {
                throw new RuntimeException('Nominal pembayaran QRIS harus berupa bilangan bulat IDR.');
            }
            if ($amount->isLessThanOrEqualTo(0) || $amount->isGreaterThan($balance)) {
                throw new RuntimeException('Nominal pembayaran harus lebih dari nol dan tidak boleh melebihi sisa tagihan.');
            }
            if ($amount->isLessThan($balance)) {
                $tenant = Tenant::query()->find($lockedOrder->tenant_id);
                if ($tenant === null || ! $tenant->allowsPartialPayment()) {
                    throw new RuntimeException('Pembayaran sebagian dinonaktifkan untuk perusahaan ini.');
                }
            }
            $activeAttemptExists = OrderGatewayPaymentAttempt::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $lockedOrder->tenant_id)
                ->where('order_id', $lockedOrder->getKey())
                ->where(function ($query): void {
                    $query->whereIn('status', [
                        OrderGatewayPaymentAttempt::STATUS_CREATING,
                        OrderGatewayPaymentAttempt::STATUS_PENDING,
                    ])->orWhere(function ($legacyQuery): void {
                        // Older attempts were marked failed even when Midtrans
                        // had already created a pending transaction.
                        $legacyQuery->where('status', OrderGatewayPaymentAttempt::STATUS_FAILED)
                            ->where('failure_reason', 'QRIS transaction creation failed.');
                    });
                })
                ->exists();
            if ($activeAttemptExists) {
                throw new RuntimeException('Masih ada pembayaran QRIS yang menunggu penyelesaian untuk order ini.');
            }
            return OrderGatewayPaymentAttempt::query()->create([
                'tenant_id' => $lockedOrder->tenant_id, 'branch_id' => $lockedOrder->branch_id,
                'order_id' => $lockedOrder->getKey(), 'payment_method_id' => $method->getKey(),
                'provider' => TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS,
                'environment' => $configuration->environment, 'provider_reference' => $providerReference,
                'amount' => (string) $amount, 'currency' => 'IDR', 'status' => OrderGatewayPaymentAttempt::STATUS_CREATING,
            ]);
        });
        try {
            $amountInteger = (int) (string) BigDecimal::of($attempt->amount)->toScale(0, RoundingMode::Unnecessary);
            $qris = $this->gateway->createQrisTransaction($configuration, [
                'payment_type' => 'qris',
                'qris' => ['acquirer' => 'gopay'],
                'transaction_details' => ['order_id' => $providerReference, 'gross_amount' => $amountInteger],
                'item_details' => [[
                    'id' => 'ORDER-'.$order->getKey(), 'price' => $amountInteger, 'quantity' => 1,
                    'name' => 'Pembayaran order '.$order->invoice_no,
                ]],
            ]);
            $providerAmount = BigDecimal::of($qris['gross_amount'])->toScale(2);
            if ($qris['order_id'] !== $providerReference
                || ! $providerAmount->isEqualTo(BigDecimal::of((string) $attempt->amount)->toScale(2))
                || $qris['currency'] !== 'IDR' || $qris['transaction_status'] !== 'pending') {
                throw new RuntimeException('Respons transaksi QRIS Midtrans tidak cocok dengan payment attempt.');
            }
            $attempt->forceFill([
                'status' => OrderGatewayPaymentAttempt::STATUS_PENDING,
                'provider_transaction_id' => $qris['transaction_id'], 'payment_type' => 'qris',
                'provider_metadata' => ['qr_code_url' => $qris['qr_code_url'], 'qr_string' => $qris['qr_string'], 'acquirer' => $qris['acquirer']],
            ])->save();
            return ['attempt' => $attempt->fresh()];
        } catch (\Throwable $exception) {
            // A timeout or malformed charge response does not prove that Midtrans
            // rejected the charge. Reconcile by our unique order reference before
            // deciding whether another charge may be started.
            try {
                $providerStatus = $this->gateway->getTransactionStatus($configuration, $providerReference);

                if (($providerStatus['_status_not_found'] ?? false) !== true
                    && (string) ($providerStatus['order_id'] ?? '') === $providerReference
                    && filled($providerStatus['transaction_id'] ?? null)
                    && strtolower((string) ($providerStatus['transaction_status'] ?? '')) === 'pending') {
                    $providerAmount = BigDecimal::of((string) ($providerStatus['gross_amount'] ?? '0'))->toScale(2);
                    $expectedAmount = BigDecimal::of((string) $attempt->amount)->toScale(2);
                    $providerCurrency = strtoupper((string) ($providerStatus['currency'] ?? 'IDR'));

                    if ($providerAmount->isEqualTo($expectedAmount) && $providerCurrency === 'IDR') {
                        $attempt->forceFill([
                            'status' => OrderGatewayPaymentAttempt::STATUS_PENDING,
                            'provider_transaction_id' => (string) $providerStatus['transaction_id'],
                            'payment_type' => 'qris',
                            'failure_reason' => null,
                            'provider_metadata' => [
                                'qr_string' => null,
                                'acquirer' => 'gopay',
                                'recovered_via_status' => true,
                            ],
                        ])->save();

                        return ['attempt' => $attempt->fresh()];
                    }                }
            } catch (\Throwable $recoveryException) {
                report($recoveryException);
            }

            // Keep the attempt in "creating" while the provider outcome is
            // unknown. The active-attempt guard prevents a duplicate charge
            // until a later status refresh resolves it.
            $attempt->forceFill([
                'status' => OrderGatewayPaymentAttempt::STATUS_CREATING,
                'failure_reason' => 'Midtrans charge outcome is awaiting reconciliation.',
            ])->save();

            throw $exception;
        }
    }

    /**
     * Reconcile a customer-facing tracking request against Midtrans before exposing a QR.
     * The caller must first resolve the order through its unguessable tracking token.
     */
    public function refreshPublicStatus(OrderGatewayPaymentAttempt $attempt): string
    {
        // Authorized by the tracking token, not by the visitor's session:
        // reconciliation saves the attempt (and, when settled, the payment
        // and order), which the tenant saving guard would otherwise reject
        // for a visitor logged in as staff of another tenant.
        return TenantScopeBypass::run(fn (): string => $this->refreshPublicStatusWithinSystemContext($attempt));
    }

    private function refreshPublicStatusWithinSystemContext(OrderGatewayPaymentAttempt $attempt): string
    {
        $isLegacyAmbiguousFailure = $attempt->status === OrderGatewayPaymentAttempt::STATUS_FAILED
            && $attempt->failure_reason === 'QRIS transaction creation failed.';

        if (! in_array($attempt->status, [
            OrderGatewayPaymentAttempt::STATUS_CREATING,
            OrderGatewayPaymentAttempt::STATUS_PENDING,
        ], true) && ! $isLegacyAmbiguousFailure) {
            return $attempt->status;
        }

        $configuration = TenantPaymentGatewayConfiguration::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $attempt->tenant_id)
            ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
            ->where('environment', $attempt->environment)
            ->first();

        if ($configuration === null || ! $configuration->isConfigured()) {
            return $attempt->status;
        }

        $providerStatus = $this->gateway->getTransactionStatus(
            $configuration,
            $attempt->provider_reference,
        );

        if (($providerStatus['_status_not_found'] ?? false) === true) {
            return $attempt->status;
        }

        if ((string) ($providerStatus['order_id'] ?? '') !== $attempt->provider_reference) {
            throw new RuntimeException('Midtrans status response order reference mismatch.');
        }

        $providerAmount = BigDecimal::of((string) ($providerStatus['gross_amount'] ?? '0'))->toScale(2);
        $expectedAmount = BigDecimal::of((string) $attempt->amount)->toScale(2);
        $providerCurrency = strtoupper((string) ($providerStatus['currency'] ?? 'IDR'));

        if (! $providerAmount->isEqualTo($expectedAmount) || $providerCurrency !== 'IDR') {
            DB::transaction(function () use ($attempt): void {
                $lockedAttempt = OrderGatewayPaymentAttempt::query()
                    ->withoutGlobalScope('tenant')
                    ->whereKey($attempt->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedAttempt->status !== OrderGatewayPaymentAttempt::STATUS_SETTLED) {
                    $lockedAttempt->forceFill([
                        'status' => OrderGatewayPaymentAttempt::STATUS_FAILED,
                        'failure_reason' => 'Midtrans amount or currency did not match the payment attempt.',
                    ])->save();
                }
            });

            return OrderGatewayPaymentAttempt::STATUS_FAILED;
        }

        return $this->reconcileStatus(
            $attempt,
            $providerStatus,
            (string) ($providerStatus['transaction_status'] ?? 'pending'),
            (string) ($providerStatus['fraud_status'] ?? ''),
        );
    }

    /**
     * Reconcile a cashier-requested refresh using Midtrans' server-side status API.
     * Browser return/callback data is never accepted as payment evidence.
     */
    public function refreshStatus(OrderGatewayPaymentAttempt $attempt, User $user): string
    {
        $attempt->loadMissing('order');
        $order = $attempt->order;

        if ($order === null
            || (int) $attempt->tenant_id !== (int) $order->tenant_id
            || (int) $attempt->branch_id !== (int) $order->branch_id) {
            throw new RuntimeException('Payment attempt tidak terhubung ke order yang valid.');
        }
        $this->authorization->authorizeOrder(
            $user,
            $order,
            ['tenant_owner', 'branch_manager', 'cashier'],
        );

        $configuration = TenantPaymentGatewayConfiguration::query()
            ->where('tenant_id', $attempt->tenant_id)
            ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
            ->where('environment', $attempt->environment)
            ->first();

        if ($configuration === null || ! $configuration->isConfigured()) {
            throw new RuntimeException('Credential Midtrans untuk attempt ini tidak tersedia.');
        }

        $providerStatus = $this->gateway->getTransactionStatus($configuration, $attempt->provider_reference);

        if (($providerStatus['_status_not_found'] ?? false) === true) {
            return 'pending';
        }

        if ((string) ($providerStatus['order_id'] ?? '') !== $attempt->provider_reference) {
            throw new RuntimeException('Midtrans status response order reference mismatch.');
        }

        $providerAmount = BigDecimal::of((string) ($providerStatus['gross_amount'] ?? '0'))->toScale(2);
        $providerCurrency = strtoupper((string) ($providerStatus['currency'] ?? 'IDR'));

        if (
            ! $providerAmount->isEqualTo(BigDecimal::of((string) $attempt->amount)->toScale(2))
            || $providerCurrency !== 'IDR'
        ) {
            DB::transaction(function () use ($attempt): void {
                $lockedAttempt = OrderGatewayPaymentAttempt::query()
                    ->withoutGlobalScope('tenant')
                    ->whereKey($attempt->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedAttempt->status !== OrderGatewayPaymentAttempt::STATUS_SETTLED) {
                    $lockedAttempt->forceFill([
                        'status' => OrderGatewayPaymentAttempt::STATUS_FAILED,
                        'failure_reason' => 'Midtrans amount or currency did not match the payment attempt.',
                    ])->save();
                }
            });

            return 'amount_mismatch';
        }

        return $this->reconcileStatus(
            $attempt,
            $providerStatus,
            (string) ($providerStatus['transaction_status'] ?? 'pending'),
            (string) ($providerStatus['fraud_status'] ?? ''),
        );
    }

    /**
     * Verify the tenant signature, then reconcile only against Midtrans' status API.
     *
     * @param array<string, mixed> $payload
     */
    public function handleWebhook(array $payload): string
    {
        $providerReference = (string) ($payload['order_id'] ?? '');

        $attempt = OrderGatewayPaymentAttempt::query()
            ->withoutGlobalScope('tenant')
            ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
            ->where('provider_reference', $providerReference)
            ->first();

        if ($attempt === null) {
            return 'unknown_payment';
        }

        $configuration = TenantPaymentGatewayConfiguration::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $attempt->tenant_id)
            ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
            ->where('environment', $attempt->environment)
            ->first();

        if ($configuration === null || ! $this->gateway->verifyWebhook($configuration, $payload)) {
            throw new InvalidArgumentException('Invalid Midtrans tenant webhook signature.');
        }

        $identity = [];
        foreach (['order_id', 'transaction_id', 'transaction_status', 'status_code', 'gross_amount', 'currency', 'payment_type', 'fraud_status'] as $field) {
            if (array_key_exists($field, $payload) && is_scalar($payload[$field])) {
                $identity[$field] = (string) $payload[$field];
            }
        }
        ksort($identity);
        $eventId = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));

        $safePayload = array_intersect_key($payload, array_flip([
            'order_id', 'transaction_id', 'transaction_status', 'status_code',            'gross_amount', 'currency', 'payment_type', 'fraud_status',
            'transaction_time', 'settlement_time', 'merchant_id',
        ]));

        $event = OrderGatewayWebhookEvent::query()->firstOrCreate(
            ['provider' => 'midtrans', 'provider_event_id' => $eventId],
            [
                'tenant_id' => $attempt->tenant_id,
                'provider_reference' => $providerReference,
                'event_type' => (string) ($payload['transaction_status'] ?? 'notification'),
                'payload' => $safePayload,
                'status' => 'received',
            ],
        );

        $claim = app(ClaimOrderGatewayWebhookEvent::class)->handle($event);

        if ($claim === 'already_processed') {
            return 'already_processed';
        }

        if ($claim === 'already_processing') {
            return 'already_processing';
        }

        try {
            $providerStatus = $this->gateway->getTransactionStatus($configuration, $providerReference);

            if (($providerStatus['_status_not_found'] ?? false) === true) {
                $result = $this->reconcileStatus($attempt, $providerStatus, 'pending', '');

                $event->forceFill([
                    'status' => 'processed',
                    'processing_started_at' => null,
                    'processed_at' => now(),
                    'last_error' => null,
                ])->save();

                return $result;
            }

            if ((string) ($providerStatus['order_id'] ?? '') !== $providerReference) {
                throw new RuntimeException('Midtrans status response order reference mismatch.');
            }

            $providerAmount = BigDecimal::of((string) ($providerStatus['gross_amount'] ?? '0'))->toScale(2);
            $providerCurrency = strtoupper((string) ($providerStatus['currency'] ?? 'IDR'));
            if (
                ! $providerAmount->isEqualTo(BigDecimal::of((string) $attempt->amount)->toScale(2))
                || $providerCurrency !== 'IDR'
            ) {
                DB::transaction(function () use ($attempt): void {
                    $lockedAttempt = OrderGatewayPaymentAttempt::query()
                        ->withoutGlobalScope('tenant')
                        ->whereKey($attempt->getKey())
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($lockedAttempt->status !== OrderGatewayPaymentAttempt::STATUS_SETTLED) {
                        $lockedAttempt->forceFill([
                            'status' => OrderGatewayPaymentAttempt::STATUS_FAILED,
                            'failure_reason' => 'Midtrans amount did not match the payment attempt.',
                        ])->save();
                    }
                });

                $event->forceFill(['status' => 'ignored', 'processing_started_at' => null, 'processed_at' => now(), 'last_error' => 'amount_mismatch'])->save();

                return 'amount_mismatch';
            }

            $status = (string) ($providerStatus['transaction_status'] ?? 'pending');
            $fraudStatus = (string) ($providerStatus['fraud_status'] ?? '');
            $result = $this->reconcileStatus($attempt, $providerStatus, $status, $fraudStatus);

            $event->forceFill([
                'status' => 'processed',
                'processing_started_at' => null,
                'processed_at' => now(),
                'last_error' => null,
            ])->save();

            return $result;
        } catch (\Throwable $exception) {
            $event->forceFill([
                'status' => 'failed',
                'processing_started_at' => null,
                'last_error' => class_basename($exception),
            ])->save();

            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $providerStatus
     */
    private function reconcileStatus(
        OrderGatewayPaymentAttempt $attempt,
        array $providerStatus,        string $providerStatusName,
        string $fraudStatus,
    ): string {
        $mappedStatus = match ($providerStatusName) {
            'settlement' => OrderGatewayPaymentAttempt::STATUS_SETTLED,
            'capture' => $fraudStatus === 'accept'
                ? OrderGatewayPaymentAttempt::STATUS_SETTLED
                : OrderGatewayPaymentAttempt::STATUS_PENDING,
            'pending' => OrderGatewayPaymentAttempt::STATUS_PENDING,
            'expire' => OrderGatewayPaymentAttempt::STATUS_EXPIRED,
            'cancel' => OrderGatewayPaymentAttempt::STATUS_CANCELLED,
            'deny', 'failure' => OrderGatewayPaymentAttempt::STATUS_FAILED,
            default => OrderGatewayPaymentAttempt::STATUS_PENDING,
        };

        return DB::transaction(function () use ($attempt, $providerStatus, $mappedStatus): string {
            $lockedAttempt = OrderGatewayPaymentAttempt::query()
                ->withoutGlobalScope('tenant')
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedAttempt->status === OrderGatewayPaymentAttempt::STATUS_SETTLED) {
                return 'already_settled';
            }

            $isLegacyAmbiguousFailure = $lockedAttempt->status === OrderGatewayPaymentAttempt::STATUS_FAILED
                && $lockedAttempt->failure_reason === 'QRIS transaction creation failed.';

            if ($mappedStatus === OrderGatewayPaymentAttempt::STATUS_PENDING
                && in_array($lockedAttempt->status, [
                    OrderGatewayPaymentAttempt::STATUS_FAILED,
                    OrderGatewayPaymentAttempt::STATUS_EXPIRED,
                    OrderGatewayPaymentAttempt::STATUS_CANCELLED,
                ], true)
                && ! $isLegacyAmbiguousFailure) {
                return 'stale_notification_ignored';
            }

            if ($mappedStatus === OrderGatewayPaymentAttempt::STATUS_SETTLED) {
                $order = Order::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $lockedAttempt->tenant_id)
                    ->whereKey($lockedAttempt->order_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $attemptAmount = BigDecimal::of((string) $lockedAttempt->amount)->toScale(2);
                $remainingBalance = BigDecimal::of($order->balanceDue())->toScale(2);

                if ($attemptAmount->isGreaterThan($remainingBalance)) {
                    throw new RuntimeException(
                        'Pembayaran QRIS yang telah diselesaikan melebihi sisa tagihan. Diperlukan rekonsiliasi manual sebelum pembayaran dapat dibukukan.',
                    );
                }

                $method = TenantPaymentMethod::query()
                    ->withoutGlobalScope('tenant')
                    ->where('tenant_id', $lockedAttempt->tenant_id)
                    ->findOrFail($lockedAttempt->payment_method_id);

                $payment = Payment::query()
                    ->withoutGlobalScope('tenant')
                    ->firstOrCreate(
                        [
                            'order_id' => $order->getKey(),
                            'idempotency_key' => 'midtrans:'.$lockedAttempt->getKey(),
                        ],
                        [
                            'tenant_id' => $lockedAttempt->tenant_id,
                            'branch_id' => $lockedAttempt->branch_id,
                            'order_id' => $order->getKey(),
                            'received_by' => null,
                            'type' => PaymentType::Payment,
                            'method' => $method->category,
                            'payment_method_id' => $method->getKey(),
                            'method_name_snapshot' => $method->name,
                            'method_details_snapshot' => $method->snapshotDetails(),
                            'amount' => $lockedAttempt->amount,
                            'change_amount' => '0.00',
                            'paid_at' => now(),
                            'reference' => $lockedAttempt->provider_reference,
                            'notes' => 'Midtrans '.strtoupper($lockedAttempt->environment),
                            'idempotency_key' => 'midtrans:'.$lockedAttempt->getKey(),
                        ],
                    );

                app(PostOrderRevenue::class)->handle($order);
                app(PostPaymentToAccounting::class)->handle($payment);
                $order->recalculatePayment();

                $lockedAttempt->forceFill([
                    'status' => OrderGatewayPaymentAttempt::STATUS_SETTLED,
                    'provider_transaction_id' => $providerStatus['transaction_id'] ?? null,
                    'payment_type' => $providerStatus['payment_type'] ?? null,
                    'paid_at' => $providerStatus['settlement_time'] ?? now(),
                    'failure_reason' => null,
                ])->save();

                return 'paid';            }

            $expiresAt = $lockedAttempt->expires_at;

            if (filled($providerStatus['expiry_time'] ?? null)) {
                try {
                    $expiresAt = Carbon::parse((string) $providerStatus['expiry_time']);
                } catch (\Throwable) {
                    // Preserve the last known expiry if Midtrans returns an invalid timestamp.
                }
            }

            $lockedAttempt->forceFill([
                'status' => $mappedStatus,
                'provider_transaction_id' => $providerStatus['transaction_id'] ?? $lockedAttempt->provider_transaction_id,
                'payment_type' => $providerStatus['payment_type'] ?? $lockedAttempt->payment_type,
                'expires_at' => $expiresAt,
                'failure_reason' => in_array($mappedStatus, [
                    OrderGatewayPaymentAttempt::STATUS_FAILED,
                    OrderGatewayPaymentAttempt::STATUS_EXPIRED,
                    OrderGatewayPaymentAttempt::STATUS_CANCELLED,
                ], true) ? (string) ($providerStatus['status_message'] ?? $mappedStatus) : null,
            ])->save();

            return $mappedStatus;
        });
    }
}