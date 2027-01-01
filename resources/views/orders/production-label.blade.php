@php
    $quantity = fn ($value): string => rtrim(rtrim((string) $value, '0'), '.');
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Label {{ $order->invoice_no }} — {{ $package->code }}</title>
    <style>
        @page { margin: 4mm; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #111827; background: #f3f4f6; font-family: Arial, sans-serif; }
        .toolbar { display: flex; justify-content: center; padding: 12px; }
        .toolbar button { padding: 8px 16px; border: 1px solid #d1d5db; border-radius: 6px; background: #fff; cursor: pointer; }
        .label { width: 100%; max-width: 90mm; margin: 0 auto 24px; padding: 5mm; background: #fff; border: 1px solid #111827; }
        .center { text-align: center; }
        .brand { font-size: 17px; font-weight: 800; letter-spacing: .5px; }
        .invoice { margin-top: 4px; font-size: 22px; font-weight: 800; }
        .package { display: inline-block; margin: 8px 0; padding: 4px 10px; border: 2px solid #111827; font-size: 15px; font-weight: 800; }
        .meta { display: flex; justify-content: space-between; gap: 8px; margin: 3px 0; font-size: 12px; }
        .rule { border: 0; border-top: 1px dashed #6b7280; margin: 8px 0; }
        .item { padding: 7px 0; border-bottom: 1px solid #d1d5db; }
        .item:last-child { border-bottom: 0; }
        .item-name { font-size: 16px; font-weight: 800; }
        .quantity { margin-top: 2px; font-size: 14px; font-weight: 700; }
        .notes { margin-top: 5px; padding: 6px; border-left: 3px solid #111827; background: #f3f4f6; font-size: 13px; white-space: pre-line; overflow-wrap: anywhere; }
        .status { margin-top: 5px; color: #4b5563; font-size: 11px; }
        .footer { margin-top: 8px; text-align: center; font-size: 10px; color: #4b5563; }
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .label { max-width: none; margin: 0; border: 0; padding: 0; }
        }
    </style>
</head>
<body>
    <div class="toolbar"><button type="button" onclick="window.print()">Cetak Label</button></div>

    <main class="label">
        <div class="center">
            <div class="brand">{{ $order->tenant->name }}</div>
            <div>Outlet: {{ $order->branch->name }}</div>
            @if ($order->workshop && $order->workshop->isNot($order->branch))
                <div>Workshop: {{ $order->workshop->name }}</div>
            @endif
            <div class="invoice">{{ $order->invoice_no }}</div>
            <div class="package">{{ $package->code }} · {{ $package->name }}</div>
        </div>

        <hr class="rule">

        <div class="meta"><strong>Pelanggan</strong><span>{{ $order->customer?->name ?? 'Pelanggan Dihapus' }}</span></div>
        <div class="meta"><strong>Tanggal order</strong><span>{{ $order->order_date->format('d/m/Y H:i') }}</span></div>
        @if ($order->due_at)
            <div class="meta"><strong>Estimasi selesai</strong><span>{{ $order->due_at->format('d/m/Y H:i') }}</span></div>
        @endif
        <div class="meta"><strong>Jumlah item paket</strong><span>{{ $package->items->count() }} item</span></div>

        <hr class="rule">

        @foreach ($package->items as $item)
            <section class="item">
                <div class="item-name">{{ $item->service_name }}</div>
                <div class="quantity">{{ $quantity($item->quantity) }} {{ $item->unit->value }}</div>
                @if (filled($item->notes))
                    <div class="notes"><strong>Instruksi:</strong>
{{ $item->notes }}</div>
                @endif
                @if ($item->progress?->status)
                    <div class="status">Tahap: {{ $item->progress->status->label() }}</div>
                @endif
            </section>
        @endforeach

        <div class="footer">Label produksi · {{ now()->format('d/m/Y H:i') }}</div>
    </main>
</body>
</html>
