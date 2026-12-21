<x-filament::section>
    <div class="flex flex-col items-center gap-4 text-center">
        <div>
            <p class="text-sm font-medium text-gray-500 dark:text-gray-400">Nomor Nota</p>
            <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $attempt->order?->invoice_no }}</p>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-3 dark:border-gray-700">
            <img
                src="{{ route('payments.midtrans.qris', ['attempt' => $attempt->getKey()]) }}"
                alt="Kode QRIS pembayaran Midtrans"
                class="mx-auto h-64 w-64 object-contain"
            />
        </div>

        <div>
            <p class="text-sm text-gray-500 dark:text-gray-400">Nominal Pembayaran</p>
            <p class="text-2xl font-bold tracking-tight text-gray-950 dark:text-white">
                Rp {{ \App\Support\MoneyFormatter::format($attempt->amount) }}
            </p>
        </div>

        @if ($attempt->expires_at)
            <x-filament::badge color="warning">
                Berlaku sampai {{ $attempt->expires_at->timezone(config('app.timezone'))->format('d M Y H:i') }}
            </x-filament::badge>
        @endif

        <p class="max-w-sm text-sm text-gray-600 dark:text-gray-300">
            Buka aplikasi mobile banking atau e-wallet yang mendukung QRIS, lalu pindai kode di atas.
            Jangan tutup halaman ini sampai status pembayaran terkonfirmasi.
        </p>
    </div>
</x-filament::section>
