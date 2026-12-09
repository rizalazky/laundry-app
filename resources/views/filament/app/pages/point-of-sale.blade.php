<x-filament-panels::page>
    <div class="space-y-5">


        @if ($checkoutStep === 'customer')
            <section class="w-full max-w-5xl space-y-4">
                <div class="max-w-xl space-y-2">
                    {{ $this->form }}
                    @error('customerId') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                </div>

                <div class="space-y-3">
                    <div>
                        <h2 class="text-base font-semibold text-gray-950 dark:text-white">Daftar Pelanggan</h2>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Pilih pelanggan yang sudah terdaftar, atau gunakan pencarian untuk menyaring nama dan nomor HP.</p>
                    </div>

                    <div class="max-w-xl">
                        <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                            <x-filament::input
                                type="search"
                                placeholder="Filter nama atau nomor HP pelanggan..."
                                wire:model.live.debounce.300ms="customerSearch"
                            />
                        </x-filament::input.wrapper>
                    </div>

                    <div class="divide-y divide-gray-200 dark:divide-gray-800">
                        @forelse ($this->customerCatalog() as $customer)
                            <x-filament::button
                                tag="button"
                                type="button"
                                color="gray"
                                wire:key="pos-customer-{{ $customer->id }}"
                                wire:click="selectCustomer({{ $customer->id }})"
                                class="w-full !justify-start !rounded-none !border-0 !bg-transparent !px-3 !py-3 !shadow-none hover:!bg-gray-50 dark:hover:!bg-gray-800"
                            >
                                <span class="flex w-full min-w-0 flex-col items-start gap-1 text-left">
                                    <span class="block max-w-full truncate font-semibold text-gray-950 dark:text-white">{{ $customer->name }}</span>
                                    <span class="block text-xs font-normal text-gray-500 dark:text-gray-400">{{ $customer->phone ?: 'Nomor HP belum diisi' }}</span>
                                    @if ($membershipTier = $customer->memberships->first()?->memberTier?->name)
                                        <span class="text-xs font-medium text-primary-600 dark:text-primary-400">{{ $membershipTier }} Member</span>
                                    @endif
                                </span>
                            </x-filament::button>
                        @empty
                            <div class="px-4 py-8 text-center">
                                <x-filament::icon icon="heroicon-o-users" class="mx-auto h-8 w-8 text-gray-400" />
                                <p class="mt-2 text-sm font-medium text-gray-700 dark:text-gray-200">Pelanggan tidak ditemukan</p>
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Coba kata kunci lain atau tambahkan pelanggan baru melalui pilihan di atas.</p>
                            </div>
                        @endforelse
                    </div>
                    <p class="text-xs text-gray-500 dark:text-gray-400">Menampilkan maksimal 50 pelanggan. Gunakan pencarian untuk menemukan pelanggan lainnya.</p>
                </div>
            </section>

        @elseif ($checkoutStep === 'cart')
            <div class="flex items-center justify-between gap-3 border-b border-gray-200 pb-3 dark:border-gray-700">
                <div class="min-w-0">
                    <p class="truncate font-semibold text-gray-950 dark:text-white">{{ $this->selectedCustomer()?->name }}</p>
                    <p class="truncate text-sm text-gray-500 dark:text-gray-400">{{ $this->selectedCustomer()?->phone ?: 'Nomor HP belum diisi' }}</p>
                </div>
                <x-filament::button type="button" size="sm" color="gray" outlined wire:click="backToCustomer">Ganti</x-filament::button>
            </div>

            <section class="grid w-full min-w-0 gap-6 pb-6 xl:grid-cols-[minmax(0,1fr)_minmax(22rem,0.85fr)]">
                <div class="min-w-0 space-y-4">
                    <div class="max-w-xl">
                        <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                            <x-filament::input
                                type="search"
                                placeholder="Filter nama layanan..."
                                wire:model.live.debounce.300ms="serviceSearch"
                            />
                        </x-filament::input.wrapper>
                    </div>

                    <x-filament::section>
                        <x-slot name="heading">Katalog Layanan</x-slot>
                        <x-slot name="description">Pilih layanan untuk menambahkannya ke keranjang. Pencarian hanya menyaring katalog.</x-slot>

                        <div class="grid max-h-[min(65dvh,42rem)] grid-cols-1 gap-2 overflow-y-auto pr-1 sm:grid-cols-2 xl:grid-cols-1 2xl:grid-cols-2">
                            @forelse ($this->serviceCatalog() as $service)
                                <x-filament::button
                                    tag="button"
                                    type="button"
                                    color="gray"
                                    outlined
                                    wire:key="pos-catalog-service-{{ $service->id }}"
                                    wire:click="beginAddService({{ $service->id }})"
                                    class="w-full justify-start text-left"
                                >
                                    <span class="flex w-full min-w-0 items-center justify-between gap-3">
                                        <span class="min-w-0">
                                            <span class="block truncate font-semibold">{{ $service->name }}</span>
                                            <span class="block text-xs font-normal text-gray-500 dark:text-gray-400">{{ $service->unit->label() }}</span>
                                        </span>
                                        <span class="shrink-0 text-sm font-semibold tabular-nums text-primary-700 dark:text-primary-400">Rp {{ number_format((float) $service->priceForBranch($this->currentBranch()), 0, ',', '.') }}</span>
                                    </span>
                                </x-filament::button>
                            @empty
                                <div class="col-span-full rounded-xl border border-dashed border-gray-300 px-4 py-8 text-center dark:border-gray-700">
                                    <x-filament::icon icon="heroicon-o-squares-2x2" class="mx-auto h-8 w-8 text-gray-400" />
                                    <p class="mt-2 text-sm font-medium text-gray-700 dark:text-gray-200">Layanan tidak ditemukan</p>
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Coba kata kunci lain atau periksa status layanan.</p>
                                </div>
                            @endforelse
                        </div>
                        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">Menampilkan maksimal 30 layanan aktif.</p>
                    </x-filament::section>
                </div>

                @if ($selectedServiceId !== null)
                    @php($editingService = $this->serviceForEditor())
                    @if ($editingService)
                        <div class="fixed inset-0 z-[100] flex items-end justify-center bg-gray-950/50 sm:items-center sm:p-4" role="presentation">
                            <button type="button" class="absolute inset-0 h-full w-full cursor-default" wire:click="closeServiceSearch" aria-label="Tutup dialog spesifikasi"></button>
                            <div wire:key="pos-service-editor-{{ $selectedServiceId }}-{{ $editingCartLineKey ?? 'new' }}" role="dialog" aria-modal="true" aria-labelledby="pos-service-editor-title" class="relative z-10 max-h-[92dvh] w-full overflow-y-auto rounded-t-2xl bg-white p-4 pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl dark:bg-gray-900 sm:max-w-xl sm:rounded-2xl sm:p-6">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <h4 id="pos-service-editor-title" class="font-semibold text-gray-950 dark:text-white">{{ $editingService->name }}</h4>
                                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ $editingService->unit->label() }}</p>
                                </div>
                                <x-filament::button type="button" size="sm" color="gray" outlined wire:click="closeServiceSearch">Batal</x-filament::button>
                            </div>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ $editingService->unit->value === 'pcs' ? 'Jumlah' : 'Berat / Jumlah' }}</label>
                                    <x-filament::input type="number" min="{{ $editingService->unit->value === 'pcs' ? 1 : 0.01 }}" step="{{ $editingService->unit->value === 'pcs' ? 1 : 0.01 }}" wire:model="serviceFormQuantity" />
                                    @error('serviceFormQuantity') <p class="mt-1 text-xs text-danger-600">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">Spesifikasi (opsional)</label>
                                    {{ $this->serviceEditorForm }}
                                    @error('serviceFormNotes') <p class="mt-1 text-xs text-danger-600">{{ $message }}</p> @enderror
                                </div>
                            </div>
                            <div>
                                <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">Foto kondisi awal (maks. 5 foto, 5 MB/foto)</label>
                                <input type="file" accept="image/jpeg,image/png,image/webp" multiple wire:model="serviceFormPhotos" class="block w-full text-sm text-gray-600 file:mr-3 file:rounded-lg file:border-0 file:bg-gray-100 file:px-3 file:py-2 file:font-medium dark:text-gray-300 dark:file:bg-gray-800" />
                                @error('serviceFormPhotos.*') <p class="mt-1 text-xs text-danger-600">{{ $message }}</p> @enderror
                                @if (count($serviceFormPhotos))
                                    <div class="mt-3 flex flex-wrap gap-2">
                                        @foreach ($serviceFormPhotos as $photo)
                                            <div class="h-16 w-16 overflow-hidden rounded-lg border border-gray-200 dark:border-gray-700">
                                                <img src="{{ $photo->temporaryUrl() }}" alt="Preview foto kondisi awal" class="h-full w-full object-cover">
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                                @if (count($serviceFormPhotos))
                                    <x-filament::button type="button" size="sm" color="gray" outlined class="mt-2" wire:click="clearServicePhotos">Hapus foto terpilih</x-filament::button>
                                @endif
                            </div>
                            <div class="flex flex-col-reverse gap-2 border-t border-gray-200 pt-4 dark:border-gray-700 sm:flex-row sm:items-center sm:justify-between">
                                @if ($editingCartLineKey)
                                    <x-filament::button type="button" size="sm" color="danger" outlined wire:click="removeFromCart('{{ $editingCartLineKey }}')">Hapus layanan</x-filament::button>
                                @else
                                    <span class="hidden sm:block"></span>
                                @endif
                                <div class="flex justify-end gap-2">
                                    <x-filament::button type="button" color="gray" outlined wire:click="closeServiceSearch">Batal</x-filament::button>
                                    <x-filament::button type="button" wire:click="saveServiceToCart">Simpan</x-filament::button>
                                </div>
                            </div>
                            </div>
                        </div>
                    @endif
                @endif

                <div class="flex min-w-0 flex-col gap-3">
                    @if ($this->cartLines() !== [])
                        <div class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($this->cartLines() as $line)
                                <div wire:key="pos-cart-line-{{ $line['line_key'] }}" class="flex items-center justify-between gap-3 border-b border-gray-100 py-4 last:border-0 dark:border-gray-800">
                                    <button
                                        type="button"
                                        wire:click="editCartLine('{{ $line['line_key'] }}')"
                                        class="min-w-0 flex-1 rounded-lg py-1 text-left transition hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 dark:hover:bg-gray-800"
                                        aria-label="Edit {{ $line['name'] }}"
                                    >
                                        <span class="block truncate font-semibold text-gray-950 dark:text-white">{{ $line['name'] }}</span>
                                        <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">Rp {{ number_format((float) $line['price'], 0, ',', '.') }} / {{ $line['unit_label'] }}</span>
                                        @if (filled($line['notes']))
                                            <span class="mt-1 block max-w-full truncate text-xs text-gray-500 dark:text-gray-400">Instruksi: {{ $line['notes'] }}</span>
                                        @endif
                                        @if ($line['photo_count'] > 0)
                                            <span class="mt-1 inline-flex items-center gap-1 text-xs text-success-700 dark:text-success-400"><x-filament::icon icon="heroicon-o-camera" class="h-3.5 w-3.5" /> {{ $line['photo_count'] }} foto</span>
                                        @endif
                                    </button>
                                    <div class="flex shrink-0 flex-col items-end gap-2">
                                        <span class="font-semibold tabular-nums text-gray-950 dark:text-white">Rp {{ number_format((float) $line['subtotal'], 0, ',', '.') }}</span>
                                        <div class="inline-flex items-center gap-1 rounded-lg bg-gray-100 p-1 dark:bg-gray-800">
                                            <button type="button" wire:click="adjustCartQuantity('{{ $line['line_key'] }}', -1)" class="flex h-8 w-8 items-center justify-center rounded-md text-base font-medium text-gray-700 transition hover:bg-white disabled:opacity-40 dark:text-gray-200 dark:hover:bg-gray-700" aria-label="Kurangi {{ $line['name'] }}">−</button>
                                            <span class="min-w-8 text-center text-sm font-semibold tabular-nums text-gray-900 dark:text-white">{{ rtrim(rtrim(number_format((float) $line['quantity'], 2, ',', '.'), '0'), ',') }}</span>
                                            <button type="button" wire:click="adjustCartQuantity('{{ $line['line_key'] }}', 1)" class="flex h-8 w-8 items-center justify-center rounded-md text-base font-medium text-gray-700 transition hover:bg-white dark:text-gray-200 dark:hover:bg-gray-700" aria-label="Tambah {{ $line['name'] }}">+</button>
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <div class="px-4 py-10 text-center">
                            <x-filament::icon icon="heroicon-o-shopping-cart" class="mx-auto h-8 w-8 text-gray-400" />
                            <p class="mt-2 text-sm font-medium text-gray-700 dark:text-gray-200">Keranjang masih kosong</p>
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Cari layanan untuk mulai menambahkan item.</p>
                        </div>
                    @endif
                    <div data-pos-cart-summary class="sticky bottom-0 z-20 border-t border-gray-200 bg-white/95 py-3 backdrop-blur dark:border-gray-700 dark:bg-gray-950/95">
                        <div class="w-full">
                            <div class="mb-3 flex items-center justify-between">
                                <span class="font-semibold text-gray-900 dark:text-white">Subtotal</span>
                                <span class="text-xl font-bold tabular-nums text-primary-700 dark:text-primary-400">Rp {{ number_format((float) $this->subtotal(), 0, ',', '.') }}</span>
                            </div>
                            <x-filament::button type="button" size="xl" class="w-full" wire:click="continueToSummary" :disabled="count($this->cartLines()) === 0">Lanjut checkout</x-filament::button>
                        </div>
                    </div>
                </div>
            </section>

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
                    <div class="mt-4 space-y-4 border-t border-gray-200 pt-4 dark:border-gray-700">                        <div class="flex items-center justify-between text-sm">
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
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Pilih skema pembayaran dan cara pemrosesan yang tersedia di outlet ini.</p>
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
                                <span class="block text-sm font-semibold">Partial / DP</span><span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">Bayar sebagian sekarang</span>
                            </button>
                        @endif
                        @if (count($this->paymentMethods()) > 0 || count($this->gatewayPaymentMethods()) > 0 || (float) $this->grandTotal() === 0.0)
                            <button type="button" wire:click="setPaymentMode('full')" @class(['rounded-xl border p-3 text-left transition', 'border-primary-500 bg-primary-50 ring-1 ring-primary-500 dark:bg-primary-400/10' => $paymentMode === 'full', 'border-gray-200 hover:border-primary-300 dark:border-gray-700' => $paymentMode !== 'full'])>
                                <span class="block text-sm font-semibold">Full Settlement</span><span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">Lunasi seluruh tagihan sekarang</span>
                            </button>
                        @endif
                    </div>
                    @if ($paymentMode === 'pay_later' && (float) $this->grandTotal() > 0)
                        <p class="rounded-lg bg-gray-50 p-3 text-sm text-gray-600 dark:bg-gray-800 dark:text-gray-300">Order akan dibuat dengan status Belum Bayar. Tidak ada transaksi pembayaran yang dicatat sekarang.</p>
                    @elseif ($paymentMode === 'partial')
                        <p class="rounded-lg bg-warning-50 p-3 text-sm text-warning-700 dark:bg-warning-400/10 dark:text-warning-400">Masukkan nominal DP yang benar-benar dibayar. Sisa tagihan dapat dilunasi nanti dengan metode yang sama atau berbeda.</p>
                    @endif
                </div>

                @if ($paymentMode !== 'pay_later' && (float) $this->grandTotal() > 0)
                    @if (count($this->paymentMethods()) > 0 || count($this->gatewayPaymentMethods()) > 0)
                    <div class="space-y-3">
                        <p class="text-sm font-semibold text-gray-800 dark:text-gray-100">Metode pembayaran</p>
                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                            @foreach ($this->paymentMethods() as $method => $label)
                                <button type="button" wire:click="selectManualPaymentMethod('{{ $method }}')" class="flex items-center justify-between rounded-xl border border-gray-200 p-3 text-left text-sm transition hover:border-primary-400 dark:border-gray-700">
                                    <span class="font-medium">{{ $label }}</span>
                                    <x-filament::icon icon="heroicon-m-plus-circle" class="h-5 w-5 text-gray-400" />
                                </button>
                            @endforeach
                            @foreach ($this->gatewayPaymentMethods() as $method => $label)
                                <button type="button" wire:click="setPaymentChannel('gateway')" class="flex items-center justify-between rounded-xl border border-gray-200 p-3 text-left text-sm transition hover:border-primary-400 dark:border-gray-700">
                                    <span class="font-medium">{{ $label }}</span>
                                    <x-filament::icon icon="heroicon-m-plus-circle" class="h-5 w-5 text-gray-400" />
                                </button>
                            @endforeach
                        </div>

                        @if ($paymentChannel === 'manual' && count($paymentLines) > 0)
                            <div class="divide-y divide-gray-100 rounded-xl border border-gray-200 dark:divide-gray-800 dark:border-gray-700">
                                @foreach ($paymentLines as $index => $line)
                                    <div wire:key="pos-payment-line-{{ $index }}" class="flex items-center gap-3 p-3">
                                        <button type="button" wire:click="openPaymentLineEditor({{ $index }})" class="flex min-w-0 flex-1 items-center justify-between gap-3 text-left">
                                            <span class="truncate text-sm font-medium text-gray-800 dark:text-gray-100">{{ $this->paymentMethods()[$line['method'] ?? ''] ?? 'Metode pembayaran' }}</span>
                                            <span class="shrink-0 text-sm font-semibold tabular-nums">Rp {{ number_format((float) ($line['amount'] ?? 0), 0, ',', '.') }}</span>
                                        </button>
                                        <x-filament::button type="button" size="sm" color="gray" outlined wire:click="openPaymentLineEditor({{ $index }})">Ubah</x-filament::button>
                                        <x-filament::button type="button" size="sm" color="danger" outlined wire:click="removePaymentLine({{ $index }})" aria-label="Hapus metode pembayaran"><x-filament::icon icon="heroicon-o-trash" class="h-4 w-4" /></x-filament::button>
                                    </div>
                                @endforeach
                            </div>
                        @elseif ($paymentChannel === 'gateway' && filled($gatewayPaymentMethodId))
                            <div class="rounded-xl border border-gray-200 p-3 dark:border-gray-700">
                                <button type="button" wire:click="openPaymentLineEditor(0)" class="flex w-full items-center justify-between gap-3 text-left">
                                    <span class="text-sm font-medium">{{ $this->selectedGatewayPaymentMethod()?->name ?? 'QRIS (Midtrans)' }}</span>
                                    <span class="text-sm font-semibold tabular-nums">Rp {{ number_format((float) $gatewayPaymentAmount, 0, ',', '.') }}</span>
                                </button>
                                <p class="mt-1 text-xs text-gray-500">Pembayaran QRIS akan ditampilkan setelah order dibuat.</p>
                            </div>
                        @endif

                        @if (count($this->gatewayPaymentMethods()) === 0)
                            <p class="rounded-lg bg-warning-50 p-3 text-xs text-warning-700 dark:bg-warning-400/10 dark:text-warning-400">{{ $this->gatewayPaymentAvailabilityMessage() }}</p>
                        @endif

                        @if ($paymentLineEditorOpen)
                            <div class="fixed inset-0 z-[110] flex items-end justify-center bg-gray-950/50 sm:items-center sm:p-4" role="presentation">
                                <button type="button" class="absolute inset-0 h-full w-full" wire:click="closePaymentLineEditor" aria-label="Tutup editor pembayaran"></button>
                                <div role="dialog" aria-modal="true" aria-labelledby="pos-payment-line-editor-title" class="relative z-10 w-full rounded-t-2xl bg-white p-4 shadow-2xl dark:bg-gray-900 sm:max-w-lg sm:rounded-2xl sm:p-6">
                                    <div class="mb-4 flex items-center justify-between gap-3">
                                        <h4 id="pos-payment-line-editor-title" class="font-semibold text-gray-950 dark:text-white">Detail pembayaran</h4>
                                        <x-filament::button type="button" size="sm" color="gray" outlined wire:click="closePaymentLineEditor">Tutup</x-filament::button>
                                    </div>
                                    @if ($paymentChannel === 'manual')
                                        <div class="space-y-3">
                                            <div>
                                                <label class="mb-1 block text-sm font-medium">Metode pembayaran</label>
                                                <x-filament::input.select wire:model="paymentLineEditorData.method">
                                                    @foreach ($this->paymentMethods() as $method => $label)
                                                        <option value="{{ $method }}">{{ $label }}</option>
                                                    @endforeach
                                                </x-filament::input.select>
                                            </div>
                                            <div>
                                                <label class="mb-1 block text-sm font-medium">Nominal</label>
                                                <x-filament::input type="number" min="0.01" step="0.01" wire:model="paymentLineEditorData.amount" />
                                            </div>
                                            <div>
                                                <label class="mb-1 block text-sm font-medium">No. referensi (opsional)</label>
                                                <x-filament::input type="text" maxlength="255" wire:model="paymentLineEditorData.reference" placeholder="Masukkan nomor referensi" />
                                            </div>
                                        </div>
                                    @else
                                        <div>
                                            <label class="mb-1 block text-sm font-medium">Nominal pembayaran (IDR)</label>
                                            <x-filament::input type="number" min="1" step="1" wire:model="paymentLineEditorData.amount" />
                                            <p class="mt-2 text-xs text-gray-500">Nominal QRIS harus berupa bilangan bulat Rupiah.</p>
                                        </div>
                                    @endif
                                    @error('paymentLineEditorData.amount') <p class="mt-1 text-xs text-danger-600">{{ $message }}</p> @enderror
                                    @error('paymentLineEditorData.method') <p class="mt-1 text-xs text-danger-600">{{ $message }}</p> @enderror
                                    <div class="mt-5 flex justify-end gap-2 border-t border-gray-200 pt-4 dark:border-gray-700">
                                        <x-filament::button type="button" color="gray" outlined wire:click="closePaymentLineEditor">Batal</x-filament::button>
                                        <x-filament::button type="button" wire:click="savePaymentLineEditor">Simpan</x-filament::button>
                                    </div>
                                </div>
                            </div>
                        @endif
                    </div>
                    @else
                        <p class="rounded-lg bg-warning-50 p-3 text-sm text-warning-700 dark:bg-warning-400/10 dark:text-warning-400">Belum ada metode pembayaran yang aktif dan tersedia untuk outlet ini.</p>
                    @endif
                @elseif ((float) $this->grandTotal() === 0.0)
                    <p class="rounded-lg bg-success-50 p-3 text-sm text-success-700 dark:bg-success-400/10 dark:text-success-400">Total tagihan Rp 0. Order akan langsung tercatat lunas tanpa pembayaran.</p>
                @endif

                <div class="space-y-2 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                    <div class="flex justify-between text-sm text-gray-600 dark:text-gray-300"><span>Total dibayar / diajukan</span><span class="font-semibold tabular-nums">Rp {{ number_format((float) $this->paymentTotal(), 0, ',', '.') }}</span></div>
                    <div class="flex justify-between text-sm text-gray-600 dark:text-gray-300"><span>Sisa tagihan</span><span class="font-semibold tabular-nums">Rp {{ number_format(max(0, (float) $this->paymentRemaining()), 0, ',', '.') }}</span></div>
                    @error('paymentMode') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    @error('paymentChannel') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    @error('paymentLines') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror                    @error('paymentLines.*.amount') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    @error('gatewayPaymentMethodId') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    @error('gatewayPaymentAmount') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col-reverse justify-between gap-2 sm:flex-row">
                    <x-filament::button type="button" color="gray" outlined wire:click="backToSummary">Kembali ke Ringkasan</x-filament::button>
                    <x-filament::button type="button" wire:click="continueToConfirmation">Lanjut ke Konfirmasi</x-filament::button>
                </div>
            </section>

        @elseif ($checkoutStep === 'confirmation')
            <section class="mx-auto w-full max-w-2xl space-y-4 rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-700 dark:bg-gray-900">
                <div>
                    <h2 class="text-lg font-semibold text-gray-950 dark:text-white">Konfirmasi order dan pembayaran</h2>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Pastikan detail order dan instruksi pembayaran sudah benar sebelum melanjutkan.</p>
                </div>
                <div class="rounded-xl bg-gray-50 p-4 dark:bg-gray-800">
                    <p class="font-semibold text-gray-950 dark:text-white">{{ $this->selectedCustomer()?->name }}</p>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ count($this->cartLines()) }} item · Total Rp {{ number_format((float) $this->grandTotal(), 0, ',', '.') }}</p>
                </div>
                <div class="space-y-2">
                    <div class="flex justify-between text-sm"><span>Skema pembayaran</span><strong>{{ ['pay_later' => 'Pay Later', 'partial' => 'Partial / DP', 'full' => 'Full Settlement'][$paymentMode] ?? '—' }}</strong></div>
                    @if ($paymentMode !== 'pay_later' && (float) $this->grandTotal() > 0)
                        @if ($paymentChannel === 'gateway')
                            @php($gatewayMethod = $this->selectedGatewayPaymentMethod())
                            <div class="rounded-xl border border-primary-200 bg-primary-50 p-4 dark:border-primary-500/30 dark:bg-primary-400/10">
                                <p class="font-semibold text-primary-800 dark:text-primary-300">QRIS Midtrans</p>
                                @if ($gatewayMethod)
                                    <p class="mt-1 text-xs text-primary-700 dark:text-primary-400">Metode: {{ $gatewayMethod->name }}</p>
                                @endif
                                <p class="mt-1 text-sm text-primary-700 dark:text-primary-400">Nominal QRIS: Rp {{ number_format((float) $this->gatewayPaymentAmount, 0, ',', '.') }}</p>
                                <p class="mt-2 text-xs text-primary-700 dark:text-primary-400">Order akan tersimpan terlebih dahulu. Order belum dianggap lunas sampai backend menerima dan memverifikasi notifikasi pembayaran dari Midtrans.</p>
                            </div>
                        @else
                            @foreach ($paymentLines as $line)
                                @php($method = $this->manualPaymentMethodForConfirmation($line['method'] ?? null))
                                <div class="rounded-xl border border-gray-200 p-3 dark:border-gray-700">
                                    <div class="flex justify-between gap-3 text-sm">
                                        <strong>{{ $method?->name ?? 'Metode tidak tersedia' }}</strong>
                                        <span class="font-semibold tabular-nums">Rp {{ number_format((float) ($line['amount'] ?? 0), 0, ',', '.') }}</span>
                                    </div>
                                    @if ($method?->bank_name || $method?->account_number || $method?->account_holder)
                                        <dl class="mt-2 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-xs">
                                            @if ($method->bank_name)<dt class="text-gray-500 dark:text-gray-400">Bank</dt><dd class="font-medium">{{ $method->bank_name }}</dd>@endif
                                            @if ($method->account_number)<dt class="text-gray-500 dark:text-gray-400">No. rekening</dt><dd class="font-medium">{{ $method->account_number }}</dd>@endif
                                            @if ($method->account_holder)<dt class="text-gray-500 dark:text-gray-400">Atas nama</dt><dd class="font-medium">{{ $method->account_holder }}</dd>@endif
                                        </dl>
                                    @endif
                                    @if (filled($method?->instructions))
                                        <p class="mt-2 whitespace-pre-line text-xs text-gray-600 dark:text-gray-300">{{ $method->instructions }}</p>
                                    @endif
                                    <p class="mt-2 text-xs text-warning-700 dark:text-warning-400">Pastikan pembayaran benar-benar sudah diterima atau terverifikasi sebelum mengonfirmasi transaksi ini.</p>
                                </div>
                            @endforeach
                        @endif
                    @else
                        <p class="rounded-lg bg-gray-50 p-3 text-sm text-gray-600 dark:bg-gray-800 dark:text-gray-300">Tidak ada pembayaran yang dicatat saat order dibuat.</p>
                    @endif
                    <div class="flex justify-between border-t border-gray-200 pt-3 text-sm dark:border-gray-700"><span>Total dibayar / diajukan</span><strong>Rp {{ number_format((float) $this->paymentTotal(), 0, ',', '.') }}</strong></div>
                    <div class="flex justify-between text-sm"><span>Sisa tagihan</span><strong>Rp {{ number_format(max(0, (float) $this->paymentRemaining()), 0, ',', '.') }}</strong></div>
                    @error('paymentMode') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    @error('paymentLines') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    @error('gatewayPaymentMethodId') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    @error('gatewayPaymentAmount') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col-reverse justify-between gap-2 border-t border-gray-200 pt-4 sm:flex-row dark:border-gray-700">
                    <x-filament::button type="button" color="gray" outlined wire:click="backToPayment">Kembali ke Pembayaran</x-filament::button>
                    <x-filament::button type="button" color="success" icon="heroicon-o-check" wire:click="createOrder" wire:loading.attr="disabled" wire:target="createOrder">{{ $paymentChannel === 'gateway' && $paymentMode !== 'pay_later' ? 'Buat Order & Tampilkan QRIS' : 'Konfirmasi & Simpan Order' }}</x-filament::button>
                </div>
            </section>

        @elseif ($checkoutStep === 'result')
            @if ($order = $this->lastCreatedOrder())
                @php($attempt = $this->lastCreatedGatewayAttempt())
                <section
                    @if (in_array($attempt?->status, ['creating', 'pending'], true) || $this->hasLegacyAmbiguousGatewayAttempts())
                        wire:poll.5s
                    @endif
                    class="mx-auto w-full max-w-2xl space-y-5 rounded-xl border border-success-200 bg-success-50 p-6 dark:border-success-500/30 dark:bg-success-400/10"
                >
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
                    @if ($this->lastCreatedGatewayMethodId !== null)
                        <div class="space-y-3 rounded-xl border border-primary-200 bg-primary-50 p-4 dark:border-primary-500/30 dark:bg-primary-400/10">
                            <div>
                                <p class="font-semibold text-primary-800 dark:text-primary-300">Pembayaran QRIS Midtrans</p>
                                @if ($attempt)
                                    <p class="mt-1 text-sm text-primary-700 dark:text-primary-400">Status pembayaran: {{ ucfirst($attempt->status) }} · Rp {{ number_format((float) $attempt->amount, 0, ',', '.') }}</p>
                                @endif
                                @if ($order->payment_status->value !== 'paid')
                                    <p class="mt-1 text-xs text-primary-700 dark:text-primary-400">Scan QRIS menggunakan aplikasi pembayaran. Order baru dianggap lunas setelah status pembayaran diverifikasi oleh backend.</p>
                                @endif
                            </div>
                            @if ($attempt?->status === 'pending' && filled($attempt->provider_transaction_id))
                                <div class="flex flex-col items-center gap-3 rounded-xl bg-white p-4 dark:bg-gray-950">
                                    <img src="{{ route('payments.midtrans.qris', ['attempt' => $attempt->getKey()]) }}" alt="QRIS pembayaran {{ $order->invoice_no }}" class="h-64 w-64 max-w-full object-contain" />
                                    <p class="text-center text-sm font-semibold text-gray-900 dark:text-white">Scan QRIS untuk membayar Rp {{ number_format((float) $attempt->amount, 0, ',', '.') }}</p>
                                    @if ($attempt->expires_at)
                                        <p class="text-xs text-gray-500 dark:text-gray-400">QR berlaku sampai {{ $attempt->expires_at->format('H:i') }} WIB</p>
                                    @endif
                                </div>
                                <x-filament::button type="button" color="gray" outlined wire:click="refreshOrderResult">Perbarui status pembayaran</x-filament::button>
                            @elseif ($attempt?->status === 'creating')
                                <p class="text-sm text-warning-700 dark:text-warning-400">Sedang memastikan status transaksi ke Midtrans. Jangan membuat QRIS baru selama pemeriksaan berlangsung.</p>
                                <x-filament::button type="button" color="gray" outlined wire:click="refreshOrderResult">Periksa status transaksi</x-filament::button>
                            @elseif ($attempt?->status === 'pending')
                                <p class="text-sm text-primary-700 dark:text-primary-400">Transaksi QRIS sedang diproses. Status akan diperbarui otomatis setelah konfirmasi dari Midtrans.</p>
                                <x-filament::button type="button" color="gray" outlined wire:click="refreshOrderResult">Perbarui status pembayaran</x-filament::button>
                            @elseif ($this->hasLegacyAmbiguousGatewayAttempts())
                                <p class="text-sm text-warning-700 dark:text-warning-400">Attempt QRIS lama perlu diperiksa ke Midtrans. Jangan membuat QRIS baru sebelum status transaksi sebelumnya dipastikan.</p>
                                <x-filament::button type="button" color="gray" outlined wire:click="refreshOrderResult">Rekonsiliasi transaksi lama</x-filament::button>
                            @elseif ($attempt?->status === 'settled')
                                <p class="text-sm font-semibold text-success-700 dark:text-success-400">Pembayaran gateway telah terkonfirmasi.</p>
                            @elseif ($gatewayStartError || $attempt === null || in_array($attempt->status, ['failed', 'expired', 'cancelled'], true))
                                <p class="text-sm text-danger-700 dark:text-danger-400">{{ $gatewayStartError ?: 'Transaksi QRIS tidak aktif. Order tetap tersimpan dan belum lunas.' }}</p>
                                <x-filament::button type="button" color="warning" wire:click="startGatewayPayment" wire:loading.attr="disabled" wire:target="startGatewayPayment">Buat QRIS lagi</x-filament::button>
                            @endif
                        </div>
                    @endif
                    <section class="space-y-3 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900/40">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <h3 class="font-semibold text-gray-950 dark:text-white">Pratinjau nota</h3>
                                <p class="text-xs text-gray-500 dark:text-gray-400">Tampilan struk 80mm yang akan dibuka saat dicetak.</p>
                            </div>
                            <a href="{{ $this->receiptUrl($order) }}" target="_blank" rel="noopener noreferrer" class="text-sm font-medium text-primary-600 hover:underline dark:text-primary-400">Buka nota penuh</a>
                        </div>
                        <iframe
                            title="Pratinjau nota {{ $order->invoice_no }}"
                            src="{{ $this->receiptUrl($order) }}"
                            loading="lazy"
                            class="h-[560px] w-full rounded-lg border border-gray-200 bg-white dark:border-gray-700"
                        ></iframe>
                    </section>

                    <section class="space-y-3 rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900/40">
                        <div>
                            <h3 class="font-semibold text-gray-950 dark:text-white">Label produksi</h3>
                            <p class="text-xs text-gray-500 dark:text-gray-400">Cetak label sesuai pembagian paket produksi order ini.</p>
                        </div>
                        @php($productionPackages = $this->productionPackages($order))
                        @if ($productionPackages->isNotEmpty())
                            <div class="grid gap-2 sm:grid-cols-2">
                                @foreach ($productionPackages as $package)
                                    <a
                                        href="{{ route('orders.packages.label', ['order' => $order, 'package' => $package]) }}"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="flex min-h-11 items-center justify-between gap-3 rounded-lg border border-gray-200 px-3 py-2 text-sm font-medium hover:bg-gray-50 dark:border-gray-700 dark:hover:bg-gray-800"
                                    >
                                        <span class="inline-flex items-center gap-2">
                                            <x-filament::icon icon="heroicon-o-printer" class="h-4 w-4" />
                                            <span>{{ $package->code }} · {{ $package->name }}</span>
                                        </span>
                                        <span class="shrink-0 text-xs text-gray-500">Cetak · {{ $package->items_count }} item</span>
                                    </a>
                                @endforeach
                            </div>
                        @else
                            <p class="rounded-lg bg-gray-50 p-3 text-sm text-gray-600 dark:bg-gray-800 dark:text-gray-300">Belum ada paket produksi untuk order ini. Paket dapat diatur dari halaman detail order.</p>
                        @endif
                    </section>

                    <section class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900/40">
                        <h3 class="font-semibold text-gray-950 dark:text-white">Kirim informasi ke pelanggan</h3>
                        @if ($whatsappUrl = $this->whatsappUrl($order))
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Pesan WhatsApp sudah disiapkan dengan nomor nota, total, status pembayaran, estimasi selesai, dan link tracking yang masih aktif.</p>
                            <a
                                href="{{ $whatsappUrl }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="mt-3 inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-[#16a34a] px-4 py-2 text-sm font-semibold text-white hover:bg-[#15803d]"
                            >
                                <x-filament::icon icon="heroicon-o-chat-bubble-left-right" class="h-4 w-4" /> Kirim via WhatsApp
                            </a>
                        @else
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Nomor WhatsApp pelanggan belum tersedia. Lengkapi nomor HP pelanggan untuk mengirim informasi order.</p>
                        @endif
                    </section>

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