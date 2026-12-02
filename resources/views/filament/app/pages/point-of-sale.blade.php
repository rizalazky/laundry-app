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

        @if ($checkoutStep !== 'result')
            <nav aria-label="Tahapan checkout" class="grid grid-cols-2 gap-2 sm:grid-cols-5">
                @foreach (['customer' => 'Customer', 'cart' => 'Cart', 'summary' => 'Ringkasan', 'payment' => 'Pembayaran', 'confirmation' => 'Konfirmasi'] as $key => $label)
                    <div class="rounded-lg border px-3 py-2 text-center text-xs font-semibold sm:text-sm {{ $checkoutStep === $key ? 'border-primary-500 bg-primary-50 text-primary-700 dark:bg-primary-400/10 dark:text-primary-300' : 'border-gray-200 text-gray-500 dark:border-gray-700 dark:text-gray-400' }}">
                        {{ $loop->iteration }}. {{ $label }}
                    </div>
                @endforeach
            </nav>
        @endif

        @if ($checkoutStep === 'customer')
            <section class="mx-auto w-full max-w-2xl space-y-4 rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-900">
                <div>
                    <h2 class="text-lg font-semibold text-gray-950 dark:text-white">Pilih pelanggan terlebih dahulu</h2>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Cari pelanggan berdasarkan nama atau nomor HP, atau buat pelanggan baru.</p>
                </div>
                {{ $this->form }}
                @error('customerId') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
            </section>

        @elseif ($checkoutStep === 'cart')
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                <div>
                    <p class="text-xs text-gray-500 dark:text-gray-400">Pelanggan</p>
                    <p class="font-semibold text-gray-950 dark:text-white">{{ $this->selectedCustomer()?->name }}</p>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ $this->selectedCustomer()?->phone ?: 'Nomor HP belum diisi' }}</p>
                    @if ($membership = $this->membershipDiscountDetails())
                        <p class="mt-1 text-xs font-semibold text-primary-700 dark:text-primary-300">{{ $membership['tier_name'] }} Member</p>
                    @endif
                </div>
                <x-filament::button type="button" color="gray" outlined wire:click="backToCustomer">Ganti pelanggan</x-filament::button>
            </div>
            <div class="grid grid-cols-1 gap-5 xl:h-[calc(100dvh-19rem)] xl:min-h-136 xl:grid-cols-[minmax(0,1fr)_24rem]">
                <section class="flex min-h-0 min-w-0 flex-col gap-4">
                    <div class="flex shrink-0 items-center justify-between gap-3">
                        <h3 class="text-base font-semibold text-gray-950 dark:text-white">Pilih layanan</h3>
                        <span class="text-xs text-gray-500 dark:text-gray-400">Ketuk kartu untuk menambahkan</span>
                    </div>
                    <div class="min-h-0 flex-1 overflow-y-auto pr-1">
                        <div class="grid grid-cols-2 gap-3 md:grid-cols-3 2xl:grid-cols-4">
                            @forelse ($this->serviceCatalog() as $service)
                                <x-filament::button type="button" wire:key="pos-service-{{ $service->id }}" wire:click="addToCart({{ $service->id }})" class="flex min-h-32 flex-col justify-between rounded-xl border border-gray-200 bg-white p-4 text-left shadow-sm transition hover:border-primary-400 hover:bg-primary-50 active:scale-[.98] dark:border-gray-700 dark:bg-gray-900 dark:hover:bg-primary-400/10">
                                    <span class="font-semibold text-gray-950 dark:text-white">{{ $service->name }}</span>
                                    <span class="mt-3 flex w-full items-end justify-between gap-2">
                                        <span class="text-lg font-bold tabular-nums text-primary-700 dark:text-primary-400">Rp {{ number_format((float) $service->priceForBranch(\Filament\Facades\Filament::getTenant()), 0, ',', '.') }}</span>
                                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ $service->unit->label() }}</span>
                                    </span>
                                </x-filament::button>
                            @empty
                                <div class="col-span-full rounded-xl border border-dashed border-gray-300 p-8 text-center text-sm text-gray-500 dark:border-gray-700 dark:text-gray-400">Belum ada layanan aktif untuk tenant ini.</div>
                            @endforelse
                        </div>
                    </div>
                </section>
                <aside class="min-h-0 rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
                    @include('filament.app.pages.partials.pos-cart', ['livewire' => $this])
                </aside>
            </div>

        @elseif ($checkoutStep === 'summary')
            <section class="mx-auto w-full max-w-3xl space-y-5">
                <div class="rounded-xl border border-gray-200 bg-white p-5 dark:border-gray-700 dark:bg-gray-900">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h2 class="text-lg font-semibold text-gray-950 dark:text-white">Ringkasan order</h2>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $this->selectedCustomer()?->name }} · {{ $this->selectedCustomer()?->phone ?: 'Nomor HP belum diisi' }}</p>
                        </div>
                        <x-filament::button type="button" color="gray" outlined wire:click="backToCart">Ubah keranjang</x-filament::button>
                    </div>
                    <div class="mt-4 divide-y divide-gray-100 dark:divide-gray-800">
                        @foreach ($this->cartLines() as $line)
                            <div wire:key="pos-summary-{{ $line['line_key'] }}" class="flex flex-wrap items-start justify-between gap-3 py-3">
                                <div>
                                    <p class="font-semibold text-gray-900 dark:text-white">{{ $line['name'] }}</p>
                                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ $line['quantity'] }} {{ $line['unit_label'] }} × Rp {{ number_format((float) $line['price'], 0, ',', '.') }}</p>
                                    @if (filled($line['notes']))
                                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Instruksi: {{ $line['notes'] }}</p>
                                    @endif
                                </div>
                                <p class="font-semibold tabular-nums text-gray-950 dark:text-white">Rp {{ number_format((float) $line['subtotal'], 0, ',', '.') }}</p>
                            </div>
                        @endforeach
                    </div>
                    <div class="mt-4 space-y-4 border-t border-gray-200 pt-4 dark:border-gray-700">
                        <div class="flex items-center justify-between text-sm">
                            <span class="text-gray-600 dark:text-gray-300">Subtotal</span>
                            <span class="font-medium tabular-nums">Rp {{ number_format((float) $this->subtotal(), 0, ',', '.') }}</span>
                        </div>
                        @if ($membership = $this->membershipDiscountDetails())
                            <div class="flex items-center justify-between gap-3 text-sm">
                                <span class="text-gray-600 dark:text-gray-300">Diskon Membership · {{ $membership['tier_name'] }} ({{ rtrim(rtrim(number_format((float) $membership['discount_percent'], 2, ',', '.'), '0'), ',') }}%)</span>
                                <span class="font-medium tabular-nums text-success-700 dark:text-success-400">− Rp {{ number_format((float) $this->membershipDiscountAmount(), 0, ',', '.') }}</span>
                            </div>
                        @endif
                        <div class="space-y-1">
                            <label for="pos-voucher" class="mb-1 block text-sm text-gray-600 dark:text-gray-300">Kode Voucher</label>
                            <x-filament::input id="pos-voucher" type="text" maxlength="100" placeholder="Masukkan kode voucher" wire:model.live.debounce.500ms="voucherCode" class="min-w-0 w-full uppercase" />
                            @if ($voucher = $this->voucherPreview())
                                <div class="flex items-center justify-between gap-3 text-sm text-success-700 dark:text-success-400">
                                    <span>Voucher diterapkan · {{ $voucher['promo_name'] }} ({{ $voucher['voucher_code'] }})</span>
                                    <span class="font-medium tabular-nums">− Rp {{ number_format((float) $this->promoDiscountAmount(), 0, ',', '.') }}</span>
                                </div>
                            @elseif ($error = $this->voucherPreviewError())
                                <p class="text-xs text-danger-600">{{ $error }}</p>
                            @endif
                        </div>
                        <div>
                            <label for="pos-discount" class="mb-1 block text-sm text-gray-600 dark:text-gray-300">Diskon manual (Rp)</label>
                            <x-filament::input id="pos-discount" type="number" min="0" step="1000" wire:model.live.debounce.300ms="discount" class="text-right tabular-nums" />
                            @error('discount') <p class="mt-1 text-xs text-danger-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="flex items-center justify-between text-sm">
                            <span class="text-gray-600 dark:text-gray-300">Total diskon</span>
                            <span class="font-semibold tabular-nums text-success-700 dark:text-success-400">− Rp {{ number_format((float) $this->totalDiscountAmount(), 0, ',', '.') }}</span>
                        </div>
                        <div class="flex items-center justify-between border-t border-dashed border-gray-200 pt-3 dark:border-gray-700">
                            <span class="font-semibold text-gray-900 dark:text-white">Total tagihan</span>
                            <span class="text-2xl font-bold tabular-nums text-primary-700 dark:text-primary-400">Rp {{ number_format((float) $this->grandTotal(), 0, ',', '.') }}</span>
                        </div>
                    </div>
                </div>
                <div class="flex flex-col-reverse justify-between gap-2 sm:flex-row">
                    <x-filament::button type="button" color="gray" outlined wire:click="backToCart">Kembali ke Cart</x-filament::button>
                    <x-filament::button type="button" wire:click="continueToPayment">Lanjut ke Pembayaran</x-filament::button>
                </div>
            </section>

        @elseif ($checkoutStep === 'payment')
            <section class="mx-auto w-full max-w-2xl space-y-4 rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-900">
                <div>
                    <h2 class="text-lg font-semibold text-gray-950 dark:text-white">Pilihan pembayaran</h2>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Pilih skema pembayaran dan metode yang tersedia di outlet ini.</p>
                </div>
                <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-800">
                    <p class="text-sm text-gray-500 dark:text-gray-400">Total tagihan</p>
                    <p class="text-3xl font-bold tabular-nums text-gray-950 dark:text-white">Rp {{ number_format((float) $this->grandTotal(), 0, ',', '.') }}</p>
                </div>
                <div class="space-y-3">
                    <p class="text-sm font-semibold text-gray-800 dark:text-gray-100">Skema pembayaran</p>
                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                        <button type="button" wire:click="setPaymentMode('pay_later')" @class(['rounded-xl border p-3 text-left transition', 'border-primary-500 bg-primary-50 ring-1 ring-primary-500 dark:bg-primary-400/10' => $paymentMode === 'pay_later', 'border-gray-200 hover:border-primary-300 dark:border-gray-700' => $paymentMode !== 'pay_later'])>
                            <span class="block text-sm font-semibold">Pay Later</span><span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">Bayar nanti, tanpa pembayaran sekarang</span>
                        </button>
                        @if ($this->canUsePartialPayment() && (float) $this->grandTotal() > 0)
                            <button type="button" wire:click="setPaymentMode('partial')" @class(['rounded-xl border p-3 text-left transition', 'border-primary-500 bg-primary-50 ring-1 ring-primary-500 dark:bg-primary-400/10' => $paymentMode === 'partial', 'border-gray-200 hover:border-primary-300 dark:border-gray-700' => $paymentMode !== 'partial'])>
                                <span class="block text-sm font-semibold">Partial / DP</span><span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">Catat nominal yang dibayar sekarang</span>
                            </button>
                        @endif
                        @if (count($this->paymentMethods()) > 0 || (float) $this->grandTotal() === 0.0)
                            <button type="button" wire:click="setPaymentMode('full')" @class(['rounded-xl border p-3 text-left transition', 'border-primary-500 bg-primary-50 ring-1 ring-primary-500 dark:bg-primary-400/10' => $paymentMode === 'full', 'border-gray-200 hover:border-primary-300 dark:border-gray-700' => $paymentMode !== 'full'])>
                                <span class="block text-sm font-semibold">Full Settlement</span><span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">Lunasi seluruh tagihan sekarang</span>
                            </button>
                        @endif
                    </div>
                    @if ($paymentMode === 'pay_later' && (float) $this->grandTotal() > 0)
                        <p class="rounded-lg bg-gray-50 p-3 text-sm text-gray-600 dark:bg-gray-800 dark:text-gray-300">Order akan dibuat dengan status Belum Bayar. Tidak ada transaksi pembayaran yang dicatat sekarang.</p>
                    @elseif ($paymentMode === 'partial')
                        <p class="rounded-lg bg-warning-50 p-3 text-sm text-warning-700 dark:bg-warning-400/10 dark:text-warning-400">Masukkan nominal DP yang benar-benar diterima. Sisa tagihan dapat dilunasi nanti dengan metode pembayaran berbeda.</p>
                    @endif
                </div>
                @if ($paymentMode !== 'pay_later' && (float) $this->grandTotal() > 0)
                    <div class="space-y-3">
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
                                <x-filament::button type="button" color="gray" wire:click="removePaymentLine({{ $index }})" class="mt-5 rounded-lg p-2" aria-label="Hapus metode pembayaran"><x-filament::icon icon="heroicon-o-trash" class="h-5 w-5" /></x-filament::button>
                                <div class="sm:col-span-3"><x-filament::input type="text" maxlength="255" placeholder="No. referensi (opsional)" wire:model="paymentLines.{{ $index }}.reference" class="text-sm" /></div>
                            </div>
                        @endforeach
                        @if (count($this->paymentMethods()) > 0)
                            <x-filament::button type="button" color="gray" outlined wire:click="addPaymentLine" class="w-full">+ Tambah metode pembayaran</x-filament::button>
                        @endif
                    </div>
                @elseif ($paymentMode !== 'pay_later' && (float) $this->grandTotal() > 0)
                    <p class="rounded-lg bg-warning-50 p-3 text-sm text-warning-700 dark:bg-warning-400/10 dark:text-warning-400">Belum ada metode pembayaran manual yang aktif untuk outlet ini.</p>
                @elseif ((float) $this->grandTotal() === 0.0)
                    <p class="rounded-lg bg-success-50 p-3 text-sm text-success-700 dark:bg-success-400/10 dark:text-success-400">Total tagihan Rp 0. Order akan langsung tercatat lunas tanpa pembayaran.</p>
                @endif
                <div class="space-y-2 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                    <div class="flex justify-between text-sm text-gray-600 dark:text-gray-300"><span>Total dibayar</span><span class="font-semibold tabular-nums">Rp {{ number_format((float) $this->paymentTotal(), 0, ',', '.') }}</span></div>
                    <div class="flex justify-between text-sm text-gray-600 dark:text-gray-300"><span>Sisa tagihan</span><span class="font-semibold tabular-nums">Rp {{ number_format(max(0, (float) $this->paymentRemaining()), 0, ',', '.') }}</span></div>
                    @error('paymentMode') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    @error('paymentLines') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    @error('paymentLines.*.amount') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col-reverse justify-between gap-2 sm:flex-row">
                    <x-filament::button type="button" color="gray" outlined wire:click="backToSummary">Kembali ke Ringkasan</x-filament::button>
                    <x-filament::button type="button" wire:click="continueToConfirmation">Lanjut ke Konfirmasi</x-filament::button>
                </div>
            </section>

        @elseif ($checkoutStep === 'confirmation')
            <section class="mx-auto w-full max-w-2xl space-y-4 rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-900">
                <div>
                    <h2 class="text-lg font-semibold text-gray-950 dark:text-white">Konfirmasi order</h2>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Periksa kembali pelanggan, item, dan pembayaran sebelum order disimpan.</p>
                </div>
                <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-800">
                    <p class="font-semibold text-gray-950 dark:text-white">{{ $this->selectedCustomer()?->name }}</p>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ count($this->cartLines()) }} item · Total Rp {{ number_format((float) $this->grandTotal(), 0, ',', '.') }}</p>
                </div>
                <div class="space-y-2">
                    <div class="flex justify-between text-sm"><span>Skema pembayaran</span><strong>{{ ['pay_later' => 'Pay Later', 'partial' => 'Partial / DP', 'full' => 'Full Settlement'][$paymentMode] ?? '—' }}</strong></div>
                    @foreach ($paymentLines as $line)
                        <div class="flex justify-between gap-3 text-sm"><span>{{ $this->paymentMethods()[$line['method'] ?? ''] ?? 'Metode tidak tersedia' }}</span><span class="font-semibold tabular-nums">Rp {{ number_format((float) ($line['amount'] ?? 0), 0, ',', '.') }}</span></div>
                    @endforeach
                    <div class="flex justify-between border-t border-gray-200 pt-3 text-sm dark:border-gray-700"><span>Total dibayar</span><strong>Rp {{ number_format((float) $this->paymentTotal(), 0, ',', '.') }}</strong></div>
                    <div class="flex justify-between text-sm"><span>Sisa tagihan</span><strong>Rp {{ number_format(max(0, (float) $this->paymentRemaining()), 0, ',', '.') }}</strong></div>
                </div>
                <div class="flex flex-col-reverse justify-between gap-2 border-t border-gray-200 pt-4 sm:flex-row dark:border-gray-700">
                    <x-filament::button type="button" color="gray" outlined wire:click="backToPayment">Kembali ke Pembayaran</x-filament::button>
                    <x-filament::button type="button" color="success" icon="heroicon-o-check" wire:click="createOrder" wire:loading.attr="disabled" wire:target="createOrder">Konfirmasi & Simpan Order</x-filament::button>
                </div>
            </section>

        @elseif ($checkoutStep === 'result')
            @if ($order = $this->lastCreatedOrder())
                <section class="mx-auto w-full max-w-2xl space-y-5 rounded-xl border border-success-200 bg-success-50 p-6 dark:border-success-500/30 dark:bg-success-400/10">
                    <div class="text-center">
                        <x-filament::icon icon="heroicon-o-check-circle" class="mx-auto h-12 w-12 text-success-600 dark:text-success-400" />
                        <h2 class="mt-3 text-xl font-bold text-success-800 dark:text-success-300">Order berhasil dibuat</h2>
                        <p class="mt-1 text-sm text-success-700 dark:text-success-400">{{ $order->invoice_no }}</p>
                    </div>
                    <div class="grid grid-cols-2 gap-3 rounded-xl bg-white/70 p-4 text-sm dark:bg-gray-900/50">
                        <div><p class="text-gray-500 dark:text-gray-400">Total</p><p class="font-semibold">Rp {{ number_format((float) $order->total, 0, ',', '.') }}</p></div>
                        <div><p class="text-gray-500 dark:text-gray-400">Dibayar</p><p class="font-semibold">Rp {{ number_format((float) $order->paid_amount, 0, ',', '.') }}</p></div>
                        <div><p class="text-gray-500 dark:text-gray-400">Status pembayaran</p><p class="font-semibold">{{ $order->payment_status->label() }}</p></div>
                        <div><p class="text-gray-500 dark:text-gray-400">Sisa tagihan</p><p class="font-semibold">Rp {{ number_format((float) $order->balanceDue(), 0, ',', '.') }}</p></div>
                    </div>
                    <div class="flex flex-col-reverse justify-center gap-2 sm:flex-row">
                        <x-filament::button type="button" color="gray" outlined wire:click="startNewOrder">Buat order berikutnya</x-filament::button>
                        <a href="{{ $this->receiptUrl($order) }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-success-600 px-4 py-2 text-sm font-semibold text-white hover:bg-success-700">
                            <x-filament::icon icon="heroicon-o-printer" class="h-4 w-4" /> Cetak Nota
                        </a>
                    </div>
                </section>
            @else
                <p class="text-sm text-danger-600">Order terakhir tidak dapat ditemukan.</p>
            @endif
        @endif
    </div>
</x-filament-panels::page>