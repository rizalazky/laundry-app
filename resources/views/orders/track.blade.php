<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Status Pesanan {{ $order->invoice_no }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 24px 16px; background: #f3f4f6; color: #111827; font-family: system-ui, sans-serif; }
        main { width: min(100%, 560px); margin: 0 auto; }
        .card { background: #fff; border: 1px solid #e5e7eb; border-radius: 16px; padding: 24px; margin-bottom: 16px; }
        .muted { color: #6b7280; }
        .eyebrow { font-size: 12px; letter-spacing: .08em; text-transform: uppercase; color: #6b7280; }
        h1 { margin: 8px 0 4px; font-size: 24px; }
        h2 { margin: 0 0 16px; font-size: 16px; }
        .status { display: inline-block; margin-top: 16px; padding: 8px 12px; border-radius: 999px; background: #eff6ff; color: #1d4ed8; font-weight: 700; }
        .details { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-top: 20px; }
        .detail-label { display: block; font-size: 12px; color: #6b7280; margin-bottom: 4px; }
        .detail-value { font-weight: 600; }
        ol { list-style: none; padding: 0; margin: 0; }
        li { position: relative; padding: 0 0 20px 28px; border-left: 2px solid #e5e7eb; margin-left: 8px; }
        li:last-child { border-left-color: transparent; padding-bottom: 0; }
        li::before { content: ''; position: absolute; left: -7px; top: 2px; width: 12px; height: 12px; border-radius: 50%; background: #9ca3af; }
        li.current::before { background: #2563eb; box-shadow: 0 0 0 4px #dbeafe; }
        .stage { font-weight: 650; }
        .time { display: block; margin-top: 3px; color: #6b7280; font-size: 12px; }
        .footer { text-align: center; color: #6b7280; font-size: 12px; padding: 8px; }
        .payment-status { display: inline-block; padding: 7px 11px; border-radius: 999px; font-size: 13px; font-weight: 700; }
        .payment-status.paid { background: #dcfce7; color: #166534; }
        .payment-status.unpaid { background: #fee2e2; color: #991b1b; }
        .payment-status.partial { background: #fef3c7; color: #92400e; }
        .qris-wrap { text-align: center; padding: 18px 12px; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 12px; }
        .qris-image { display: block; width: min(100%, 280px); height: auto; margin: 12px auto; }
        .amount { font-size: 22px; font-weight: 750; margin: 8px 0; }
        @media (max-width: 420px) { .details { grid-template-columns: 1fr; gap: 12px; } }
    </style>
</head>
<body>
<main>
    <section class="card">
        <div class="eyebrow">{{ $order->tenant->name }}@if ($order->branch) · {{ $order->branch->name }}@endif</div>
        <h1>Status Pesanan</h1>
        <div class="muted">Nomor nota {{ $order->invoice_no }}</div>
        <div class="status">{{ $order->status->label() }}</div>
        <div class="details">
            <div>
                <span class="detail-label">Tanggal diterima</span>
                <span class="detail-value">{{ $order->order_date->format('d M Y, H:i') }}</span>
            </div>
            <div>
                <span class="detail-label">Estimasi selesai</span>
                <span class="detail-value">{{ $order->due_at?->format('d M Y, H:i') ?? 'Belum ditentukan' }}</span>
            </div>
        </div>
    </section>

    <section class="card">
        <h2>Pembayaran</h2>
        @php
            $paymentStatus = $order->payment_status;
            $statusValue = $paymentStatus?->value ?? 'unpaid';
            $statusLabel = $paymentStatus?->label() ?? 'Belum Bayar';
        @endphp
        <div class="payment-status {{ $statusValue === 'paid' ? 'paid' : ($statusValue === 'partial' ? 'partial' : 'unpaid') }}">
            {{ $statusLabel }}
        </div>
        <div class="details">
            <div>
                <span class="detail-label">Total tagihan</span>
                <span class="detail-value">Rp {{ \App\Support\MoneyFormatter::format($order->total) }}</span>
            </div>
            <div>
                <span class="detail-label">Sudah dibayar</span>
                <span class="detail-value">Rp {{ \App\Support\MoneyFormatter::format($order->paid_amount) }}</span>
            </div>
            <div>
                <span class="detail-label">Sisa tagihan</span>
                <span class="detail-value">Rp {{ \App\Support\MoneyFormatter::format(max(0, (float) $order->balanceDue())) }}</span>
            </div>
        </div>

        @if ($paymentStatus?->value === 'paid' || (float) $order->balanceDue() <= 0)
            <div class="qris-wrap" style="margin-top: 20px;">
                <div class="payment-status paid">LUNAS</div>
                <p class="muted" style="margin-bottom: 0;">Terima kasih, pembayaran pesanan ini sudah kami terima.</p>
            </div>
        @elseif ($qrisAttempt !== null && $qrisImageUrl !== null)
            <div class="qris-wrap" style="margin-top: 20px;">
                <strong>Scan QRIS untuk membayar</strong>
                <div class="amount">Rp {{ \App\Support\MoneyFormatter::format($qrisAttempt->amount) }}</div>
                <img class="qris-image" src="{{ $qrisImageUrl }}" alt="QRIS pembayaran pesanan">
                <p class="muted" style="margin-bottom: 0;">Gunakan aplikasi pembayaran yang mendukung QRIS. QRIS hanya berlaku selama transaksi masih aktif.</p>
            </div>
        @else
            @if (session('qris_error'))
                <p role="alert" style="margin-top: 18px; color: #b91c1c;">{{ session('qris_error') }}</p>
            @endif
            @if (($canPayWithQris ?? false) && (float) $order->balanceDue() > 0)
                <div class="qris-wrap" style="margin-top: 20px;">
                    <strong>Bayar dengan QRIS</strong>
                    <div class="amount">Rp {{ \App\Support\MoneyFormatter::format(max(0, (float) $order->balanceDue())) }}</div>
                    <p class="muted">QRIS akan dibuat setelah Anda menekan tombol di bawah.</p>
                    <form method="POST" action="{{ route('customer.orders.track.qris.start', ['token' => request()->route('token')]) }}">
                        @csrf
                        <button type="submit" style="width: 100%; border: 0; border-radius: 10px; padding: 14px 18px; background: #2563eb; color: #fff; font: inherit; font-weight: 700; cursor: pointer;">
                            Bayar dengan QRIS
                        </button>
                    </form>
                </div>
            @elseif ((float) $order->balanceDue() > 0)
                <p class="muted" style="margin-top: 18px; margin-bottom: 0;">Pembayaran QRIS belum tersedia saat ini. Silakan hubungi kasir laundry.</p>
            @endif
        @endif
    </section>

    <section class="card">
        <h2>Riwayat proses</h2>
        @if ($order->statusLogs->isNotEmpty())
            <ol>
                @foreach ($order->statusLogs as $log)
                    <li @class(['current' => $loop->last])>
                        <span class="stage">{{ $log->to_status->label() }}</span>
                        <span class="time">{{ $log->created_at?->format('d M Y, H:i') ?? 'Waktu tidak tersedia' }}</span>
                    </li>
                @endforeach
            </ol>
        @else
            <p class="muted">{{ $order->status->label() }}</p>
        @endif
    </section>


    @if ($order->courierTasks->isNotEmpty())
        <section class="card">
            <h2>Pickup &amp; Delivery</h2>
            @foreach ($order->courierTasks as $task)
                <div style="padding: 12px 0; border-bottom: 1px solid #e5e7eb;">
                    <div class="stage">{{ $task->task_type->label() }}</div>
                    <div class="status" style="margin-top: 8px;">{{ $task->status->label() }}</div>
                    <div class="time">
                        @if ($task->started_at)
                            Mulai: {{ $task->started_at->format('d M Y, H:i') }}
                        @endif
                        @if ($task->completed_at)
                            · Selesai: {{ $task->completed_at->format('d M Y, H:i') }}
                        @endif
                    </div>
                </div>
            @endforeach
        </section>
    @endif

    <p class="footer">Informasi ini diperbarui mengikuti status pesanan dari laundry.</p>
</main>
</body>
</html>
