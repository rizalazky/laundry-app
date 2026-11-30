<x-filament-panels::page>
    <div class="space-y-4">
        <div class="grid gap-3 sm:grid-cols-2">
            <div>
                <label for="invoiceSearch" class="mb-1 block text-sm font-medium">Cari invoice atau tenant</label>
                <x-filament::input.wrapper>
                    <x-filament::input
                        id="invoiceSearch"
                        type="search"
                        wire:model.live.debounce.300ms="search"
                        placeholder="Nomor invoice, tenant, atau paket..."
                    />
                </x-filament::input.wrapper>
            </div>
            <div>
                <label for="invoiceStatus" class="mb-1 block text-sm font-medium">Status invoice</label>
                <x-filament::input.wrapper>
                    <select id="invoiceStatus" wire:model.live="status" class="w-full border-0 bg-transparent text-sm focus:ring-0">
                        <option value="all">Semua status</option>
                        <option value="issued">Menunggu pembayaran</option>
                        <option value="paid">Lunas</option>
                        <option value="expired">Kedaluwarsa</option>
                        <option value="cancelled">Dibatalkan</option>
                    </select>
                </x-filament::input.wrapper>
            </div>
        </div>

        <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <table class="w-full divide-y divide-gray-200 text-sm dark:divide-gray-800">
                <thead class="bg-gray-50 dark:bg-gray-800">
                    <tr>
                        <th class="px-4 py-3 text-left font-semibold">Invoice</th>
                        <th class="px-4 py-3 text-left font-semibold">Tenant</th>
                        <th class="px-4 py-3 text-left font-semibold">Jenis / Paket</th>
                        <th class="px-4 py-3 text-right font-semibold">Total</th>
                        <th class="px-4 py-3 text-left font-semibold">Status</th>
                        <th class="px-4 py-3 text-left font-semibold">Jatuh Tempo</th>
                        <th class="px-4 py-3 text-left font-semibold">Pembayaran</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @forelse ($invoices as $invoice)
                        @php($latestPayment = $invoice->payments->sortByDesc('created_at')->first())
                        <tr wire:key="subscription-invoice-{{ $invoice->id }}">
                            <td class="whitespace-nowrap px-4 py-3">
                                <div class="font-medium">{{ $invoice->invoice_number }}</div>
                                <div class="text-xs text-gray-500">{{ $invoice->created_at?->format('d M Y H:i') ?? '—' }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="font-medium">{{ $invoice->tenant?->name ?? 'Tenant #'.$invoice->tenant_id }}</div>
                                <div class="text-xs text-gray-500">{{ $invoice->tenant?->owner_email ?? '—' }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="font-medium">{{ str($invoice->type)->replace('_', ' ')->title() }}</div>
                                <div class="text-xs text-gray-500">{{ $invoice->plan_name_snapshot }} · {{ str($invoice->billing_interval)->title() }}</div>
                                <div class="text-xs text-gray-500">{{ $invoice->period_start?->format('d M Y') }} – {{ $invoice->period_end?->format('d M Y') }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-right font-medium">
                                {{ $invoice->currency }} {{ number_format((float) $invoice->total_amount, 0, ',', '.') }}
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <x-filament::badge :color="match ($invoice->status) {
                                    'paid' => 'success',
                                    'issued' => 'warning',
                                    'expired', 'cancelled' => 'danger',
                                    default => 'gray',
                                }">
                                    {{ str($invoice->status)->replace('_', ' ')->title() }}
                                </x-filament::badge>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-gray-600 dark:text-gray-300">
                                {{ $invoice->due_at?->format('d M Y H:i') ?? '—' }}
                                @if ($invoice->paid_at)
                                    <div class="text-xs text-gray-500">Lunas {{ $invoice->paid_at->format('d M Y H:i') }}</div>
                                @endif
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-gray-600 dark:text-gray-300">
                                {{ $invoice->payments->count() }} percobaan
                                <div class="text-xs text-gray-500">Terakhir: {{ $latestPayment?->status ?? 'Belum ada' }}</div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-4 py-10 text-center text-gray-500">Tidak ada invoice yang cocok.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div>{{ $invoices->links() }}</div>
    </div>
</x-filament-panels::page>
