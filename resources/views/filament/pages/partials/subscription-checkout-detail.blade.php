<div class="space-y-6">
    @php($quote = $record->quote_snapshot ?? [])
    <div class="grid gap-4 sm:grid-cols-2">
        <div>
            <p class="text-xs text-gray-500 dark:text-gray-400">Tenant</p>
            <p class="font-semibold text-gray-950 dark:text-white">{{ $record->tenant?->name ?? '—' }}</p>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $record->tenant?->owner_email ?? '—' }}</p>
        </div>
        <div>
            <p class="text-xs text-gray-500 dark:text-gray-400">Owner</p>
            <p class="font-semibold text-gray-950 dark:text-white">{{ $record->user?->name ?? '—' }}</p>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $record->user?->email ?? '—' }}</p>
        </div>
        <div>
            <p class="text-xs text-gray-500 dark:text-gray-400">Paket dan jenis pembelian</p>
            <p class="font-semibold text-gray-950 dark:text-white">{{ $record->plan?->name ?? '—' }}</p>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ str($record->change_type)->replace('_', ' ')->title() }} · {{ str($record->billing_interval)->title() }}</p>
        </div>
        <div>
            <p class="text-xs text-gray-500 dark:text-gray-400">Status checkout</p>
            <p class="font-semibold text-gray-950 dark:text-white">{{ str($record->status)->replace('_', ' ')->title() }}</p>
            <p class="text-sm text-gray-500 dark:text-gray-400">Dimulai {{ $record->created_at?->format('d M Y H:i') }}</p>
        </div>
    </div>

    <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-800">
        <h3 class="mb-3 text-sm font-semibold text-gray-950 dark:text-white">Quote snapshot</h3>
        <dl class="grid gap-3 sm:grid-cols-2">
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400">Harga paket</dt>
                <dd class="font-medium text-gray-950 dark:text-white">{{ $quote['currency'] ?? 'IDR' }} {{ \\App\\Support\\MoneyFormatter::format($quote['unit_price'] ?? 0) }}</dd>
            </div>
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400">Dibayar sekarang</dt>
                <dd class="font-medium text-gray-950 dark:text-white">{{ $quote['currency'] ?? 'IDR' }} {{ \\App\\Support\\MoneyFormatter::format($quote['amount_due_now'] ?? 0) }}</dd>
            </div>
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400">Tagihan periode berikutnya</dt>
                <dd class="font-medium text-gray-950 dark:text-white">{{ $quote['currency'] ?? 'IDR' }} {{ \\App\\Support\\MoneyFormatter::format($quote['next_period_amount'] ?? 0) }}</dd>
            </div>
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400">Periode layanan</dt>
                <dd class="font-medium text-gray-950 dark:text-white">
                    {{ isset($quote['period_start']) ? \\Illuminate\\Support\\Carbon::parse($quote['period_start'])->format('d M Y') : '—' }}
                    –
                    {{ isset($quote['period_end']) ? \\Illuminate\\Support\\Carbon::parse($quote['period_end'])->format('d M Y') : '—' }}
                </dd>
            </div>
        </dl>
    </div>

    <div>
        <h3 class="mb-3 text-sm font-semibold text-gray-950 dark:text-white">Timeline checkout</h3>
        <ol class="space-y-3">
            @forelse ($record->events as $event)
                <li class="flex gap-3">
                    <span class="mt-1 h-2 w-2 shrink-0 rounded-full bg-primary-500"></span>
                    <div class="min-w-0">
                        <p class="text-sm font-medium text-gray-950 dark:text-white">{{ str($event->event_type)->replace('_', ' ')->title() }}</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $event->occurred_at?->format('d M Y H:i:s') }} · {{ $event->actor?->name ?? 'System' }}</p>
                        @if ($event->from_status || $event->to_status)
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ $event->from_status ?? '—' }} → {{ $event->to_status ?? '—' }}</p>
                        @endif
                    </div>
                </li>
            @empty
                <li class="text-sm text-gray-500 dark:text-gray-400">Belum ada aktivitas.</li>
            @endforelse
        </ol>
    </div>

    <div>
        <h3 class="mb-3 text-sm font-semibold text-gray-950 dark:text-white">Invoice dan percobaan pembayaran</h3>
        @if ($record->invoice)
            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <p class="font-medium text-gray-950 dark:text-white">{{ $record->invoice->invoice_number }}</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $record->invoice->plan_name_snapshot }} · {{ $record->invoice->currency }} {{ \\App\\Support\\MoneyFormatter::format($record->invoice->total_amount) }}</p>
                    </div>
                    <x-filament::badge color="{{ $record->invoice->status === 'paid' ? 'success' : 'warning' }}">{{ str($record->invoice->status)->title() }}</x-filament::badge>
                </div>
                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Periode layanan {{ $record->invoice->period_start?->format('d M Y') }} – {{ $record->invoice->period_end?->format('d M Y') }}</p>
                <div class="mt-3 space-y-2">
                    @forelse ($record->invoice->payments as $payment)
                        <div class="flex flex-wrap items-center justify-between gap-2 rounded-md bg-gray-50 p-2 text-sm dark:bg-gray-800">
                            <span>{{ strtoupper($payment->provider) }} · {{ $payment->payment_method ?? 'Metode belum tersedia' }}</span>
                            <span class="font-medium">{{ str($payment->status)->title() }} · {{ $payment->amount }}</span>
                        </div>
                    @empty
                        <p class="text-xs text-gray-500 dark:text-gray-400">Belum ada percobaan pembayaran.</p>
                    @endforelse
                </div>
            </div>
        @else
            <p class="text-sm text-gray-500 dark:text-gray-400">Invoice belum dibuat.</p>
        @endif
    </div>
</div>
