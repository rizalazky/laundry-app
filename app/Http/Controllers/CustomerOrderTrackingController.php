<?php

namespace App\Http\Controllers;

use App\Models\Order;

class CustomerOrderTrackingController extends Controller
{
    public function __invoke(string $token)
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

        return response()->view('orders.track', ['order' => $order])
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
