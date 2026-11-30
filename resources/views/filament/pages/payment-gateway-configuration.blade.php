<x-filament-panels::page>
    <div class="space-y-6">
        <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h2 class="text-base font-semibold">Status Payment Gateway</h2>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                        Informasi konfigurasi runtime untuk pembayaran subscription platform.
                    </p>
                </div>
                <x-filament::badge :color="$isReady ? 'success' : 'danger'">
                    {{ $isReady ? 'Siap digunakan' : 'Belum siap' }}
                </x-filament::badge>
            </div>

            <dl class="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Provider aktif</dt>
                    <dd class="mt-1 font-semibold">{{ strtoupper($driver) }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Environment endpoint</dt>
                    <dd class="mt-1 font-semibold">{{ $environment }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Driver didukung</dt>
                    <dd class="mt-1">
                        <x-filament::badge :color="$isSupportedDriver ? 'success' : 'danger'">
                            {{ $isSupportedDriver ? 'Ya' : 'Tidak' }}
                        </x-filament::badge>
                    </dd>
                </div>
            </dl>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <h2 class="text-base font-semibold">Credential readiness</h2>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                Hanya status keberadaan credential yang ditampilkan. Nilai secret tidak pernah ditampilkan.
            </p>

            <div class="mt-4 divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ([
                    'Server key' => $serverKeyConfigured,
                    'Signature secret key (webhook)' => $signatureKeyConfigured,
                    'Client key' => $clientKeyConfigured,
                ] as $label => $configured)
                    <div class="flex items-center justify-between gap-3 py-3">
                        <span class="text-sm">{{ $label }}</span>
                        <x-filament::badge :color="$configured ? 'success' : 'warning'">
                            {{ $configured ? 'Terkonfigurasi' : 'Belum diatur' }}
                        </x-filament::badge>
                    </div>
                @endforeach
            </div>
        </div>

        <div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <h2 class="text-base font-semibold">Endpoint & masa berlaku</h2>
            <dl class="mt-4 grid gap-4 sm:grid-cols-2">
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Snap endpoint</dt>
                    <dd class="mt-1 break-all text-sm font-medium">{{ $snapHost ?? 'Tidak tersedia' }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Core API endpoint</dt>
                    <dd class="mt-1 break-all text-sm font-medium">{{ $apiHost ?? 'Tidak tersedia' }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Masa berlaku invoice</dt>
                    <dd class="mt-1 text-sm font-medium">{{ $invoiceValidityHours }} jam</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Expiry payment gateway</dt>
                    <dd class="mt-1 text-sm font-medium">{{ $paymentExpiryHours }} jam</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Connection timeout</dt>
                    <dd class="mt-1 text-sm font-medium">{{ $connectTimeout }} detik</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Request timeout</dt>
                    <dd class="mt-1 text-sm font-medium">{{ $requestTimeout }} detik</dd>
                </div>
            </dl>
        </div>

        <div class="rounded-xl border border-warning-300 bg-warning-50 p-4 text-sm text-warning-800 dark:border-warning-800 dark:bg-warning-950/30 dark:text-warning-200">
            <div class="font-semibold">Pengelolaan credential</div>
            <p class="mt-1">
                Credential gateway dikelola melalui environment server, bukan dari database atau panel admin.
                Perubahan memerlukan pembaruan environment dan refresh konfigurasi aplikasi. Jangan menempelkan secret key ke tiket, chat, atau catatan.
            </p>
            <p class="mt-2 font-mono text-xs">
                PAYMENT_GATEWAY_DRIVER · MIDTRANS_SERVER_KEY · MIDTRANS_SIGNATURE_SECRET_KEY · MIDTRANS_CLIENT_KEY
            </p>
        </div>
    </div>
</x-filament-panels::page>
