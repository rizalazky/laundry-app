<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\TenantPaymentGatewayConfiguration;
use App\Services\PaymentGateways\MidtransTenantGatewayClient;
use App\Services\PaymentGateways\TenantOrderMidtransPaymentService;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class CustomerOrderTrackingQrisController extends Controller
{
    public function __invoke(
        Request $request,
        string $token,
        MidtransTenantGatewayClient $gateway,
        TenantOrderMidtransPaymentService $payments,
    ): Response {
        $order = $this->findTrackableOrder($token);

        abort_unless($order !== null && $order->tenant?->is_active, 404);
        abort_if(
            $order->status === OrderStatus::Cancelled
                || $order->payment_status?->value === 'paid'
                || (float) $order->balanceDue() <= 0,
            404,
        );

        $attempt = OrderGatewayPaymentAttempt::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $order->tenant_id)
            ->where('order_id', $order->getKey())
            ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
            ->where('status', OrderGatewayPaymentAttempt::STATUS_PENDING)
            ->latest('id')
            ->first();

        abort_unless(
            $attempt !== null
                && filled($attempt->provider_transaction_id)
                && ($attempt->expires_at === null || $attempt->expires_at->isFuture())
                && (float) $attempt->amount > 0
                && (float) $attempt->amount <= (float) $order->balanceDue(),
            404,
        );

        try {
            $status = $payments->refreshPublicStatus($attempt);
        } catch (RuntimeException $exception) {
            report($exception);
            abort(404);
        }

        $attempt->refresh();
        $order->refresh();

        abort_unless(
            $status === OrderGatewayPaymentAttempt::STATUS_PENDING
                && $attempt->status === OrderGatewayPaymentAttempt::STATUS_PENDING
                && ($attempt->expires_at === null || $attempt->expires_at->isFuture())
                && $order->payment_status?->value !== 'paid'
                && (float) $order->balanceDue() > 0
                && (float) $attempt->amount <= (float) $order->balanceDue(),
            404,
        );

        $configuration = TenantPaymentGatewayConfiguration::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $attempt->tenant_id)
            ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
            ->where('environment', $attempt->environment)
            ->first();

        abort_unless($configuration !== null && $configuration->isConfigured(), 404);

        try {
            $image = $gateway->getQrisCodeImage(
                $configuration,
                (string) $attempt->provider_transaction_id,
            );
        } catch (RuntimeException $exception) {
            report($exception);
            abort(404);
        }

        return response($image['body'], 200, [
            'Content-Type' => $image['content_type'],
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private function findTrackableOrder(string $token): ?Order
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{64}$/', $token) === 1, 404);

        return Order::query()
            ->withoutGlobalScopes()
            ->where('tracking_token_hash', hash('sha256', $token))
            ->whereNull('tracking_revoked_at')
            ->where(function ($query): void {
                $query->whereNull('tracking_expires_at')
                    ->orWhere('tracking_expires_at', '>', now());
            })
            ->with('tenant')
            ->first();
    }
}
