<?php

namespace App\Http\Controllers;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderGatewayPaymentAttempt;
use App\Models\TenantPaymentGatewayConfiguration;
use App\Services\PaymentGateways\TenantOrderMidtransPaymentService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\RedirectResponse;

class StartCustomerOrderTrackingQrisController extends Controller
{
    public function __invoke(
        string $token,
        TenantOrderMidtransPaymentService $payments,
    ): RedirectResponse {
        $order = $this->findTrackableOrder($token);

        abort_unless($order !== null && $order->tenant?->is_active, 404);
        abort_if(
            $order->status === OrderStatus::Cancelled
                || $order->payment_status?->value === 'paid'
                || ! $this->hasWholeRupiahBalance($order),
            404,
        );

        $activeAttempt = OrderGatewayPaymentAttempt::query()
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

        if ($activeAttempt !== null) {
            try {
                $payments->refreshPublicStatus($activeAttempt);
                $activeAttempt->refresh();
                $order->refresh();
            } catch (\Throwable $exception) {
                report($exception);

                return redirect()
                    ->route('customer.orders.track', ['token' => $token])
                    ->with('qris_error', 'Status pembayaran sedang diperiksa. Silakan muat ulang beberapa saat lagi.');
            }

            // Reuse the existing attempt. Never create a second charge while
            // Midtrans still considers the previous transaction active.
            if (in_array($activeAttempt->status, [
                OrderGatewayPaymentAttempt::STATUS_CREATING,
                OrderGatewayPaymentAttempt::STATUS_PENDING,
            ], true)) {
                return redirect()->route('customer.orders.track', ['token' => $token]);
            }

            if ($activeAttempt->status === OrderGatewayPaymentAttempt::STATUS_FAILED
                && $activeAttempt->failure_reason === 'QRIS transaction creation failed.') {
                return redirect()
                    ->route('customer.orders.track', ['token' => $token])
                    ->with('qris_error', 'Status transaksi QRIS sebelumnya belum dapat dipastikan. Silakan coba lagi beberapa saat atau hubungi kasir.');
            }
        }

        try {
            $payments->startForPublicTracking($order);
        } catch (\Throwable $exception) {
            report($exception);

            return redirect()
                ->route('customer.orders.track', ['token' => $token])
                ->with('qris_error', 'QRIS belum dapat dibuat. Silakan coba kembali atau hubungi kasir.');
        }

        return redirect()->route('customer.orders.track', ['token' => $token]);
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
