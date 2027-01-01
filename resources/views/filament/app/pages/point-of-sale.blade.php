<x-filament-panels::page>
    <div class="space-y-5">


        @if ($checkoutStep === 'customer')
            <section class="w-full space-y-4">
                <div class="w-full space-y-2">
                    {{ $this->form }}
                    @error('customerId') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                </div>

                    <div class="grid w-full grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-3">
                        @forelse ($this->customerCatalog() as $customer)
                            <x-filament::button
                                tag="button"
                                type="button"
                                color="gray"
                                outlined
                                wire:key="pos-customer-{{ $customer->id }}"
                                wire:click="selectCustomer({{ $customer->id }})"
                                class="w-full justify-start text-left"
                            >
                                <span class="flex w-full min-w-0 flex-col items-start gap-1">
                                    <span class="block max-w-full truncate font-semibold">{{ $customer->name }}</span>
                                    <span class="block text-xs font-normal text-gray-500 dark:text-gray-400">{{ $customer->phone ?: 'Nomor HP belum diisi' }}</span>
                                    @if ($membershipTier = $customer->memberships->first()?->memberTier?->name)
                                        <span class="text-xs font-medium text-primary-600 dark:text-primary-400">{{ $membershipTier }} Member</span>
                                    @endif
                                </span>
                            </x-filament::button>
                        @empty
                            <div class="col-span-full rounded-xl border border-dashed border-gray-300 px-4 py-8 text-center dark:border-gray-700">
                                <x-filament::icon icon="heroicon-o-users" class="mx-auto h-8 w-8 text-gray-400" />
                                <p class="mt-2 text-sm font-medium text-gray-700 dark:text-gray-200">Pelanggan tidak ditemukan</p>
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Coba kata kunci lain atau tambahkan pelanggan baru melalui pilihan di atas.</p>
                            </div>
                        @endforelse
                    </div>
            </section>

        @elseif ($checkoutStep === 'cart')
            <div class="flex items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3 dark:border-gray-700 dark:bg-gray-900">
                <div class="min-w-0">
                    <p class="truncate font-semibold text-gray-950 dark:text-white">{{ $this->selectedCustomer()?->name }}</p>
                    <p class="truncate text-sm text-gray-500 dark:text-gray-400">{{ $this->selectedCustomer()?->phone ?: 'Nomor HP belum diisi' }}</p>
                </div>
                <x-filament::button type="button" size="sm" color="gray" outlined wire:click="backToCustomer">Ganti</x-filament::button>
            </div>

            @if (! $this->selectedCustomer()?->hasValidPhone())
                <div class="rounded-xl border border-warning-300 bg-warning-50 px-4 py-3 dark:border-warning-500/40 dark:bg-warning-500/10">
                    <p class="text-sm font-semibold text-warning-800 dark:text-warning-200">Nomor HP pelanggan belum diisi</p>
                    <p class="mt-1 text-sm text-warning-700 dark:text-warning-300">Lengkapi nomor HP / WhatsApp pelanggan untuk melanjutkan. Invoice dan pemberitahuan siap ambil dikirim ke nomor ini.</p>
                    <div class="mt-3 flex flex-col gap-2 sm:flex-row">
                        <x-filament::input.wrapper class="w-full sm:max-w-xs">
                            <x-filament::input type="tel" placeholder="081234567890" wire:model="customerPhone" />
                        </x-filament::input.wrapper>
                        <x-filament::button type="button" wire:click="saveCustomerPhone">Simpan Nomor HP</x-filament::button>
                    </div>
                    @error('customerPhone') <p class="mt-2 text-sm text-danger-600">{{ $message }}</p> @enderror
                </div>
            @endif

            <section class="grid w-full min-w-0 gap-6 pb-32 xl:grid-cols-[minmax(0,1fr)_minmax(22rem,0.85fr)]">
                <div class="w-full min-w-0 space-y-4">
                    <div class="w-full min-w-0">
                        <x-filament::input.wrapper class="!w-full" prefix-icon="heroicon-m-magnifying-glass">
                            <x-filament::input
                                class="!w-full"
                                type="search"
                                placeholder="Filter nama layanan..."
                                wire:model.live.debounce.300ms="serviceSearch"
                            />
                        </x-filament::input.wrapper>
                    </div>
                    @php($cartLinesByService = collect($this->cartLines())->groupBy('id'))
                    <div class="w-full space-y-2">
                        @forelse ($this->serviceCatalog() as $service)
                            @php($selectedLines = $cartLinesByService->get($service->id, collect()))
                            @php($selectedQuantity = $selectedLines->sum(fn (array $line): float => (float) $line['quantity']))
                            @php($primaryLine = $selectedLines->first())
                            <div
                                wire:key="pos-catalog-service-{{ $service->id }}"
                                class="group flex w-full items-center gap-3 rounded-xl border border-gray-200 bg-white p-3 transition hover:border-primary-300 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:hover:bg-gray-800"
                            >
                                @if ($primaryLine)
                                    @php($unitPrice = (float) $service->priceForBranch($this->currentBranch()))
                                @endif

                                <x-filament::button
                                    type="button"
                                    color="gray"
                                    wire:click="{{ $primaryLine ? 'editCartLine(\'' . $primaryLine['line_key'] . '\')' : 'beginAddService(' . $service->id . ')' }}"
                                    class="min-w-0 ring-0 flex-1 !justify-start !whitespace-normal !rounded-none !border-0 !bg-transparent !px-0 !py-0 !shadow-none hover:!bg-transparent"
                                >
                                    <span class="flex min-w-0 flex-1 flex-col items-start text-left">
                                        <span class="max-w-full truncate font-semibold text-gray-950 dark:text-white">{{ $service->name }}</span>
                                        <span class="mt-1 text-xs font-normal text-gray-500 dark:text-gray-400">{{ $service->unit->label() }}</span>
                                        @if ($selectedLines->count() > 1)
                                            <span class="mt-1 text-xs font-normal text-gray-500 dark:text-gray-400">{{ $selectedLines->count() }} item dengan spesifikasi berbeda</span>
                                        @elseif ($primaryLine && (filled($primaryLine['notes']) || $primaryLine['photo_count'] > 0))
                                            <span class="mt-1 text-xs font-normal text-gray-500 dark:text-gray-400">Spesifikasi/foto tersimpan · klik kartu untuk mengubah</span>
                                        @endif
                                        @unless ($primaryLine)
                                            <span class="mt-1 text-sm font-semibold text-primary-600 dark:text-primary-400">Rp {{ $this->formatMoney((float) $service->priceForBranch($this->currentBranch())) }}</span>
                                        @endunless
                                    </span>
                                </x-filament::button>

                                @if ($primaryLine)
                                    <div class="flex shrink-0 flex-col items-end gap-1">
                                        <p class="text-sm font-semibold tabular-nums text-primary-600 dark:text-primary-400">Rp {{ $this->formatMoney($unitPrice * $selectedQuantity) }}</p>
                                        <div class="flex items-center gap-1.5">
                                            <x-filament::button type="button" size="xs" color="gray" outlined icon="heroicon-m-minus" wire:click="adjustServiceQuantity({{ $service->id }}, -1)" aria-label="Kurangi {{ $service->name }}" />
                                            <span class="min-w-8 text-center text-sm font-semibold tabular-nums text-gray-900 dark:text-white">{{ rtrim(rtrim(number_format($selectedQuantity, 2, ',', '.'), '0'), ',') }}</span>
                                            <x-filament::button type="button" size="xs" color="primary" icon="heroicon-m-plus" wire:click="adjustServiceQuantity({{ $service->id }}, 1)" aria-label="Tambah {{ $service->name }}" />
                                        </div>
                                    </div>
                                @endif
                            </div>
                        @empty
                            <div class="rounded-xl border border-dashed border-gray-300 px-4 py-8 text-center dark:border-gray-700">
                                <x-filament::icon icon="heroicon-o-squares-2x2" class="mx-auto h-8 w-8 text-gray-400" />
                                <p class="mt-2 text-sm font-medium text-gray-700 dark:text-gray-200">Layanan tidak ditemukan</p>
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Coba kata kunci lain atau periksa status layanan.</p>
                            </div>
                        @endforelse
                    </div>
                </div>

                @if ($selectedServiceId !== null)
                    @php($editingService = $this->serviceForEditor())
                    @if ($editingService)
                        <div class="fixed inset-0 z-[100] flex items-end justify-center bg-gray-950/50 sm:items-center sm:p-4" role="presentation">
                            <x-filament::button type="button" color="gray" class="absolute inset-0 h-full w-full !rounded-none !border-0 !bg-transparent !p-0 !shadow-none" wire:click="closeServiceSearch" aria-label="Tutup dialog spesifikasi" />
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
                                <x-filament::input type="file" accept="image/jpeg,image/png,image/webp" multiple wire:model="serviceFormPhotos" class="block w-full text-sm text-gray-600 file:mr-3 file:rounded-lg file:border-0 file:bg-gray-100 file:px-3 file:py-2 file:font-medium dark:text-gray-300 dark:file:bg-gray-800" />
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

                <aside class="hidden min-w-0 xl:block">
                    <div class="sticky top-4 flex max-h-[calc(100dvh-8rem)] min-h-0 flex-col overflow-hidden rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900">
                        @include('filament.app.pages.partials.pos-cart', ['livewire' => $this])
                    </div>
                </aside>

                <div class="flex min-w-0 flex-col gap-3 xl:hidden">
                    <div data-pos-cart-summary class="fixed inset-x-0 bottom-0 z-40 border-t border-gray-200 bg-white/95 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] shadow-[0_-8px_24px_rgba(0,0,0,0.10)] backdrop-blur dark:border-gray-700 dark:bg-gray-900/95 sm:px-6 lg:left-[var(--sidebar-width)]">
                        <div class="mx-auto w-full max-w-screen-2xl">
                            <div class="mx-auto w-full max-w-[32rem]">
                                <div class="mb-3 flex items-center justify-between">
                                    <span class="font-semibold text-gray-900 dark:text-white">Subtotal</span>
                                    <span class="text-xl font-bold tabular-nums text-primary-700 dark:text-primary-400">Rp {{ $this->formatMoney((float) $this->subtotal()) }}</span>
                                </div>
                                <x-filament::button type="button" size="xl" class="w-full" wire:click="continueToSummary" :disabled="count($this->cartLines()) === 0">Checkout</x-filament::button>
                            </div>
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
                    @if ($this->canGroupPackagesInPos())
                        <div class="mt-4 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <h3 class="font-semibold text-gray-950 dark:text-white">Paket produksi</h3>
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Opsional. Jika tidak diaktifkan, seluruh item masuk ke satu Paket Utama.</p>
                                </div>
                                @if (! $packageGroupingEnabled)
                                    <x-filament::button type="button" size="sm" color="gray" outlined wire:click="enablePackageGrouping">Kelompokkan item</x-filament::button>
                                @else
                                    <x-filament::button type="button" size="sm" color="gray" outlined wire:click="disablePackageGrouping">Gunakan satu paket</x-filament::button>
                                @endif
                            </div>

                            @if ($packageGroupingEnabled)
                                <div class="mt-4 space-y-3">
                                    @foreach ($packageNames as $groupId => $packageName)
                                        <div wire:key="pos-package-name-{{ $groupId }}">
                                            <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Nama Paket {{ $groupId }}</label>
                                            <x-filament::input type="text" maxlength="100" wire:model.live="packageNames.{{ $groupId }}" />
                                        </div>
                                    @endforeach

                                    <div class="space-y-2 border-t border-gray-100 pt-3 dark:border-gray-800">
                                        <p class="text-sm font-semibold text-gray-800 dark:text-gray-100">Masukkan setiap item ke paket</p>
                                        @foreach ($this->cartLines() as $line)
                                            <div wire:key="pos-package-assignment-{{ $line['line_key'] }}" class="flex flex-wrap items-center justify-between gap-2">
                                                <span class="min-w-0 flex-1 text-sm text-gray-700 dark:text-gray-200">{{ $line['name'] }} · {{ $line['quantity'] }} {{ $line['unit_label'] }}</span>
                                                <div class="w-full sm:w-44">
                                                    <x-filament::input.select wire:model.live="packageAssignments.{{ $line['line_key'] }}">
                                                        @foreach ($packageNames as $groupId => $packageName)
                                                            <option value="{{ $groupId }}">{{ $packageName }}</option>
                                                        @endforeach
                                                    </x-filament::input.select>
                                                </div>
                                            </div>
                                            @error('packageAssignments.'.$line['line_key']) <p class="text-xs text-danger-600">{{ $message }}</p> @enderror
                                        @endforeach
                                    </div>

                                    <x-filament::button type="button" size="sm" color="gray" outlined icon="heroicon-m-plus" wire:click="addPackageGroup">Tambah Paket</x-filament::button>
                                    @error('packageNames') <p class="text-xs text-danger-600">{{ $message }}</p> @enderror
                                </div>
                            @endif
                        </div>
                    @endif

                    <div class="mt-4 divide-y divide-gray-100 dark:divide-gray-800">
                        @foreach ($this->cartLines() as $line)
                            <div wire:key="pos-summary-{{ $line['line_key'] }}" class="flex flex-wrap items-start justify-between gap-3 py-3">
                                <div>
                                    <p class="font-semibold text-gray-900 dark:text-white">{{ $line['name'] }}</p>
                                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ $line['quantity'] }} {{ $line['unit_label'] }} × Rp {{ $this->formatMoney((float) $line['price']) }}</p>
                                    @if (filled($line['notes']))
                                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Instruksi: {{ $line['notes'] }}</p>
                                    @endif
                                </div>
                                <p class="font-semibold tabular-nums text-gray-950 dark:text-white">Rp {{ $this->formatMoney((float) $line['subtotal']) }}</p>
                            </div>
                        @endforeach
                    </div>
                    <div class="mt-4 space-y-4 border-t border-gray-200 pt-4 dark:border-gray-700">                        <div class="flex items-center justify-between text-sm">
                            <span class="text-gray-600 dark:text-gray-300">Subtotal</span>
                            <span class="font-medium tabular-nums">Rp {{ $this->formatMoney((float) $this->subtotal()) }}</span>
                        </div>
                        @if ($membership = $this->membershipDiscountDetails())
                            <div class="flex items-center justify-between gap-3 text-sm">
                                <span class="text-gray-600 dark:text-gray-300">Diskon Membership · {{ $membership['tier_name'] }} ({{ rtrim(rtrim(number_format((float) $membership['discount_percent'], 2, ',', '.'), '0'), ',') }}%)</span>
                                <span class="font-medium tabular-nums text-success-700 dark:text-success-400">− Rp {{ $this->formatMoney((float) $this->membershipDiscountAmount()) }}</span>
                            </div>
                        @endif
                        <div class="space-y-1">
                            <label for="pos-voucher" class="mb-1 block text-sm text-gray-600 dark:text-gray-300">Kode Voucher</label>
                            <x-filament::input id="pos-voucher" type="text" maxlength="100" placeholder="Masukkan kode voucher" wire:model.live.debounce.500ms="voucherCode" class="min-w-0 w-full uppercase" />
                            @if ($voucher = $this->voucherPreview())
                                <div class="flex items-center justify-between gap-3 text-sm text-success-700 dark:text-success-400">
                                    <span>Voucher diterapkan · {{ $voucher['promo_name'] }} ({{ $voucher['voucher_code'] }})</span>
                                    <span class="font-medium tabular-nums">− Rp {{ $this->formatMoney((float) $this->promoDiscountAmount()) }}</span>
                                </div>
                            @elseif ($error = $this->voucherPreviewError())
                                <p class="text-xs text-danger-600">{{ $error }}</p>
                            @elseif ($autoPromo = $this->autoPromoPreview())
                                <div class="flex items-center justify-between gap-3 text-sm text-success-700 dark:text-success-400">
                                    <span>Promo otomatis diterapkan · {{ $autoPromo['promo_name'] }}</span>
                                    <span class="font-medium tabular-nums">− Rp {{ $this->formatMoney((float) $autoPromo['discount']) }}</span>
                                </div>
                            @endif
                        </div>
                        @if ($this->customerId !== null)
                            <div class="space-y-1">
                                <label for="pos-point-reward" class="mb-1 block text-sm text-gray-600 dark:text-gray-300">Tukar Poin · Saldo {{ number_format($this->customerPointsBalance(), 0, ',', '.') }} poin</label>
                                <select id="pos-point-reward" wire:model.live="pointRewardId" class="fi-input block w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800">
                                    <option value="">Tidak menukar poin</option>
                                    @foreach ($this->pointRewardOptions() as $rewardOption)
                                        <option value="{{ $rewardOption['id'] }}" @disabled(! $rewardOption['affordable'])>{{ $rewardOption['label'] }}{{ $rewardOption['affordable'] ? '' : ' (poin tidak cukup)' }}</option>
                                    @endforeach
                                </select>
                                @if ($this->pointDiscountAmount() !== '0.00')
                                    <div class="flex items-center justify-between gap-3 text-sm text-success-700 dark:text-success-400">
                                        <span>Diskon poin diterapkan</span>
                                        <span class="font-medium tabular-nums">− Rp {{ $this->formatMoney((float) $this->pointDiscountAmount()) }}</span>
                                    </div>
                                @elseif ($error = $this->pointRedeemError())
                                    <p class="text-xs text-danger-600">{{ $error }}</p>
                                @endif
                            </div>
                        @endif
                        <div>
                            <label for="pos-discount" class="mb-1 block text-sm text-gray-600 dark:text-gray-300">Diskon manual (Rp)</label>
                            <x-filament::input id="pos-discount" type="text" inputmode="decimal" x-mask:dynamic="$money($input, ',', '.', 2)" wire:model.live.debounce.300ms="discount" class="text-right tabular-nums" />
                            @error('discount') <p class="mt-1 text-xs text-danger-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="flex items-center justify-between text-sm">
                            <span class="text-gray-600 dark:text-gray-300">Total diskon</span>
                            <span class="font-semibold tabular-nums text-success-700 dark:text-success-400">− Rp {{ $this->formatMoney((float) $this->totalDiscountAmount()) }}</span>
                        </div>
                        <div class="flex items-center justify-between border-t border-dashed border-gray-200 pt-3 dark:border-gray-700">
                            <span class="font-semibold text-gray-900 dark:text-white">Total tagihan</span>
                            <span class="text-2xl font-bold tabular-nums text-primary-700 dark:text-primary-400">Rp {{ $this->formatMoney((float) $this->grandTotal()) }}</span>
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
                    <p class="text-3xl font-bold tabular-nums text-gray-950 dark:text-white">Rp {{ $this->formatMoney((float) $this->grandTotal()) }}</p>
                </div>
                <div class="space-y-3">
                    <p class="text-sm font-semibold text-gray-800 dark:text-gray-100">Skema pembayaran</p>
                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                        <x-filament::button type="button" color="primary" :outlined="$paymentMode !== 'pay_later'" wire:click="setPaymentMode('pay_later')" :aria-pressed="$paymentMode === 'pay_later'" class="h-full w-full !flex-col !items-start !justify-start !whitespace-normal !px-3 !py-3">
                            <span class="flex flex-col items-start text-left">
                                <span class="text-sm font-semibold">Pay Later</span>
                                <span class="mt-1 text-xs font-normal opacity-75">Bayar nanti, tanpa pembayaran sekarang</span>
                            </span>
                        </x-filament::button>
                        @if ($this->canUsePartialPayment() && (float) $this->grandTotal() > 0)
                            <x-filament::button type="button" color="primary" :outlined="$paymentMode !== 'partial'" wire:click="setPaymentMode('partial')" :aria-pressed="$paymentMode === 'partial'" class="h-full w-full !flex-col !items-start !justify-start !whitespace-normal !px-3 !py-3">
                                <span class="flex flex-col items-start text-left">
                                    <span class="text-sm font-semibold">Partial / DP</span>
                                    <span class="mt-1 text-xs font-normal opacity-75">Bayar sebagian sekarang</span>
                                </span>
                            </x-filament::button>
                        @endif
                        @if (count($this->paymentMethods()) > 0 || count($this->gatewayPaymentMethods()) > 0 || (float) $this->grandTotal() === 0.0)
                            <x-filament::button type="button" color="primary" :outlined="$paymentMode !== 'full'" wire:click="setPaymentMode('full')" :aria-pressed="$paymentMode === 'full'" class="h-full w-full !flex-col !items-start !justify-start !whitespace-normal !px-3 !py-3">
                                <span class="flex flex-col items-start text-left">
                                    <span class="text-sm font-semibold">Full Settlement</span>
                                    <span class="mt-1 text-xs font-normal opacity-75">Lunasi seluruh tagihan sekarang</span>
                                </span>
                            </x-filament::button>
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
                                <x-filament::button type="button" color="gray" outlined wire:click="selectManualPaymentMethod('{{ $method }}')" class="w-full !justify-between !whitespace-normal !py-3">
                                    <span class="font-medium">{{ $label }}</span>
                                    <x-filament::icon icon="heroicon-m-plus-circle" class="h-5 w-5 text-gray-400" />
                                </x-filament::button>
                            @endforeach
                            @foreach ($this->gatewayPaymentMethods() as $method => $label)
                                <x-filament::button type="button" color="gray" outlined wire:click="setPaymentChannel('gateway')" class="w-full !justify-between !whitespace-normal !py-3">
                                    <span class="font-medium">{{ $label }}</span>
                                    <x-filament::icon icon="heroicon-m-plus-circle" class="h-5 w-5 text-gray-400" />
                                </x-filament::button>
                            @endforeach
                        </div>

                        @if ($paymentChannel === 'manual' && count($paymentLines) > 0)
                            <div class="divide-y divide-gray-100 rounded-xl border border-gray-200 dark:divide-gray-800 dark:border-gray-700">
                                @foreach ($paymentLines as $index => $line)
                                    <div wire:key="pos-payment-line-{{ $index }}" class="flex items-center gap-3 p-3">
                                        <x-filament::button type="button" color="gray" outlined wire:click="openPaymentLineEditor({{ $index }})" class="min-w-0 flex-1 !justify-between !whitespace-normal">
                                            <span class="truncate text-sm font-medium">{{ $this->paymentMethods()[$line['method'] ?? ''] ?? 'Metode pembayaran' }}</span>
                                            <span class="shrink-0 text-sm font-semibold tabular-nums">Rp {{ $this->formatMoney((float) ($line['amount'] ?? 0)) }}</span>
                                        </x-filament::button>
                                        <x-filament::button type="button" size="sm" color="gray" outlined wire:click="openPaymentLineEditor({{ $index }})">Ubah</x-filament::button>
                                        <x-filament::button type="button" size="sm" color="danger" outlined wire:click="removePaymentLine({{ $index }})" aria-label="Hapus metode pembayaran"><x-filament::icon icon="heroicon-o-trash" class="h-4 w-4" /></x-filament::button>
                                    </div>
                                @endforeach
                            </div>
                        @elseif ($paymentChannel === 'gateway' && filled($gatewayPaymentMethodId))
                            <div class="rounded-xl border border-gray-200 p-3 dark:border-gray-700">
                                <x-filament::button type="button" color="gray" outlined wire:click="openPaymentLineEditor(0)" class="w-full !justify-between !whitespace-normal">
                                    <span class="text-sm font-medium">{{ $this->selectedGatewayPaymentMethod()?->name ?? 'QRIS (Midtrans)' }}</span>
                                    <span class="text-sm font-semibold tabular-nums">Rp {{ $this->formatMoney((float) $gatewayPaymentAmount) }}</span>
                                </x-filament::button>
                                <p class="mt-1 text-xs text-gray-500">Pembayaran QRIS akan ditampilkan setelah order dibuat.</p>
                            </div>
                        @endif

                        @if (count($this->gatewayPaymentMethods()) === 0)
                            <p class="rounded-lg bg-warning-50 p-3 text-xs text-warning-700 dark:bg-warning-400/10 dark:text-warning-400">{{ $this->gatewayPaymentAvailabilityMessage() }}</p>
                        @endif

                        @if ($paymentLineEditorOpen)
                            <div class="fixed inset-0 z-[110] flex items-end justify-center bg-gray-950/50 sm:items-center sm:p-4" role="presentation">
                                <x-filament::button type="button" color="gray" class="absolute inset-0 h-full w-full !rounded-none !border-0 !bg-transparent !p-0 !shadow-none" wire:click="closePaymentLineEditor" aria-label="Tutup editor pembayaran" />
                                <div role="dialog" aria-modal="true" aria-labelledby="pos-payment-line-editor-title" class="relative z-10 w-full rounded-t-2xl bg-white p-4 shadow-2xl dark:bg-gray-900 sm:max-w-lg sm:rounded-2xl sm:p-6">
                                    <div class="mb-4 flex items-center justify-between gap-3">
                                        <h4 id="pos-payment-line-editor-title" class="font-semibold text-gray-950 dark:text-white">Detail pembayaran</h4>
                                        <x-filament::button type="button" size="sm" color="gray" outlined wire:click="closePaymentLineEditor">Tutup</x-filament::button>
                                    </div>
                                    @if ($paymentChannel === 'manual')
                                        <div class="space-y-3">
                                            <div>
                                                <label class="mb-1 block text-sm font-medium">Metode pembayaran</label>
                                                <x-filament::input.select wire:model.live="paymentLineEditorData.method">
                                                    @foreach ($this->paymentMethods() as $method => $label)
                                                        <option value="{{ $method }}">{{ $label }}</option>
                                                    @endforeach
                                                </x-filament::input.select>
                                            </div>
                                            <div>
                                                <label class="mb-1 block text-sm font-medium">Nominal</label>
                                                <x-filament::input type="text" inputmode="decimal" x-mask:dynamic="$money($input, ',', '.', 2)" wire:model="paymentLineEditorData.amount" />
                                            </div>
                                            @if ($this->manualPaymentMethodForConfirmation($paymentLineEditorData['method'] ?? null)?->category?->value === 'transfer')
                                                <div>
                                                    <label class="mb-1 block text-sm font-medium">Akun tujuan</label>
                                                    <x-filament::input.select wire:model="paymentLineEditorData.bank_account_id">
                                                        <option value="">Pilih rekening bank</option>
                                                        @foreach ($this->availableBankAccounts() as $bankAccount)
                                                            <option value="{{ $bankAccount->id }}">{{ $bankAccount->bank_name }} — {{ $bankAccount->account_number }} ({{ $bankAccount->account?->code }})</option>
                                                        @endforeach
                                                    </x-filament::input.select>
                                                    @error('paymentLineEditorData.bank_account_id') <p class="mt-1 text-xs text-danger-600">{{ $message }}</p> @enderror
                                                </div>
                                                <div>
                                                    <label class="mb-1 block text-sm font-medium">Foto bukti pembayaran (opsional)</label>
                                                    <x-filament::input type="file" accept="image/jpeg,image/png,image/webp" wire:model="paymentLineProof" />
                                                    <p class="mt-1 text-xs text-gray-500">JPG, PNG, atau WEBP · maksimal 5 MB.</p>
                                                    @error('paymentLineProof') <p class="mt-1 text-xs text-danger-600">{{ $message }}</p> @enderror
                                                    @if ($paymentLineProof)
                                                        <img src="{{ $paymentLineProof->temporaryUrl() }}" alt="Pratinjau bukti transfer" class="mt-2 h-24 rounded-lg border border-gray-200 object-contain dark:border-gray-700">
                                                    @endif
                                                </div>
                                            @endif
                                            @if (in_array($this->manualPaymentMethodForConfirmation($paymentLineEditorData['method'] ?? null)?->category?->value, ['edc_debit', 'edc_credit'], true))
                                                <div>
                                                    <label class="mb-1 block text-sm font-medium">Mesin EDC</label>
                                                    @if ($this->availableEdcMachines()->isNotEmpty())
                                                        <x-filament::input.select wire:model="paymentLineEditorData.edc_machine_id">
                                                            <option value="">Pilih mesin EDC</option>
                                                            @foreach ($this->availableEdcMachines() as $edcMachine)
                                                                <option value="{{ $edcMachine->id }}">{{ $edcMachine->terminal_name }}@if ($edcMachine->bankAccount) — {{ $edcMachine->bankAccount->bank_name }} {{ $edcMachine->bankAccount->account_number }}@endif</option>
                                                            @endforeach
                                                        </x-filament::input.select>
                                                    @else
                                                        <p class="text-xs text-gray-500">Belum ada mesin EDC aktif di outlet ini.</p>
                                                    @endif
                                                    @error('paymentLineEditorData.edc_machine_id') <p class="mt-1 text-xs text-danger-600">{{ $message }}</p> @enderror
                                                </div>
                                            @endif
                                            <div>
                                                <label class="mb-1 block text-sm font-medium">No. referensi (opsional)</label>
                                                <x-filament::input type="text" maxlength="255" wire:model="paymentLineEditorData.reference" placeholder="Masukkan nomor referensi" />
                                            </div>
                                            <div>
                                                <label class="mb-1 block text-sm font-medium">Keterangan (opsional)</label>
                                                <x-filament::input type="text" maxlength="500" wire:model="paymentLineEditorData.notes" placeholder="Catatan pembayaran" />
                                            </div>
                                        </div>
                                    @else
                                        <div>
                                            <label class="mb-1 block text-sm font-medium">Nominal pembayaran (IDR)</label>
                                            <x-filament::input type="text" inputmode="numeric" x-mask:dynamic="$money($input, ',', '.', 0)" wire:model="paymentLineEditorData.amount" />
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
                    <div class="flex justify-between text-sm text-gray-600 dark:text-gray-300"><span>Total dibayar / diajukan</span><span class="font-semibold tabular-nums">Rp {{ $this->formatMoney((float) $this->paymentTotal()) }}</span></div>
                    <div class="flex justify-between text-sm text-gray-600 dark:text-gray-300"><span>Sisa tagihan</span><span class="font-semibold tabular-nums">Rp {{ $this->formatMoney(max(0, (float) $this->paymentRemaining())) }}</span></div>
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
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ count($this->cartLines()) }} item · Total Rp {{ $this->formatMoney((float) $this->grandTotal()) }}</p>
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
                                <p class="mt-1 text-sm text-primary-700 dark:text-primary-400">Nominal QRIS: Rp {{ $this->formatMoney((float) $this->gatewayPaymentAmount) }}</p>
                                <p class="mt-2 text-xs text-primary-700 dark:text-primary-400">Order akan tersimpan terlebih dahulu. Order belum dianggap lunas sampai backend menerima dan memverifikasi notifikasi pembayaran dari Midtrans.</p>
                            </div>
                        @else
                            @foreach ($paymentLines as $line)
                                @php($method = $this->manualPaymentMethodForConfirmation($line['method'] ?? null))
                                <div class="rounded-xl border border-gray-200 p-3 dark:border-gray-700">
                                    <div class="flex justify-between gap-3 text-sm">
                                        <strong>{{ $method?->name ?? 'Metode tidak tersedia' }}</strong>
                                        <span class="font-semibold tabular-nums">Rp {{ $this->formatMoney((float) ($line['amount'] ?? 0)) }}</span>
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
                                    @if (in_array($method?->category?->value, ['edc_debit', 'edc_credit'], true))
                                        @php($selectedEdcMachine = $this->availableEdcMachines()->firstWhere('id', (int) ($line['edc_machine_id'] ?? 0)))
                                        @if ($selectedEdcMachine)
                                            <p class="mt-2 text-xs text-gray-600 dark:text-gray-300">Mesin EDC: {{ $selectedEdcMachine->terminal_name }}@if ($selectedEdcMachine->bankAccount) — {{ $selectedEdcMachine->bankAccount->bank_name }} {{ $selectedEdcMachine->bankAccount->account_number }}@endif</p>
                                        @endif
                                        <p class="mt-2 text-xs text-warning-700 dark:text-warning-400">Pastikan pembayaran benar-benar sudah diterima atau terverifikasi sebelum mengonfirmasi transaksi ini.</p>
                                    @elseif ($method?->category?->value === 'transfer')
                                        @php($destinationBank = $this->availableBankAccounts()->firstWhere('id', (int) ($line['bank_account_id'] ?? 0)))
                                        <p class="mt-2 text-xs text-gray-600 dark:text-gray-300">Akun tujuan: {{ $destinationBank?->bank_name }} — {{ $destinationBank?->account_number }} ({{ $destinationBank?->holder_name }})</p>
                                        @if (auth()->user()?->tenant?->requiresTransferPaymentVerification())
                                            <p class="mt-2 text-xs font-medium text-warning-700 dark:text-warning-400">Pembayaran akan menunggu verifikasi owner dan belum mengurangi sisa tagihan sampai diverifikasi.</p>
                                        @else
                                            <p class="mt-2 text-xs font-medium text-success-700 dark:text-success-400">Pembayaran akan langsung dicatat ke rekening tujuan.</p>
                                        @endif
                                    @else
                                        <p class="mt-2 text-xs text-warning-700 dark:text-warning-400">Pastikan pembayaran benar-benar sudah diterima atau terverifikasi sebelum mengonfirmasi transaksi ini.</p>
                                    @endif
                                </div>
                            @endforeach
                        @endif
                    @else
                        <p class="rounded-lg bg-gray-50 p-3 text-sm text-gray-600 dark:bg-gray-800 dark:text-gray-300">Tidak ada pembayaran yang dicatat saat order dibuat.</p>
                    @endif
                    <div class="flex justify-between border-t border-gray-200 pt-3 text-sm dark:border-gray-700"><span>Total dibayar / diajukan</span><strong>Rp {{ $this->formatMoney((float) $this->paymentTotal()) }}</strong></div>
                    <div class="flex justify-between text-sm"><span>Sisa tagihan</span><strong>Rp {{ $this->formatMoney(max(0, (float) $this->paymentRemaining())) }}</strong></div>
                    @error('paymentMode') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    @error('paymentLines') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    @error('gatewayPaymentMethodId') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    @error('gatewayPaymentAmount') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-col-reverse justify-between gap-2 border-t border-gray-200 pt-4 sm:flex-row dark:border-gray-700">
                    <x-filament::button type="button" color="gray" outlined wire:click="backToPayment">Kembali ke Pembayaran</x-filament::button>
                    <x-filament::button type="button" color="success" wire:click="createOrder" wire:loading.attr="disabled" wire:target="createOrder">{{ $paymentChannel === 'gateway' && $paymentMode !== 'pay_later' ? 'Buat Order & Tampilkan QRIS' : 'Konfirmasi & Simpan Order' }}</x-filament::button>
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
                        <div><p class="text-gray-500 dark:text-gray-400">Total</p><p class="font-semibold">Rp {{ $this->formatMoney((float) $order->total) }}</p></div>
                        <div><p class="text-gray-500 dark:text-gray-400">Dibayar</p><p class="font-semibold">Rp {{ $this->formatMoney((float) $order->paid_amount) }}</p></div>
                        <div><p class="text-gray-500 dark:text-gray-400">Status pembayaran</p><p class="font-semibold">{{ $order->payment_status->label() }}</p></div>
                        <div><p class="text-gray-500 dark:text-gray-400">Sisa tagihan</p><p class="font-semibold">Rp {{ $this->formatMoney((float) $order->balanceDue()) }}</p></div>
                    </div>
                    @php($transferSubmissions = $this->pendingTransferSubmissions($order))
                    @if ($transferSubmissions->isNotEmpty())
                        <div class="space-y-2 rounded-xl border border-warning-200 bg-warning-50 p-4 dark:border-warning-500/30 dark:bg-warning-400/10">
                            <h3 class="font-semibold text-warning-800 dark:text-warning-300">Pengajuan transfer bank</h3>
                            @foreach ($transferSubmissions as $submission)
                                <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                                    <span>{{ $submission->bankAccount?->bank_name }} — {{ $submission->bankAccount?->account_number }}</span>
                                    <strong>Rp {{ $this->formatMoney((float) $submission->amount) }}</strong>
                                </div>
                                <p class="text-xs text-warning-700 dark:text-warning-400">
                                    Status:
                                    {{ match ($submission->status) { 'pending' => 'Menunggu verifikasi owner', 'verified' => 'Terverifikasi', 'rejected' => 'Ditolak', default => $submission->status } }}
                                </p>
                            @endforeach
                            @if ($transferSubmissions->contains('status', 'pending'))
                                <p class="text-xs text-warning-700 dark:text-warning-400">Transfer yang menunggu verifikasi belum dihitung sebagai pembayaran dan belum mengurangi sisa tagihan.</p>
                            @endif
                        </div>
                    @endif
                    @if ($this->lastCreatedGatewayMethodId !== null)
                        <div class="space-y-3 rounded-xl border border-primary-200 bg-primary-50 p-4 dark:border-primary-500/30 dark:bg-primary-400/10">
                            <div>
                                <p class="font-semibold text-primary-800 dark:text-primary-300">Pembayaran QRIS Midtrans</p>
                                @if ($attempt)
                                    <p class="mt-1 text-sm text-primary-700 dark:text-primary-400">Status pembayaran: {{ ucfirst($attempt->status) }} · Rp {{ $this->formatMoney((float) $attempt->amount) }}</p>
                                @endif
                                @if ($order->payment_status->value !== 'paid')
                                    <p class="mt-1 text-xs text-primary-700 dark:text-primary-400">Scan QRIS menggunakan aplikasi pembayaran. Order baru dianggap lunas setelah status pembayaran diverifikasi oleh backend.</p>
                                @endif
                            </div>
                            @if ($attempt?->status === 'pending' && filled($attempt->provider_transaction_id))
                                <div class="flex flex-col items-center gap-3 rounded-xl bg-white p-4 dark:bg-gray-950">
                                    <img src="{{ route('payments.midtrans.qris', ['attempt' => $attempt->getKey()]) }}" alt="QRIS pembayaran {{ $order->invoice_no }}" class="h-64 w-64 max-w-full object-contain" />
                                    <p class="text-center text-sm font-semibold text-gray-900 dark:text-white">Scan QRIS untuk membayar Rp {{ $this->formatMoney((float) $attempt->amount) }}</p>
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
                            <x-filament::button tag="a" :href="$this->receiptUrl($order)" target="_blank" rel="noopener noreferrer" color="gray" outlined size="sm">Buka nota penuh</x-filament::button>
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
                                    <x-filament::button
                                        tag="a"
                                        :href="route('orders.packages.label', ['order' => $order, 'package' => $package])"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        color="gray"
                                        outlined
                                        icon="heroicon-o-printer"
                                        class="w-full !justify-between !whitespace-normal"
                                    >
                                        <span class="text-left">{{ $package->code }} · {{ $package->name }}</span>
                                        <span class="shrink-0 text-xs font-normal opacity-75">Cetak · {{ $package->items_count }} item</span>
                                    </x-filament::button>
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
                            <x-filament::button
                                tag="a"
                                :href="$whatsappUrl"
                                target="_blank"
                                rel="noopener noreferrer"
                                color="success"
                                icon="heroicon-o-chat-bubble-left-right"
                                class="mt-3"
                            >
                                Kirim via WhatsApp
                            </x-filament::button>
                        @else
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Nomor WhatsApp pelanggan belum tersedia. Lengkapi nomor HP pelanggan untuk mengirim informasi order.</p>
                        @endif
                    </section>

                    <div class="flex flex-col-reverse justify-center gap-2 sm:flex-row">
                        <x-filament::button type="button" color="gray" outlined wire:click="startNewOrder">Buat order berikutnya</x-filament::button>
                        <x-filament::button tag="a" :href="$this->receiptUrl($order)" target="_blank" rel="noopener" color="success" icon="heroicon-o-printer">Cetak Nota</x-filament::button>
                    </div>
                </section>
            @else
                <p class="text-sm text-danger-600">Order terakhir tidak dapat ditemukan.</p>
            @endif
        @endif
    </div>
</x-filament-panels::page>