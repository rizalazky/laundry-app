<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\PaymentWebhookEvent;
use App\Services\PaymentGateways\PaymentGatewayInterface;
use App\Services\PaymentGateways\PaymentWebhookEventRecorder;
use App\Services\PaymentGateways\TenantOrderMidtransPaymentService;
use App\Services\SubscriptionPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class MidtransWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        TenantOrderMidtransPaymentService $tenantOrderPayments,
    ): JsonResponse {
        $payload = $request->json()->all();

        foreach (['order_id', 'status_code', 'gross_amount', 'signature_key'] as $field) {
            if (! isset($payload[$field]) || ! is_scalar($payload[$field]) || trim((string) $payload[$field]) === '') {
                return response()->json([
                    'message' => 'Invalid notification payload.',
                    'missing_field' => $field,
                ], 400);
            }
        }

        // Order payments resolve their own tenant/environment credentials from
        // the immutable payment attempt reference. Subscription billing keeps
        // its existing platform-level credential path below.
        if (str_starts_with((string) $payload['order_id'], 'LND-')) {
            try {
                $result = $tenantOrderPayments->handleWebhook($payload);

                if ($result === 'already_processing') {
                    return response()->json([
                        'received' => false,
                        'result' => $result,
                    ], 503);
                }

                return response()->json([
                    'received' => true,
                    'result' => $result,
                ]);
            } catch (InvalidArgumentException) {
                return response()->json(['message' => 'Invalid webhook signature.'], 403);
            } catch (Throwable $exception) {
                Log::warning('Tenant Midtrans webhook reconciliation failed.', [
                    'order_id' => (string) $payload['order_id'],
                    'exception' => class_basename($exception),
                ]);

                return response()->json(['message' => 'Webhook processing failed.'], 503);
            }
        }

        if (config('services.payment_gateway.driver') !== 'midtrans') {
            return response()->json(['message' => 'Payment provider is not available.'], 503);
        }

        $gateway = app(PaymentGatewayInterface::class);
        $payments = app(SubscriptionPaymentService::class);
        $events = app(PaymentWebhookEventRecorder::class);

        if (! $gateway->verifyWebhook($payload, $request->headers->all())) {
            Log::warning('Midtrans subscription webhook signature verification failed.', [
                'order_id' => (string) $payload['order_id'],
                'has_signature_secret_key' => filled(config('services.midtrans.signature_secret_key')),
            ]);

            return response()->json(['message' => 'Invalid webhook signature.'], 403);
        }

        $event = $events->recordMidtrans($payload);

        $claim = DB::transaction(function () use ($event): string {
            $lockedEvent = PaymentWebhookEvent::query()
                ->whereKey($event->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($lockedEvent->status, ['processed', 'ignored'], true)) {
                return 'already_processed';
            }

            if (
                $lockedEvent->status === 'processing'
                && $lockedEvent->processing_started_at?->greaterThan(now()->subMinutes(5))
            ) {
                return 'already_processing';
            }

            $lockedEvent->forceFill([
                'status' => 'processing',
                'processing_attempts' => $lockedEvent->processing_attempts + 1,
                'processing_started_at' => now(),
                'last_error' => null,
            ])->save();

            return 'process';
        });

        if ($claim === 'already_processed') {
            return response()->json(['received' => true, 'result' => 'already_processed']);
        }

        if ($claim === 'already_processing') {
            return response()->json(['received' => false, 'result' => 'already_processing'], 503);
        }

        try {
            if (str_starts_with((string) $payload['order_id'], 'payment_notif_test_')) {
                $result = 'test_notification';
                $eventStatus = 'ignored';
            } else {
                $result = $payments->handleMidtransWebhook($payload);
                $eventStatus = $result === 'unknown_payment' ? 'ignored' : 'processed';
            }

            $event->forceFill([
                'status' => $eventStatus,
                'processing_result' => $result,
                'processing_started_at' => null,
                'processed_at' => now(),
                'last_error' => null,
            ])->save();

            if ($result === 'test_notification') {
                return response()->json(['received' => true, 'test' => true]);
            }

            return response()->json(['received' => true, 'result' => $result]);
        } catch (Throwable $exception) {
            $event->forceFill([
                'status' => 'failed',
                'processing_started_at' => null,
                'last_error' => class_basename($exception),
            ])->save();

            throw $exception;
        }
    }
}
