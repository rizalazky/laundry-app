<x-filament-panels::page>
    <div class="space-y-4">
        <div class="grid gap-3 sm:grid-cols-2">
            <div>
                <label for="paymentSearch" class="mb-1 block text-sm font-medium">Cari transaksi atau tenant</label>
                <x-filament::input.wrapper>
                    <x-filament::input
                        id="paymentSearch"
                        type="search"
                        wire:model.live.debounce.300ms="search"
                        placeholder="Referensi provider, invoice, atau tenant..."
                    />
                </x-filament::input.wrapper>
            </div>
            <div>
                <label for="paymentStatus" class="mb-1 block text-sm font-medium">Status pembayaran</label>
                <x-filament::input.wrapper>
                    <select id="paymentStatus" wire:model.live="status" class="w-full border-0 bg-transparent text-sm focus:ring-0">
                        <option value="all">Semua status</option>
                        <option value="pending">Menunggu</option>
                        <option value="succeeded">Berhasil</option>
                        <option value="failed">Gagal</option>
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
                        <th class="px-4 py-3 text-left font-semibold">Waktu</th>
                        <th class="px-4 py-3 text-left font-semibold">Tenant</th>
                        <th class="px-4 py-3 text-left font-semibold">Invoice</th>
                        <th class="px-4 py-3 text-left font-semibold">Provider / Metode</th>
                        <th class="px-4 py-3 text-left font-semibold">Referensi Provider</th>
                        <th class="px-4 py-3 text-right font-semibold">Nominal</th>
                        <th class="px-4 py-3 text-left font-semibold">Status</th>
                        <th class="px-4 py-3 text-left font-semibold">Waktu Bayar</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @forelse ($payments as $payment)
                        <tr wire:key="subscription-payment-{{ $payment->id }}">
                            <td class="whitespace-nowrap px-4 py-3 text-gray-600 dark:text-gray-300">{{ $payment->created_at?->format('d M Y H:i') ?? '—' }}</td>
                            <td class="px-4 py-3">
                                <div class="font-medium">{{ $payment->tenant?->name ?? 'Tenant #'.$payment->tenant_id }}</div>
                                <div class="text-xs text-gray-500">{{ $payment->tenant?->owner_email ?? '—' }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                {{ $payment->invoice?->invoice_number ?? '—' }}
                                <div class="text-xs text-gray-500">{{ $payment->invoice?->status ?? 'Invoice unavailable' }}</div>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <div class="font-medium">{{ strtoupper($payment->provider) }}</div>
                                <div class="text-xs text-gray-500">{{ $payment->payment_method ?: 'Metode belum tersedia' }}</div>
                            </td>
                            <td class="px-4 py-3 font-mono text-xs">{{ $payment->provider_reference ?: '—' }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-right font-medium">
                                {{ $payment->invoice?->currency ?? 'IDR' }} {{ number_format((float) $payment->amount, 0, ',', '.') }}
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <x-filament::badge :color="match ($payment->status) {
                                    'succeeded' => 'success',
                                    'pending' => 'warning',
                                    'failed', 'expired', 'cancelled' => 'danger',
                                    default => 'gray',
                                }">
                                    {{ str($payment->status)->replace('_', ' ')->title() }}
                                </x-filament::badge>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-gray-600 dark:text-gray-300">{{ $payment->paid_at?->format('d M Y H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-4 py-10 text-center text-gray-500">Tidak ada transaksi pembayaran yang cocok.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div>{{ $payments->links() }}</div>
    </div>
</x-filament-panels::page>
