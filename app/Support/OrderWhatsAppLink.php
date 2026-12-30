<?php

namespace App\Support;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use App\Models\Customer;
use App\Models\Order;

class OrderWhatsAppLink
{
    /**
     * Manual wa.me redirect with the shared order message template.
     * Used by the POS receipt button and the order-detail button alike:
     * staff taps the button and sends it from their own WhatsApp, no API.
     */
    public static function messageUrl(Order $order): ?string
    {
        $order->loadMissing([
            'tenant',
            'branch',
            'customer',
            'items',
            'payments' => fn ($query) => $query->with('receiver')->orderBy('paid_at')->orderBy('id'),
        ]);

        $phone = Customer::normalizePhone($order->customer?->phone);

        if ($phone === null) {
            return null;
        }

        $formatMoney = static function ($amount): string {
            $number = (float) $amount;
            $decimals = fmod($number, 1.0) === 0.0 ? 0 : 2;

            return 'Rp '.number_format($number, $decimals, ',', '.');
        };

        $formatQuantity = static fn ($quantity): string => rtrim(
            rtrim(number_format((float) $quantity, 2, ',', '.'), '0'),
            ',',
        );

        $unitLabel = static fn ($unit): string => match ($unit->value) {
            'pcs' => 'Barang',
            'kg' => 'KG',
            'm2' => 'm²',
            default => $unit->value,
        };

        $message = [
            'FAKTUR ELEKTRONIK TRANSAKSI REGULER',
            $order->tenant->name,
            $order->branch->name,
        ];

        if (filled($order->branch->address)) {
            $message[] = $order->branch->address;
        }

        if (filled($order->branch->phone)) {
            $message[] = $order->branch->phone;
        }

        $message = [
            ...$message,
            '',
            'Nomor Nota :',
            $order->invoice_no,
            '',
            'Pelanggan Yth :',
            $order->customer?->name ?? 'Pelanggan',
            '',
            'Terima : '.$order->order_date->format('d/m/Y H:i'),
            'Selesai : '.($order->due_at?->format('d/m/Y H:i') ?? 'Belum ditentukan'),
            '',
            '======================',
            'Detail pesanan:',
            'Layanan:',
        ];

        foreach ($order->items as $item) {
            $message[] = '✅ '.$item->service_name.', '.$formatQuantity($item->quantity).' '.$unitLabel($item->unit);
            $message[] = '@ '.$formatMoney($item->unit_price).', Total '.$formatMoney($item->subtotal);

            if (filled($item->notes)) {
                $message[] = 'Ket : '.$item->notes;
            }
        }

        $message = [
            ...$message,
            '',
            '==============',
            'Detail biaya :',
            'Total tagihan : '.$formatMoney($order->subtotal),
        ];

        if ((float) $order->discount > 0) {
            $message[] = 'Diskon : -'.$formatMoney($order->discount);
        }

        $message[] = 'Grand total : '.$formatMoney($order->total);
        $message[] = '';
        $message[] = 'Pembayaran :';

        foreach ($order->payments as $payment) {
            $prefix = $payment->type === PaymentType::Refund ? '↩️ Refund ' : '💵 ';
            $amount = $payment->type === PaymentType::Refund
                ? '-'.$formatMoney($payment->amount)
                : $formatMoney($payment->amount);

            $message[] = $prefix.$payment->method->label().' '.$amount;
        }

        if ($order->payments->isEmpty()) {
            $message[] = 'Belum ada pembayaran';
        }

        $message[] = '';
        $message[] = 'Sisa tagihan : '.$formatMoney($order->balanceDue());
        $message[] = '';
        // Derive from amounts, not the cached payment_status column, so a
        // settled order never says "Belum lunas" next to a Rp0 balance.
        $message[] = 'Status: '.(PaymentStatus::fromAmounts($order->total, $order->paid_amount) === PaymentStatus::Paid ? 'Lunas' : 'Belum lunas');
        $message[] = '';
        $message[] = 'Status pesanan: '.$order->status->label();

        if ($order->tracking_revoked_at === null
            && ($order->tracking_expires_at === null || $order->tracking_expires_at->isFuture())) {
            $message[] = '';
            $message[] = 'Cek status pesanan:';
            $message[] = route('customer.orders.track', ['token' => $order->tracking_token]);
        }

        if (filled($order->branch->receipt_footer)) {
            $message[] = '';
            $message[] = $order->branch->receipt_footer;
        } else {
            $message[] = '';
            $message[] = 'Terima kasih telah mempercayakan laundry Anda kepada '.$order->tenant->name.'.';
        }

        return 'https://wa.me/'.$phone.'?text='.rawurlencode(implode("\n", $message));
    }

    /**
     * Same shared template, only offered once the order is ready for pickup.
     */
    public static function readyForPickupUrl(Order $order): ?string
    {
        if ($order->status !== OrderStatus::Ready) {
            return null;
        }

        $phone = Customer::normalizePhone($order->customer?->phone);

        if ($phone === null || ! preg_match('/^62\d{8,13}$/', $phone)) {
            return null;
        }

        return self::messageUrl($order);
    }
}
