<x-filament-panels::page>
    <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-gray-500 dark:text-gray-400">
                Transaksi baru · {{ $this->currentBranchName() }}
                @if ($this->currentWorkshopName())
                    · Workshop default: {{ $this->currentWorkshopName() }}
                @endif
            </p>
        </div>

        @if ($order = $this->lastCreatedOrder())
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-success-200 bg-success-50 p-4 dark:border-success-500/30 dark:bg-success-400/10">
                <div>
                    <p class="font-semibold text-success-800 dark:text-success-300">Order {{ $order->invoice_no }} berhasil dibuat</p>
                    <p class="text-sm text-success-700 dark:text-success-400">
                        Total Rp {{ number_format((float) $order->total, 0, ',', '.') }} · {{ $order->payment_status->label() }}
                    </p>
                </div>
                <a href="{{ $this->receiptUrl($order) }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center gap-2 rounded-lg bg-success-600 px-4 py-2 text-sm font-semibold text-white hover:bg-success-700">
                    <x-filament::icon icon="heroicon-o-printer" class="h-4 w-4" />
                    Cetak Nota
                </a>
            </div>
        @endif

        @if ($this->selectedCustomer())
            <div class="grid grid-cols-1 gap-5 xl:h-[calc(100dvh-15rem)] xl:min-h-136 xl:grid-cols-[minmax(0,1fr)_24rem]">
                <section class="flex min-h-0 min-w-0 flex-col gap-4">
                    <div class="shrink-0 rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
                        {{ $this->form }}
                    </div>

                    <div class="flex shrink-0 items-center justify-between gap-3">
                        <h3 class="text-base font-semibold text-gray-950 dark:text-white">Pilih layanan</h3>
                        <span class="text-xs text-gray-500 dark:text-gray-400">Ketuk kartu untuk menambahkan</span>
                    </div>

                    <div class="min-h-0 flex-1 overflow-y-auto pr-1">
                    <div class="grid grid-cols-2 gap-3 md:grid-cols-3 2xl:grid-cols-4">
                        @forelse ($this->serviceCatalog() as $service)
                            <x-filament::button
                                type="button"
                                wire:key="pos-service-{{ $service->id }}"
                                wire:click="addToCart({{ $service->id }})"
                                class="flex min-h-32 flex-col justify-between rounded-xl border border-gray-200 bg-white p-4 text-left shadow-sm transition hover:border-primary-400 hover:bg-primary-50 active:scale-[.98] dark:border-gray-700 dark:bg-gray-900 dark:hover:bg-primary-400/10"
                            >
                                <span class="text-sm font-semibold leading-snug text-gray-950 dark:text-white">{{ $service->name }}</span>
                                <span>
                                    <span class="block text-lg font-bold tabular-nums text-primary-700 dark:text-primary-400">Rp {{ number_format((float) $service->priceForBranch(\Filament\Facades\Filament::getTenant()), 0, ',', '.') }}</span>
                                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ $service->unit->label() }}</span>
                                </span>
                            </x-filament::button>
                        @empty
                            <div class="col-span-full rounded-xl border border-dashed border-gray-300 p-8 text-center text-sm text-gray-500 dark:border-gray-700 dark:text-gray-400">
                                Belum ada layanan aktif untuk tenant ini.
                            </div>
                        @endforelse
                    </div>
                    </div>
                </section>

                <aside class="hidden h-full min-h-0 min-w-0 overflow-hidden rounded-xl border border-gray-200 bg-white p-4 shadow-sm xl:flex dark:border-gray-700 dark:bg-gray-900">
                    @include('filament.app.pages.partials.pos-cart', ['livewire' => $this])
                </aside>
            </div>

        @else
            <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
                {{ $this->form }}
            </div>
            <div class="rounded-xl border border-dashed border-gray-300 bg-white px-6 py-12 text-center dark:border-gray-700 dark:bg-gray-900">
                <x-filament::icon icon="heroicon-o-user-circle" class="mx-auto h-10 w-10 text-gray-400" />
                <h2 class="mt-3 text-base font-semibold text-gray-950 dark:text-white">Pilih pelanggan terlebih dahulu</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Katalog layanan dan keranjang akan muncul setelah pelanggan dipilih.</p>
            </div>
        @endif

        @if ($paymentModalOpen)
            <div class="fixed inset-0 z-100 flex items-center justify-center overflow-y-auto bg-gray-950/60 p-4" wire:key="pos-payment-modal">
                <div class="w-full max-w-xl rounded-2xl bg-white p-5 shadow-2xl dark:bg-gray-900" @click.stop>
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h3 class="text-lg font-bold text-gray-950 dark:text-white">Pembayaran</h3>
                            <p class="text-sm text-gray-500 dark:text-gray-400">Bisa menggunakan lebih dari satu metode pembayaran.</p>
                        </div>
                        <x-filament::button type="button" wire:click="closePaymentModal" class="rounded-lg p-2 text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-800" aria-label="Tutup">
                            <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                        </x-filament::button>
                    </div>

                    <div class="my-4 rounded-xl bg-gray-50 p-4 dark:bg-gray-800">
                        <p class="text-sm text-gray-500 dark:text-gray-400">Total tagihan</p>
                        <p class="text-3xl font-bold tabular-nums text-gray-950 dark:text-white">Rp {{ number_format((float) $this->grandTotal(), 0, ',', '.') }}</p>
                    </div>

                    <div class="mb-4 space-y-3">
                        <p class="text-sm font-semibold text-gray-800 dark:text-gray-100">Skema pembayaran</p>
                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                            <button type="button" wire:click="setPaymentMode('pay_later')"
                                @class([
                                    'rounded-xl border p-3 text-left transition',
                                    'border-primary-500 bg-primary-50 ring-1 ring-primary-500 dark:bg-primary-400/10' => $paymentMode === 'pay_later',
                                    'border-gray-200 hover:border-primary-300 dark:border-gray-700' => $paymentMode !== 'pay_later',
                                ])>
                                <span class="block text-sm font-semibold">Pay Later</span>
                                <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">Bayar nanti, tanpa pembayaran sekarang</span>
                            </button>
                            @if ($this->canUsePartialPayment() && (float) $this->grandTotal() > 0)
                                <button type="button" wire:click="setPaymentMode('partial')"
                                    @class([
                                        'rounded-xl border p-3 text-left transition',
                                        'border-primary-500 bg-primary-50 ring-1 ring-primary-500 dark:bg-primary-400/10' => $paymentMode === 'partial',
                                        'border-gray-200 hover:border-primary-300 dark:border-gray-700' => $paymentMode !== 'partial',
                                    ])>
                                    <span class="block text-sm font-semibold">Partial / DP</span>
                                    <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">Catat nominal yang dibayar sekarang</span>
                                </button>
                            @endif
                            @if (count($this->paymentMethods()) > 0 || (float) $this->grandTotal() === 0.0)
                                <button type="button" wire:click="setPaymentMode('full')"
                                    @class([
                                        'rounded-xl border p-3 text-left transition',
                                        'border-primary-500 bg-primary-50 ring-1 ring-primary-500 dark:bg-primary-400/10' => $paymentMode === 'full',
                                        'border-gray-200 hover:border-primary-300 dark:border-gray-700' => $paymentMode !== 'full',
                                    ])>
                                    <span class="block text-sm font-semibold">Full Settlement</span>
                                    <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">Lunasi seluruh tagihan sekarang</span>
                                </button>
                            @endif
                        </div>
                        @if ($paymentMode === 'pay_later' && (float) $this->grandTotal() > 0)
                            <p class="rounded-lg bg-gray-50 p-3 text-sm text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                                Order akan dibuat dengan status Belum Bayar. Tidak ada transaksi pembayaran yang dicatat sekarang.
                            </p>
                        @elseif ($paymentMode === 'partial')
                            <p class="rounded-lg bg-warning-50 p-3 text-sm text-warning-700 dark:bg-warning-400/10 dark:text-warning-400">
                                Masukkan nominal DP yang benar-benar diterima. Sisa tagihan dapat dilunasi nanti dengan metode pembayaran berbeda.
                            </p>
                        @endif
                    </div>

                    <div class="space-y-3">
                        @if ($paymentMode !== 'pay_later' && (float) $this->grandTotal() > 0)
                        @foreach ($paymentLines as $index => $line)
                            <div wire:key="pos-payment-line-{{ $index }}" class="grid gap-2 rounded-xl border border-gray-200 p-3 sm:grid-cols-[1fr_1fr_auto] dark:border-gray-700">
                                <div>
                                    <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Metode pembayaran</label>
                                    <x-filament::input.select wire:model="paymentLines.{{ $index }}.method" class="text-sm">
                                        @foreach ($this->paymentMethods() as $method => $label)
                                            <option value="{{ $method }}">{{ $label }}</option>
                                        @endforeach
                                    </x-filament::input.select>
                                </div>
                                <div>
                                    <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Nominal</label>
                                    <x-filament::input type="number" min="0.01" step="0.01" wire:model.live.debounce.300ms="paymentLines.{{ $index }}.amount" class="text-right text-sm tabular-nums" />
                                </div>
                                <x-filament::button type="button" wire:click="removePaymentLine({{ $index }})" class="mt-5 rounded-lg p-2 text-gray-400 hover:bg-danger-50 hover:text-danger-600 dark:hover:bg-danger-400/10" aria-label="Hapus metode pembayaran">
                                    <x-filament::icon icon="heroicon-o-trash" class="h-5 w-5" />
                                </x-filament::button>
                                <div class="sm:col-span-3">
                                    <x-filament::input type="text" maxlength="255" placeholder="No. referensi (opsional)" wire:model="paymentLines.{{ $index }}.reference" class="text-sm" />
                                </div>
                            </div>
                        @endforeach
                        @endif
                        @if ($paymentMode !== 'pay_later' && (float) $this->grandTotal() > 0 && count($this->paymentMethods()) > 0)
                            <x-filament::button type="button" wire:click="addPaymentLine" class="min-h-11 w-full rounded-lg border border-dashed border-primary-400 text-sm font-semibold text-primary-700 hover:bg-primary-50 dark:text-primary-300 dark:hover:bg-primary-400/10">
                                + Tambah metode pembayaran
                            </x-filament::button>
                        @elseif ($paymentMode !== 'pay_later' && (float) $this->grandTotal() > 0)
                            <p class="rounded-lg bg-warning-50 p-3 text-sm text-warning-700 dark:bg-warning-400/10 dark:text-warning-400">
                                Belum ada metode pembayaran manual yang aktif untuk outlet ini.
                            </p>
                        @elseif ($paymentMode === 'pay_later' && (float) $this->grandTotal() > 0)
                            <p class="rounded-lg bg-gray-50 p-3 text-sm text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                                Tidak ada pembayaran yang dicatat pada tahap ini.
                            </p>
                        @else
                            <p class="rounded-lg bg-success-50 p-3 text-sm text-success-700 dark:bg-success-400/10 dark:text-success-400">
                                Total tagihan Rp 0. Order akan langsung tercatat lunas tanpa pembayaran.
                            </p>
                        @endif
                    </div>

                    <div class="mt-4 space-y-2 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                        <div class="flex justify-between text-sm text-gray-600 dark:text-gray-300">
                            <span>Total dibayar</span>
                            <span class="font-semibold tabular-nums">Rp {{ number_format((float) $this->paymentTotal(), 0, ',', '.') }}</span>
                        </div>
                        <div class="flex justify-between text-sm text-gray-600 dark:text-gray-300">
                            <span>Sisa tagihan</span>
                            <span class="font-semibold tabular-nums">Rp {{ number_format(max(0, (float) $this->paymentRemaining()), 0, ',', '.') }}</span>
                        </div>
                        @error('paymentLines') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                        @error('paymentLines.*.amount') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    </div>

                    <div class="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <x-filament::button color="gray" outlined wire:click="closePaymentModal">Kembali</x-filament::button>
                        <x-filament::button color="success" icon="heroicon-o-check" wire:click="createOrder" wire:loading.attr="disabled" wire:target="createOrder">
                            @if ($paymentMode === 'pay_later')
                                Simpan Order · Bayar Nanti
                            @elseif ($paymentMode === 'partial')
                                Simpan Order dengan DP
                            @else
                                Konfirmasi Pembayaran & Simpan
                            @endif
                        </x-filament::button>
                    </div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
