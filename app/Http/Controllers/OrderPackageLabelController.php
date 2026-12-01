<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderPackage;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class OrderPackageLabelController extends Controller
{
    public function __invoke(Order $order, int $package): View
    {
        Gate::authorize('view', $order);

        $order->load(['tenant', 'branch', 'workshop', 'customer']);

        abort_unless(
            $order->tenant?->is_active,
            403,
            'Akun bisnis Anda sedang dinonaktifkan.',
        );

        $productionPackage = OrderPackage::query()
            ->where('tenant_id', $order->tenant_id)
            ->where('order_id', $order->getKey())
            ->with(['items.progress'])
            ->findOrFail($package);

        abort_if($productionPackage->items->isEmpty(), 404);

        return view('orders.production-label', [
            'order' => $order,
            'package' => $productionPackage,
        ]);
    }
}
