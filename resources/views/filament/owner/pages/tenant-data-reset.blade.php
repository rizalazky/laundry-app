<x-filament-panels::page>
    <div class="space-y-6">
        @if ($this->isReadOnly())
            <x-filament::section>
                <div class="flex items-center gap-3">
                    <x-filament::badge color="warning">Read-only</x-filament::badge>
                    <p class="text-sm text-gray-600 dark:text-gray-300">Reset transaksi dinonaktifkan sampai langganan diperpanjang.</p>
                </div>
            </x-filament::section>
        @endif

        <x-filament::section heading="Peringatan: tindakan ini tidak dapat dibatalkan">
            <p class="text-sm text-gray-600 dark:text-gray-300">
                Reset hanya tersedia untuk Owner. Pastikan tidak ada order aktif atau belum lunas, pembayaran gateway yang sedang diproses,
                pengajuan refund/penyesuaian, atau permintaan kas yang masih menunggu persetujuan.
            </p>
            <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">
                Reset seluruh keuangan juga mensyaratkan tidak ada deposit pelanggan atau pinjaman karyawan yang masih terutang.
                Selesaikan kewajiban tersebut terlebih dahulu agar saldo pelanggan dan karyawan tidak hilang.
            </p>
            <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">
                Data master seperti tenant, cabang, pengguna, pelanggan, layanan, COA, rekening bank, investor, dan konfigurasi tidak dihapus.
                Setiap eksekusi dicatat dalam audit log tenant.
            </p>
        </x-filament::section>

        <form wire:submit="resetData" class="space-y-6">
            <fieldset @disabled($this->isReadOnly()) class="m-0 min-w-0 space-y-6 border-0 p-0">
                {{ $this->form }}

                <div class="flex justify-end">
                    <x-filament::button
                        type="submit"
                        color="danger"
                        icon="heroicon-o-trash"
                        wire:loading.attr="disabled"
                    >
                        Jalankan reset
                    </x-filament::button>
                </div>
            </fieldset>
        </form>
    </div>
</x-filament-panels::page>
