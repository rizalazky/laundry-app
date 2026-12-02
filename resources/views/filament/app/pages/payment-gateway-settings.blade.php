<x-filament-panels::page>
    <div class="space-y-6">
        <div class="rounded-xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
            <h2 class="text-base font-semibold">Akun Midtrans milik tenant</h2>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                Satu akun Midtrans digunakan bersama oleh seluruh outlet tenant ini. Settlement masuk langsung ke merchant Midtrans milik tenant.
                Sandbox dan Production menyimpan credential secara terpisah.
            </p>
        </div>

        <form wire:submit="save" class="space-y-6">
            <div class="rounded-xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
                <div class="grid gap-5 md:grid-cols-2">
                    <div>
                        <label for="environment" class="mb-2 block text-sm font-medium">Environment</label>
                        <select id="environment" wire:model.live="environment" class="w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                            <option value="sandbox">Sandbox (pengujian)</option>
                            <option value="production">Production (transaksi nyata)</option>
                        </select>
                    </div>
                    <div class="flex items-end">
                        <label class="flex items-center gap-3 text-sm font-medium">
                            <input type="checkbox" wire:model="isActive" class="rounded border-gray-300">
                            Aktifkan environment ini untuk pembayaran
                        </label>
                    </div>
                </div>

                <div class="mt-6 grid gap-5 md:grid-cols-2">
                    <div>
                        <label for="serverKey" class="mb-2 block text-sm font-medium">Server Key</label>
                        <input id="serverKey" type="password" autocomplete="new-password" wire:model="serverKey"
                            placeholder="{{ ($credentialState['server_key'] ?? false) ? 'Tersimpan — isi hanya untuk mengganti' : 'Masukkan Server Key' }}"
                            class="w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                        <p class="mt-1 text-xs text-gray-500">Dipakai server untuk membuat sesi Snap dan memeriksa status transaksi.</p>
                    </div>
                    <div>
                        <label for="clientKey" class="mb-2 block text-sm font-medium">Client Key</label>
                        <input id="clientKey" type="password" autocomplete="new-password" wire:model="clientKey"
                            placeholder="{{ ($credentialState['client_key'] ?? false) ? 'Tersimpan — isi hanya untuk mengganti' : 'Masukkan Client Key' }}"
                            class="w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                        <p class="mt-1 text-xs text-gray-500">Dipakai frontend saat memuat Snap.js.</p>
                    </div>
                    <div class="md:col-span-2">
                        <label for="signatureSecretKey" class="mb-2 block text-sm font-medium">Signature Secret Key</label>
                        <input id="signatureSecretKey" type="password" autocomplete="new-password" wire:model="signatureSecretKey"
                            placeholder="{{ ($credentialState['signature_secret_key'] ?? false) ? 'Tersimpan — isi hanya untuk mengganti' : 'Masukkan Signature Secret Key' }}"
                            class="w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                        <p class="mt-1 text-xs text-gray-500">Digunakan untuk memverifikasi signature webhook Midtrans.</p>
                    </div>
                </div>

                <div class="mt-6 flex flex-wrap items-center gap-3">
                    <x-filament::button type="submit">Simpan konfigurasi</x-filament::button>
                    <x-filament::button type="button" color="gray" outlined wire:click="testConnection">Tes koneksi</x-filament::button>
                    @if ($lastTestStatus === 'connected')
                        <x-filament::badge color="success">Koneksi terverifikasi</x-filament::badge>
                    @elseif ($lastTestStatus === 'failed')
                        <x-filament::badge color="danger">Tes koneksi gagal</x-filament::badge>
                    @endif
                </div>
            </div>
        </form>

        <div class="rounded-xl border border-warning-300 bg-warning-50 p-4 text-sm text-warning-800 dark:border-warning-800 dark:bg-warning-950/30 dark:text-warning-200">
            Credential disimpan terenkripsi menggunakan APP_KEY. Nilai lengkap tidak ditampilkan kembali dan tidak boleh dimasukkan ke log atau tiket dukungan.
            Pastikan Signature Secret Key berasal dari menu Access Keys Midtrans terbaru, bukan Server Key.
        </div>
    </div>
</x-filament-panels::page>
