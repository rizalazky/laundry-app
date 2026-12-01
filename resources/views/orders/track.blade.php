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
        @media (max-width: 420px) { .details { grid-template-columns: 1fr; gap: 12px; } }
    </style>
</head>
<body>
<main>
    <section class="card">
        <div class="eyebrow">{{ $order->tenant->name }} · {{ $order->branch->name }}</div>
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
