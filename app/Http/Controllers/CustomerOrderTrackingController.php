<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\TenantPaymentGatewayConfiguration;
use App\Models\TenantPaymentMethod;
use App\Services\PaymentGateways\TenantOrderMidtransPaymentService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

class CustomerOrderTrackingController extends Controller
{
    public function __invoke(string $token, TenantOrderMidtransPaymentService $payments)
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{64}$/', $token) === 1, 404);

        // Relations must ignore the authenticated user's tenant scope:
        // the tracking link is public, and a visitor who happens to be
        // logged in as staff of another tenant (UAT-002) must still see
        // the page instead of a 404 / empty relations. The token hash
        // lookup below is the authorization boundary. Kept in a variable
        // so the same constraints can be reapplied after $order->refresh(),
        // which reloads already-loaded relations through their normal
        // tenant scopes.
        $publicRelations = [
            'tenant',
            // whereNull('deleted_at') preserves the soft-delete scope:
            // an archived outlet must not be treated as a valid QRIS
            // location (the payment service reloads branch with normal
            // scopes, where a deleted branch is null). The tracking page
            // itself still renders without the branch name.
            'branch' => fn ($query) => $query->withoutGlobalScopes()->whereNull('deleted_at'),
            'courierTasks' => fn ($query) => $query->withoutGlobalScopes()->orderBy('created_at')->orderBy('id'),
            'statusLogs' => fn ($query) => $query->withoutGlobalScopes()->orderBy('created_at')->orderBy('id'),
        ];

        $order = Order::query()
            ->withoutGlobalScopes()
            ->where('tracking_token_hash', hash('sha256', $token))
            ->whereNull('tracking_revoked_at')
            ->where(function ($query): void {
                $query->whereNull('tracking_expires_at')
                    ->orWhere('tracking_expires_at', '>', now());
            })
            ->with($publicRelations)
            ->first();

        abort_unless($order !== null && $order->tenant?->is_active, 404);

        $qrisAttempt = null;
        $hasUnresolvedQrisAttempt = false;

        if ($order->status !== OrderStatus::Cancelled
            && $order->payment_status?->value !== 'paid'
            && $this->hasWholeRupiahBalance($order)) {
            $candidate = OrderGatewayPaymentAttempt::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $order->tenant_id)
                ->where('order_id', $order->getKey())
                ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
                ->where(function ($query): void {
                    $query->whereIn('status', [
                        OrderGatewayPaymentAttempt::STATUS_CREATING,
                        OrderGatewayPaymentAttempt::STATUS_PENDING,
                    ])->orWhere(function ($legacyQuery): void {
                        $legacyQuery->where('status', OrderGatewayPaymentAttempt::STATUS_FAILED)
                            ->where('failure_reason', 'QRIS transaction creation failed.');
                    });
                })
                ->latest('id')
                ->first();

            if ($candidate !== null) {
                try {
                    $refreshedStatus = $payments->refreshPublicStatus($candidate);
                    $candidate->refresh();
                    $order->refresh();
                    // refresh() reloads loaded relations through their
                    // normal tenant scopes, which would drop the public
                    // tracking details for a visitor logged in as staff of
                    // another tenant; reapply the public constraints.
                    $order->load($publicRelations);

                    if ($refreshedStatus === OrderGatewayPaymentAttempt::STATUS_PENDING
                        && $candidate->status === OrderGatewayPaymentAttempt::STATUS_PENDING
                        && filled($candidate->provider_transaction_id)
                        && ($candidate->expires_at === null || $candidate->expires_at->isFuture())
                        && $order->payment_status?->value !== 'paid'
                        && $this->hasWholeRupiahBalance($order)
                        && (float) $candidate->amount <= (float) $order->balanceDue()) {
                        $qrisAttempt = $candidate;
                    } elseif (in_array($candidate->status, [
                        OrderGatewayPaymentAttempt::STATUS_CREATING,
                        OrderGatewayPaymentAttempt::STATUS_PENDING,
                    ], true) || ($candidate->status === OrderGatewayPaymentAttempt::STATUS_FAILED
                        && $candidate->failure_reason === 'QRIS transaction creation failed.')) {
                        $hasUnresolvedQrisAttempt = true;
                    }
                } catch (\Throwable $exception) {
                    report($exception);
                    $hasUnresolvedQrisAttempt = true;
                }
            }
        }

        $qrisMethod = TenantPaymentMethod::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $order->tenant_id)
            ->where('code', 'midtrans')
            ->where('is_active', true)
            ->first();

        $qrisConfiguration = TenantPaymentGatewayConfiguration::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $order->tenant_id)
            ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
            ->where('is_active', true)
            ->first();

        $canPayWithQris = $qrisAttempt === null
            && ! $hasUnresolvedQrisAttempt
            && $order->status !== OrderStatus::Cancelled
            && $order->payment_status?->value !== 'paid'
            && $this->hasWholeRupiahBalance($order)
            && $qrisMethod !== null
            && $qrisMethod->processing_type === 'gateway'
            && $qrisMethod->category?->value === 'gateway'
            && $order->branch !== null
            && $qrisMethod->isAvailableAt($order->branch)
            && $qrisConfiguration !== null
            && $qrisConfiguration->isConfigured();

        return response()->view('orders.track', [
            'order' => $order,
            'canPayWithQris' => $canPayWithQris,
            'qrisAttempt' => $qrisAttempt,
            'qrisImageUrl' => $qrisAttempt !== null
                ? route('customer.orders.track.qris', ['token' => $token])
                : null,
        ])
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    private function hasWholeRupiahBalance(Order $order): bool
    {
        try {
            $balance = BigDecimal::of((string) $order->balanceDue());
            return $balance->isGreaterThan(0)
                && $balance->isEqualTo($balance->toScale(0, RoundingMode::Down));
        } catch (\Throwable) {
            return false;
        }
    }
}
