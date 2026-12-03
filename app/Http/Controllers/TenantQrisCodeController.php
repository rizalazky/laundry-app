<?php

namespace App\Http\Controllers;

use App\Actions\Orders\OrderActionAuthorization;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\TenantPaymentGatewayConfiguration;
use App\Models\User;
use App\Services\PaymentGateways\MidtransTenantGatewayClient;
use DomainException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TenantQrisCodeController extends Controller
{
    public function __invoke(
        Request $request,
        int $attempt,
        MidtransTenantGatewayClient $gateway,
        OrderActionAuthorization $authorization,
    ): Response {
        $user = $request->user();

        abort_unless($user instanceof User && $user->tenant_id !== null, 403);

        $paymentAttempt = OrderGatewayPaymentAttempt::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $user->tenant_id)
            ->whereKey($attempt)
            ->firstOrFail();

        abort_unless(
            $paymentAttempt->provider === TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS
                && $paymentAttempt->status === OrderGatewayPaymentAttempt::STATUS_PENDING
                && filled($paymentAttempt->provider_transaction_id),
            404,
        );

        $order = $paymentAttempt->order;

        abort_unless(
            $order !== null
                && (int) $order->tenant_id === (int) $user->tenant_id
                && (int) $order->branch_id === (int) $paymentAttempt->branch_id,
            404,
        );

        abort_unless(
            in_array($user->role, ['tenant_owner', 'branch_manager', 'cashier'], true),
            403,
        );

        try {
            $authorization->authorizeOrder(
                $user,
                $order,
                ['tenant_owner', 'branch_manager', 'cashier'],
            );
        } catch (DomainException) {
            abort(403);
        }

        $configuration = TenantPaymentGatewayConfiguration::query()
            ->withoutGlobalScope('tenant')
            ->where('tenant_id', $paymentAttempt->tenant_id)
            ->where('provider', TenantPaymentGatewayConfiguration::PROVIDER_MIDTRANS)
            ->where('environment', $paymentAttempt->environment)
            ->firstOrFail();

        abort_unless($configuration->isConfigured(), 404);

        $image = $gateway->getQrisCodeImage(
            $configuration,
            (string) $paymentAttempt->provider_transaction_id,
        );

        return response($image['body'], 200, [
            'Content-Type' => $image['content_type'],
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
