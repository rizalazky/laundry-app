<?php

namespace App\Support;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use Brick\Math\BigDecimal;

class OrderWhatsAppLink
{
    /**
     * Manual wa.me redirect telling the customer their order is ready for
     * pickup. Same pattern as the POS receipt message: staff taps the
     * button and sends it from their own WhatsApp, no API involved.
     */
    public static function readyForPickupUrl(Order $order): ?string
    {
        if ($order->status !== OrderStatus::Ready) {
            return null;
        }

        $order->loadMissing(['tenant', 'branch', 'customer']);

        $phone = Customer::normalizePhone($order->customer?->phone);

        if ($phone === null || ! preg_match('/^62\d{8,13}$/', $phone)) {
            return null;
        }

        $balanceDue = BigDecimal::of($order->balanceDue());

        $message = [
            'Halo Kak '.($order->customer?->name ?? 'Pelanggan').',',
            '',
            'Pesanan laundry Anda di '.$order->tenant->name.' ('.$order->branch->name.') sudah siap diambil.',
            '',
            'Nomor Nota : '.$order->invoice_no,
            'Status pesanan: '.OrderStatus::Ready->label(),
            $balanceDue->isGreaterThan(0)
                ? 'Sisa tagihan : Rp '.MoneyFormatter::format($balanceDue)
                : 'Pembayaran : Lunas',
        ];

        if ($order->tracking_revoked_at === null
            && ($order->tracking_expires_at === null || $order->tracking_expires_at->isFuture())) {
            $message[] = '';
            $message[] = 'Cek status pesanan:';
            $message[] = route('customer.orders.track', ['token' => $order->tracking_token]);
        }

        $message[] = '';
        $message[] = 'Terima kasih telah mempercayakan laundry Anda kepada '.$order->tenant->name.'.';

        return 'https://wa.me/'.$phone.'?text='.rawurlencode(implode("\n", $message));
    }
}
