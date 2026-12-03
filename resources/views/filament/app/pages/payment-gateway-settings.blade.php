<x-filament-panels::page>
    <div class="space-y-6">
        <div class="rounded-xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
            <h2 class="text-base font-semibold">Akun Midtrans milik tenant</h2>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                Satu akun Midtrans digunakan bersama oleh seluruh outlet tenant ini. Pembayaran QRIS diproses melalui Core API dan settlement masuk langsung ke merchant Midtrans milik tenant.
                Sandbox dan Production menyimpan credential secara terpisah. Core API untuk transaksi Production harus diaktifkan terlebih dahulu oleh tim Midtrans.
            </p>
        </div>

        <form wire:submit="save" class="space-y-6">
            {{ $this->form }}

            <div class="flex flex-wrap items-center gap-3">
                <x-filament::button
                    type="button"
                    color="gray"
                    outlined
                    wire:click="testConnection"
                    wire:loading.attr="disabled"
                    wire:target="testConnection"
                >
                    Tes koneksi
                </x-filament::button>

                <x-filament::button
                    type="submit"
                    :disabled="! $this->hasCurrentConnectionTest()"
                    wire:loading.attr="disabled"
                    wire:target="save"
                >
                    Simpan konfigurasi
                </x-filament::button>

                @if ($lastTestStatus === 'connected')
                    <x-filament::badge color="success">Koneksi terverifikasi</x-filament::badge>
                @elseif ($lastTestStatus === 'failed')
                    <x-filament::badge color="danger">Tes koneksi gagal</x-filament::badge>
                @else
                    <x-filament::badge color="gray">Belum dites</x-filament::badge>
                @endif
            </div>
        </form>

        <div class="rounded-xl border border-warning-300 bg-warning-50 p-4 text-sm text-warning-800 dark:border-warning-800 dark:bg-warning-950/30 dark:text-warning-200">
            Credential disimpan terenkripsi menggunakan APP_KEY. Nilai lengkap tidak ditampilkan kembali dan tidak boleh dimasukkan ke log atau tiket dukungan.
            Server Key dan Signature Secret Key wajib untuk QRIS Core API. Client Key opsional dan tidak digunakan pada alur QRIS ini.
        </div>
    </div>
</x-filament-panels::page>
