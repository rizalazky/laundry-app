<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\TenantPaymentGatewayConfiguration;
use App\Services\PaymentGateways\TenantOrderMidtransPaymentService;

class CustomerOrderTrackingController extends Controller
{
    public function __invoke(string $token, TenantOrderMidtransPaymentService $payments)
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{64}$/', $token) === 1, 404);

        $order = Order::query()
            ->withoutGlobalScopes()
            ->where('tracking_token_hash', hash('sha256', $token))
            ->whereNull('tracking_revoked_at')
            ->where(function ($query): void {
                $query->whereNull('tracking_expires_at')
                    ->orWhere('tracking_expires_at', '>', now());
            })
            ->with([
                'tenant',
                'branch',
                'courierTasks' => fn ($query) => $query->orderBy('created_at')->orderBy('id'),
                'statusLogs' => fn ($query) => $query->orderBy('created_at')->orderBy('id'),
            ])
            ->first();

        abort_unless($order !== null && $order->tenant?->is_active, 404);

        $qrisAttempt = null;

        if ($order->payment_status?->value !== 'paid' && (float) $order->balanceDue() > 0) {
            $candidate = OrderGatewayPaymentAttempt::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $order->tenant_id)
                ->where('order_id', $order->getKey())
                ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
                ->where('status', OrderGatewayPaymentAttempt::STATUS_PENDING)
                ->latest('id')
                ->first();

            if ($candidate !== null
                && ($candidate->expires_at === null || $candidate->expires_at->isFuture())
                && (float) $candidate->amount > 0
                && (float) $candidate->amount <= (float) $order->balanceDue()) {
                try {
                    $refreshedStatus = $payments->refreshPublicStatus($candidate);
                    $candidate->refresh();
                    $order->refresh();

                    if ($refreshedStatus === OrderGatewayPaymentAttempt::STATUS_PENDING
                        && $candidate->status === OrderGatewayPaymentAttempt::STATUS_PENDING
                        && ($candidate->expires_at === null || $candidate->expires_at->isFuture())
                        && $order->payment_status?->value !== 'paid'
                        && (float) $order->balanceDue() > 0
                        && (float) $candidate->amount <= (float) $order->balanceDue()) {
                        $qrisAttempt = $candidate;
                    }
                } catch (\Throwable $exception) {
                    report($exception);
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
            ->where('environment', $qrisAttempt?->environment ?? TenantPaymentGatewayConfiguration::query()
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $order->tenant_id)
                ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
                ->where('is_active', true)
                ->value('environment'))
            ->first();

        $canPayWithQris = $qrisAttempt === null
            && $order->payment_status?->value !== 'paid'
            && (float) $order->balanceDue() > 0
            && $qrisMethod !== null
            && $qrisMethod->processing_type === 'gateway'
            && $qrisMethod->category?->value === 'gateway'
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
}
